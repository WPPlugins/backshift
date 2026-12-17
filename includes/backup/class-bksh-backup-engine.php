<?php
/**
 * BackShift — WordPress Backup & Migration
 *
 * @package     BackShift
 * @author      Yahakker
 * @license     GPL-2.0+
 * @link        https://wordpress.org/plugins/backshift
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- backup engine reads all DB tables; table names from SHOW TABLES
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * BackShift — Backup Engine v5
 *
 * Chunked, resumable, cancellable backup.
 *   Phase 1 (init)      — DB dump + file scan → state saved to DB option
 *   Phase 2 (chunk)     — time-limited loop writing files directly into chunk zip
 *   Phase 3 (finalise)  — merge chunks, pack .zip, generate installer
 *
 * Key design:
 *   - File list stored in filelist.json (not in DB option — too large)
 *   - State stored in wp_options with autoload=false (bypasses object cache)
 *   - Each chunk writes to its own chunk_N.zip (never rewrites existing zip)
 *   - addFromString() used instead of addFile() so close() is instant
 *   - Time-based loop: each chunk runs max 8 seconds then saves state and returns
 */
class BKSH_Backup_Engine {

    const STATE_TTL  = 7200;

    /** @var string */
    private $backup_id;
    /** @var string */
    private $backup_dir;
    /** @var array */
    private $log = [];

    public function __construct( $backup_id = null ) {
        $this->backup_id  = $backup_id ?: wp_generate_uuid4();
        $this->backup_dir = trailingslashit( BKSH_BACKUP_DIR . $this->backup_id );
    }

    /** Public accessor — used by WP-CLI and external callers. */
    public function get_backup_id() { return $this->backup_id; }

    /* ═══════════════════════════════════
       HELPERS
    ═══════════════════════════════════ */

    private function state_key()  { return 'bksh_state_'  . $this->backup_id; }
    private function cancel_key() { return 'bksh_cancel_' . $this->backup_id; }
    private function log_path()   { return $this->backup_dir . 'backup.log'; }

    private function log( $msg ) {
        $line        = '[' . current_time( 'H:i:s' ) . '] ' . $msg;
        $this->log[] = $line;
        // Append to persistent log file
        file_put_contents( $this->log_path(), $line . "\n", FILE_APPEND | LOCK_EX );
    }

    /* ═══════════════════════════════════
       PHASE 1 — INIT
    ═══════════════════════════════════ */

    public function init( array $opts ) {
        $opts = wp_parse_args( $opts, [
            'type'            => 'full',
            'storage'         => 'local',
            'label'           => '',
            'exclude_uploads' => false,
            'exclude_paths'   => [],
            'exclude_tables'  => [],
            'include_paths'   => [],
        ] );

        wp_mkdir_p( $this->backup_dir );
        $this->log( 'Init — type: ' . $opts['type'] . ' | id: ' . $this->backup_id );
        $this->db_insert( $opts, 'running' );

        // Resolve effective type for custom selections
        $effective_type = $opts['type'];
        if ( $effective_type === 'custom' ) {
            $inc                   = $opts['include_paths'] ?? [];
            $include_db            = in_array( '__db__', $inc, true );
            $opts['include_paths'] = array_values( array_filter( $inc, fn($p) => $p !== '__db__' ) );
            $include_files         = count( $opts['include_paths'] ) > 0;
            if ( $include_db && $include_files )       $effective_type = 'full';
            elseif ( $include_db && ! $include_files ) $effective_type = 'db';
            elseif ( ! $include_db && $include_files ) $effective_type = 'files';
            else {
                $this->db_update( 'failed' );
                return new WP_Error( 'nothing_selected', 'Nothing selected. Choose at least the database or some files.' );
            }
            $this->log( "Custom → type: $effective_type | paths: " . count( $opts['include_paths'] ) );
        }

        // ── Database ──────────────────────────────
        if ( in_array( $effective_type, [ 'full', 'db' ], true ) ) {
            $this->log( 'Dumping database…' );
            $r = $this->dump_database( $opts['exclude_tables'] );
            if ( is_wp_error( $r ) ) { $this->db_update( 'failed' ); return $r; }
            $this->log( 'DB done — ' . size_format( filesize( $r ) ) );
        }

        // ── File scan ─────────────────────────────
        $file_list      = [];
        $file_list_path = '';
        if ( in_array( $effective_type, [ 'full', 'files' ], true ) ) {
            $this->log( 'Scanning files…' );
            $file_list = $this->scan_files(
                $opts['exclude_paths'],
                (bool) $opts['exclude_uploads'],
                $opts['include_paths']
            );
            $this->log( 'Scan done — ' . count( $file_list ) . ' files queued.' );
            // Save file list to disk — too large for DB option
            $file_list_path = $this->backup_dir . 'filelist.json';
            file_put_contents( $file_list_path, json_encode( $file_list ) );
        }

        $phase = count( $file_list ) > 0 ? 'files' : 'finalise';
        $total = count( $file_list );

        $state = [
            'opts'           => $opts,
            'effective_type' => $effective_type,
            'file_list_path' => $file_list_path,
            'cd_file'        => $this->backup_dir . 'cd_entries.ndjson',
            'total'          => $total,
            'offset'         => 0,
            'file_count'     => 0,
            'chunk_num'      => 0,
            'phase'          => $phase,
        ];
        update_option( $this->state_key(), $state, false );

        return [
            'backup_id' => $this->backup_id,
            'phase'     => $phase,
            'total'     => $total,
            'log'       => $this->log,
            'message'   => $total > 0
                ? 'DB done. Archiving ' . number_format( $total ) . ' files…'
                : 'DB done. Finalising…',
        ];
    }

    /* ═══════════════════════════════════
       PHASE 2 — CHUNK
    ═══════════════════════════════════ */

    /* ═══════════════════════════════════
       PHASE 2 — CHUNK
    ═══════════════════════════════════ */

    public function process_chunk() {
        wp_cache_delete( $this->state_key(), 'options' );
        $state = get_option( $this->state_key() );
        if ( ! $state ) return new WP_Error( 'no_state', 'Backup session not found. Start a new backup.' );

        // Cancel check
        if ( get_option( $this->cancel_key() ) ) {
            delete_option( $this->cancel_key() );
            delete_option( $this->state_key() );
            $this->db_update( 'cancelled' );
            $this->cleanup_temp();
            return new WP_Error( 'cancelled', 'Backup cancelled.' );
        }

        $offset     = (int) $state['offset'];
        $file_count = (int) $state['file_count'];
        $total      = (int) $state['total'];
        $cd_file    = $state['cd_file'] ?? null;

        // Adaptive time budget:
        //   CLI  → 60 s  (no browser timeout risk)
        //   AJAX → 8 s   (safe for 30 s shared-host max_execution_time)
        $max_secs = ( defined( 'WP_CLI' ) && WP_CLI ) ? 60 : 8;
        $max_secs = (int) apply_filters( 'bksh_chunk_seconds', $max_secs );

        $file_list_path = $state['file_list_path'] ?? '';
        $file_list      = [];
        if ( $file_list_path && file_exists( $file_list_path ) ) {
            $file_list = json_decode( file_get_contents( $file_list_path ), true ) ?: [];
        }

        $added   = 0;
        $skipped = 0;

        if ( $offset < $total ) {
            set_time_limit( $max_secs + 30 ); // phpcs:ignore WordPress.PHP.DiscouragedFunctions.set_time_limit_set_time_limit,Squiz.PHP.DiscouragedFunctions.Discouraged -- necessary for chunked backup operations

            $zip_path = $this->backup_dir . 'files.zip';
            $zip_off  = (int) ( $state['zip_state']['offset'] ?? 0 );

            // Incremental-CD writer — pause() returns only an offset integer now.
            $writer = new BKSH_Zip_Writer( $zip_path, $zip_off, $cd_file );

            if ( ! $writer->open() ) {
                return new WP_Error( 'zip_open', 'Cannot open files.zip for writing.' );
            }

            // Use get_home_path(): correct site root even when WP is installed in a subdirectory.
            $root  = rtrim( wp_normalize_path( get_home_path() ), '/' );
            $start = microtime( true );

            while ( $offset < $total ) {
                if ( microtime( true ) - $start >= $max_secs ) break;

                // Cancel check every 200 files (4× less frequent than before → fewer DB calls)
                if ( $added > 0 && ( $added % 200 ) === 0 ) {
                    if ( get_option( $this->cancel_key() ) ) {
                        $writer->pause();
                        delete_option( $this->cancel_key() );
                        delete_option( $this->state_key() );
                        $this->db_update( 'cancelled' );
                        $this->cleanup_temp();
                        return new WP_Error( 'cancelled', 'Backup cancelled.' );
                    }
                }

                $real_path = $file_list[ $offset ] ?? '';
                $offset++;

                if ( ! $real_path || ! is_file( $real_path ) || ! is_readable( $real_path ) ) {
                    $skipped++;
                    continue;
                }

                $relative = strpos( $real_path, $root . '/' ) === 0
                    ? substr( $real_path, strlen( $root ) + 1 )
                    : ltrim( str_replace( $root, '', $real_path ), '/' );

                if ( $relative === '' ) { $skipped++; continue; }

                if ( $writer->add_file( $real_path, $relative ) ) {
                    $added++;
                } else {
                    $skipped++;
                }
            }

            // pause() now returns ['offset' => N, 'cd' => []] — cd[] is empty (stored in file)
            $zip_state  = $writer->pause();
            $file_count += $added;

            $elapsed  = round( microtime( true ) - $start, 1 );
            $zip_size = file_exists( $zip_path ) ? filesize( $zip_path ) : 0;
            $this->log( sprintf(
                '+%d files | %d/%d (%d%%) | %.1fs | zip: %s',
                $added, $offset, $total,
                $total > 0 ? round( $offset / $total * 100 ) : 100,
                $elapsed, size_format( $zip_size )
            ) );
        }

        $done  = ( $offset >= $total );
        $phase = $done ? 'finalise' : 'files';
        $pct   = $total > 0 ? (int) round( $offset / $total * 100 ) : 100;

        // State is now tiny — zip_state has no cd[] blob
        $state['offset']     = $offset;
        $state['file_count'] = $file_count;
        $state['phase']      = $phase;
        $state['zip_state']  = [ 'offset' => $zip_state['offset'] ?? 0 ];
        update_option( $this->state_key(), $state, false );
        wp_cache_delete( $this->state_key(), 'options' );

        return [
            'backup_id'  => $this->backup_id,
            'phase'      => $phase,
            'total'      => $total,
            'offset'     => $offset,
            'pct'        => $pct,
            'file_count' => $file_count,
            'message'    => $done
                ? "All {$file_count} files archived. Finalising…"
                : 'Files: ' . number_format( $offset ) . ' / ' . number_format( $total ) . " ({$pct}%)",
            'log'        => $this->log,
        ];
    }

    public function finalise() {
        global $wpdb;

        // ── Atomic mutex via DB UPDATE ─────────────────────────────────────────
        // Two concurrent callers (browser + background runner) can both reach
        // finalise() at the same time.  Both would call pack_archive() and the
        // second ZipArchive::CREATE|OVERWRITE would silently wipe the first
        // archive, leaving a tiny (~6 MB) stub instead of the full 400+ MB backup.
        //
        // Fix: attempt an atomic status transition running → finalising.
        // MySQL/MariaDB executes UPDATE atomically; only ONE caller gets
        // affected_rows = 1.  The loser sees 0 rows affected and exits cleanly.
        $claimed = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}bksh_backups SET status='finalising' WHERE backup_id=%s AND status='running'",
            $this->backup_id
        ) );

        if ( $claimed === 0 ) {
            // Another process already claimed finalise (or backup is done/failed).
            // Poll until the winner finishes, then return its result.
            $deadline = time() + 300; // wait max 5 min
            while ( time() < $deadline ) {
                wp_cache_delete( $this->backup_id . '_status', 'bksh' );
                $row = $wpdb->get_row( $wpdb->prepare(
                    "SELECT status, size FROM {$wpdb->prefix}bksh_backups WHERE backup_id=%s",
                    $this->backup_id
                ) );
                if ( ! $row ) break;
                if ( in_array( $row->status, [ 'completed', 'failed', 'cancelled' ], true ) ) {
                    return [
                        'backup_id'  => $this->backup_id,
                        'phase'      => 'done',
                        'size'       => (int) $row->size,
                        'file_count' => 0,
                        'entries'    => [],
                        'log'        => $this->log,
                        'message'    => 'Completed by parallel process.',
                    ];
                }
                sleep( 2 );
            }
            return new WP_Error( 'finalise_timeout', 'Timed out waiting for parallel finalise to complete.' );
        }

        // This process owns the finalise step.
        wp_cache_delete( $this->state_key(), 'options' );
        $state = get_option( $this->state_key() );
        if ( ! $state ) {
            // State already cleaned up by the other process — mark done if not already.
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT status, size FROM {$wpdb->prefix}bksh_backups WHERE backup_id=%s",
                $this->backup_id
            ) );
            if ( $row && $row->status === 'finalising' ) {
                // We own it but state is gone — mark failed so it doesn't stay stuck.
                $this->db_update( 'failed' );
            }
            return new WP_Error( 'no_state', 'Backup session expired.' );
        }

        $opts           = $state['opts'];
        $file_count     = (int) $state['file_count'];
        $effective_type = $state['effective_type'] ?? $opts['type'];
        $includes       = [];

        $this->log( 'Finalising backup…' );

        // Verify database.sql
        $db_path = $this->backup_dir . 'database.sql';
        if ( file_exists( $db_path ) && filesize( $db_path ) > 0 ) {
            $includes[] = 'database.sql';
            $this->log( 'database.sql OK — ' . size_format( filesize( $db_path ) ) );
        }

        // Finalise the streaming ZIP — writes the Central Directory at the end
        // Skip entirely for DB-only backups: no files.zip should be created.
        $zip_path  = $this->backup_dir . 'files.zip';
        $zip_off   = (int) ( $state['zip_state']['offset'] ?? 0 );
        $cd_file   = $state['cd_file'] ?? null;

        if ( in_array( $effective_type, [ 'full', 'files' ], true ) ) {
            // Open the writer pointing at the cd_file for entry loading
            $writer = new BKSH_Zip_Writer( $zip_path, $zip_off, $cd_file );
            if ( $writer->open() ) {
                $writer->finalise();
                $cd_count = $cd_file && file_exists( $cd_file )
                    ? count( file( $cd_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) )
                    : 0;
                $this->log( 'files.zip finalised — ' . size_format( filesize( $zip_path ) ) . ' | ' . $cd_count . ' files' );
            }
        }

        // Verify files.zip — only for backup types that include files
        if ( in_array( $effective_type, [ 'full', 'files' ], true ) ) {
            if ( ! file_exists( $zip_path ) || filesize( $zip_path ) < 22 ) {
                $sz = file_exists( $zip_path ) ? size_format( filesize( $zip_path ) ) : 'missing';
                $this->log( 'ERROR: files.zip invalid — ' . $sz );
                $this->db_update( 'failed' );
                delete_option( $this->state_key() );
                return new WP_Error( 'zip_invalid', "files.zip is $sz. Check disk quota." );
            }
            $vzip = new ZipArchive();
            if ( $vzip->open( $zip_path ) === true ) {
                $num = $vzip->numFiles;
                $vzip->close();
                $this->log( "files.zip — $num entries — " . size_format( filesize( $zip_path ) ) );
            }
            $includes[] = 'files.zip';
        }

        // Write manifest
        $manifest = [
            'plugin'      => 'backshift',
            'backup_id'   => $this->backup_id,
            'type'        => $opts['type'],
            'site_url'    => get_site_url(),
            'wp_version'  => get_bloginfo( 'version' ),
            'php_version' => PHP_VERSION,
            'db_prefix'   => $GLOBALS['wpdb']->prefix,
            'created_at'  => current_time( 'mysql' ),
            'includes'    => $includes,
            'file_count'  => $file_count,
        ];
        file_put_contents( $this->backup_dir . 'manifest.json', json_encode( $manifest, JSON_PRETTY_PRINT ) );



        // Pack .zip archive
        $this->log( 'Packing .zip archive…' );
        $archive = $this->pack_archive();
        if ( is_wp_error( $archive ) ) {
            $this->db_update( 'failed' );
            delete_option( $this->state_key() );
            return $archive;
        }

        $entries = $this->list_entries( $archive );
        $this->log( 'Archive: ' . implode( ', ', $entries ) );

        $size = filesize( $archive );



        // Calculate duration purely from DB timestamps (avoids timezone mismatch)
        $started_at = $wpdb->get_var( $wpdb->prepare(
            "SELECT started_at FROM {$wpdb->prefix}bksh_backups WHERE backup_id = %s",
            $this->backup_id
        ) );
        $duration_str = '';
        if ( $started_at ) {
            $secs = max( 0, (int) ( strtotime( current_time( 'mysql' ) ) - strtotime( $started_at ) ) );
            $duration_str = $secs >= 60
                ? sprintf( ' | %dm %ds', intdiv( $secs, 60 ), $secs % 60 )
                : sprintf( ' | %ds', $secs );
        }
        $this->log( 'Backup complete — ' . size_format( $size ) . $duration_str );

        $this->db_update( 'completed', $archive, '', $size );
        $this->cleanup_temp();
        delete_option( $this->state_key() );

        return [
            'backup_id'  => $this->backup_id,
            'phase'      => 'done',
            'size'       => $size,
            'file_count' => $file_count,
            'entries'    => $entries,
            'log'        => $this->log,
            'message'    => 'Complete — ' . size_format( $size ),
        ];
    }

    /**
     * Signal a running backup to stop and clean up all temporary files.
     *
     * Sets the cancel option that process_chunk() polls, updates the DB row
     * to "cancelled", removes the in-progress backup temp directory, and also
     * sweeps any orphaned tmp-{upload_id}/ chunk directories left by the
     * chunked-upload importer.
     */
    public function cancel() {
        // Signal the chunk loop to stop on its next iteration.
        update_option( $this->cancel_key(), 1, false );

        // Immediately mark the DB record as cancelled (best-effort).
        $this->db_update( 'cancelled' );

        // Remove the backup's own working directory (zip parts, log, state).
        $this->cleanup_temp();

        // Clean up any orphaned tmp-{upload_id}/ directories left by the
        // chunked-upload importer (Bug 3). These are created by upload_chunk()
        // but only removed by upload_finalise() on success — a cancelled or
        // abandoned import leaves them behind.
        $backup_dir = trailingslashit( BKSH_BACKUP_DIR );
        foreach ( glob( $backup_dir . 'tmp-*', GLOB_ONLYDIR ) ?: [] as $tmp_dir ) {
            foreach ( glob( trailingslashit( $tmp_dir ) . 'chunk-*' ) ?: [] as $chunk ) {
                wp_delete_file( $chunk );
            }
            @rmdir( $tmp_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removing empty temp dir; no WP_Filesystem equivalent
        }
    }

    /* ═══════════════════════════════════
       FILE SCANNER
    ═══════════════════════════════════ */

    const SKIP_EXT  = [ 'log', 'tmp', 'bak', 'swp', 'lock' ];
    const SKIP_DIRS = [ '.git', '.svn', '.hg', 'node_modules', '.npm', '__pycache__', '.sass-cache', '.venv' ];

    private function scan_files( array $extra_excl = [], bool $exclude_uploads = false, array $include_paths = [] ) {
        // get_home_path() = public web root; ABSPATH can differ in subdirectory installs.
        $root = rtrim( wp_normalize_path( get_home_path() ), '/' );

        $excl_paths = [
            rtrim( wp_normalize_path( BKSH_BACKUP_DIR ), '/' ),
            rtrim( wp_normalize_path( WP_CONTENT_DIR . '/cache' ),         '/' ),
            rtrim( wp_normalize_path( WP_CONTENT_DIR . '/upgrade' ),       '/' ),
            rtrim( wp_normalize_path( WP_CONTENT_DIR . '/wflogs' ),        '/' ),
            rtrim( wp_normalize_path( WP_CONTENT_DIR . '/updraft' ),       '/' ),
            rtrim( wp_normalize_path( WP_CONTENT_DIR . '/ai1wm-backups' ), '/' ),
            rtrim( wp_normalize_path( wp_upload_dir()['basedir'] . '/backups' ), '/' ), // wp_upload_dir handles multisite & relocated uploads
            rtrim( wp_normalize_path( ABSPATH . '.git' ),                   '/' ),
            rtrim( wp_normalize_path( ABSPATH . 'node_modules' ),           '/' ),
            rtrim( wp_normalize_path( $this->backup_dir ),                  '/' ),
        ];
        if ( $exclude_uploads ) {
            $excl_paths[] = rtrim( wp_upload_dir()['basedir'], '/' );
        }

        $excl_real = [];
        foreach ( array_merge( $excl_paths, $extra_excl ) as $p ) {
            $p = wp_normalize_path( rtrim( $p, '/' ) );
            $excl_real[] = $p;
            $r = realpath( $p );
            if ( $r ) $excl_real[] = wp_normalize_path( $r );
        }
        $excl_real = array_unique( array_filter( $excl_real ) );

        $skip_ext  = array_flip( self::SKIP_EXT );
        $skip_dirs = array_flip( self::SKIP_DIRS );
        $max_bytes = (int) apply_filters( 'bksh_max_file_size', 200 * 1024 * 1024 );

        // Resolve include paths → scan only selected roots
        $inc_real   = [];
        $scan_roots = [ get_home_path() ]; // get_home_path() = public web root, not WP install dir
        if ( ! empty( $include_paths ) ) {
            foreach ( $include_paths as $inc ) {
                $r = realpath( $root . '/' . ltrim( $inc, '/' ) );
                if ( $r ) $inc_real[] = $r;
            }
            if ( ! empty( $inc_real ) ) {
                $scan_roots = $inc_real;
            }
        }

        $files = [];

        foreach ( $scan_roots as $scan_root ) {
            $scan_root = wp_normalize_path( $scan_root );
            if ( ! file_exists( $scan_root ) ) continue;
            if ( is_file( $scan_root ) ) {
                if ( is_readable( $scan_root ) && filesize( $scan_root ) <= $max_bytes ) $files[] = $scan_root;
                continue;
            }
            try {
                $dir_iter = new RecursiveDirectoryIterator(
                    $scan_root,
                    RecursiveDirectoryIterator::SKIP_DOTS | RecursiveDirectoryIterator::FOLLOW_SYMLINKS
                );
                $filter = new RecursiveCallbackFilterIterator(
                    $dir_iter,
                    function ( $item ) use ( $excl_real, $skip_dirs ) {
                        $path = wp_normalize_path( $item->getRealPath() ?: $item->getPathname() );
                        if ( $item->isDir() ) {
                            if ( isset( $skip_dirs[ $item->getFilename() ] ) ) return false;
                            foreach ( $excl_real as $ex ) {
                                if ( $path === $ex || strpos( $path, $ex . '/' ) === 0 ) return false;
                            }
                        }
                        return true;
                    }
                );
                $iter = new RecursiveIteratorIterator( $filter, RecursiveIteratorIterator::LEAVES_ONLY );
                foreach ( $iter as $item ) {
                    if ( ! $item->isFile() ) continue;
                    if ( isset( $skip_ext[ strtolower( $item->getExtension() ) ] ) ) continue;
                    $real = $item->getRealPath();
                    if ( ! $real ) continue;
                    $skip = false;
                    foreach ( $excl_real as $ex ) {
                        if ( $real === $ex || strpos( $real, $ex . '/' ) === 0 ) { $skip = true; break; }
                    }
                    if ( $skip ) continue;
                    if ( $item->getSize() > $max_bytes ) {
                        $this->log( 'Skipping large file (' . size_format( $item->getSize() ) . '): ' . $item->getFilename() );
                        continue;
                    }
                    $files[] = $real;
                }
            } catch ( \Exception $e ) {
                $this->log( 'Scan warning: ' . $e->getMessage() );
            }
        }

        return array_values( array_unique( $files ) );
    }

    /* ═══════════════════════════════════
       DATABASE DUMP
    ═══════════════════════════════════ */

    private function dump_database( array $exclude = [] ) {
        global $wpdb;
        $dest = $this->backup_dir . 'database.sql';
        global $wp_filesystem;
        if ( empty( $wp_filesystem ) ) { require_once ABSPATH . 'wp-admin/includes/file.php'; WP_Filesystem(); }
        $sql_content = '';
        $sql_content .= "-- BackShift | " . get_site_url() . " | " . current_time( 'mysql' ) . "\n\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n";

        foreach ( $wpdb->get_col( 'SHOW TABLES' ) as $table ) {
            if ( in_array( $table, $exclude, true ) ) continue;

            $create = $wpdb->get_row( $wpdb->prepare( "SHOW CREATE TABLE %i", $table ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder,WordPress.DB.DirectDatabaseQuery.SchemaChange,PluginCheck.Security.DirectDB.UnescapedDBParameter -- schema introspection for backup
            $sql_content .= "DROP TABLE IF EXISTS `$table`;\n" . $create[1] . ";\n\n";

            // 2000-row batches (4x faster than 500 on large tables)
            $batch = 2000;
            $off   = 0;
            do {
                $rows = $wpdb->get_results(
                    $wpdb->prepare( "SELECT * FROM %i LIMIT %d OFFSET %d", $table, $batch, $off ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder,PluginCheck.Security.DirectDB.UnescapedDBParameter -- reading all DB tables for backup
                    ARRAY_A
                );
                if ( $rows ) {
                    $vals = array_map( function( $row ) use ( $wpdb ) {
                        $cols = array_map(
                            fn( $v ) => $v === null ? 'NULL' : "'" . $wpdb->_real_escape( $v ) . "'",
                            array_values( $row )
                        );
                        return '(' . implode( ', ', $cols ) . ')';
                    }, $rows );
                    // INSERT IGNORE avoids duplicate-key errors on restore
                    $sql_content .= "INSERT IGNORE INTO `$table` VALUES\n" . implode( ",\n", $vals ) . ";\n\n";
                }
                $off += $batch;
            } while ( count( $rows ?? [] ) === $batch );
        }

        $sql_content .= "SET FOREIGN_KEY_CHECKS=1;\n";
        $wp_filesystem->put_contents( $dest, $sql_content, FS_CHMOD_FILE );
        return $dest;
    }

    /* ═══════════════════════════════════
       ZIP / PACK HELPERS
    ═══════════════════════════════════ */

    private function init_zip() {
        $zip    = new ZipArchive();
        $opened = $zip->open( $this->backup_dir . 'files.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE );
        if ( $opened !== true ) return false;
        $zip->addFromString( 'backshift.sig', 'BackShift' );
        return $zip->close();
    }

    private function pack_archive() {
        $archive = BKSH_BACKUP_DIR . 'backshift-' . current_time( 'Ymd-His' ) . '-' . substr( str_replace( '-', '', $this->backup_id ), 0, 20 ) . '.zip';
        $zip     = new ZipArchive();
        if ( $zip->open( $archive, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
            return new WP_Error( 'pack_open', 'Cannot create .zip archive.' );
        }

        // Files to include in the final archive — only add files.zip if it was actually created
        $include_names = [ 'database.sql', 'manifest.json', 'backup.log' ];
        $zip_path = $this->backup_dir . 'files.zip';
        if ( file_exists( $zip_path ) && filesize( $zip_path ) > 22 ) {
            $include_names[] = 'files.zip';
        }

        foreach ( glob( $this->backup_dir . '*' ) as $file ) {
            if ( ! is_file( $file ) ) continue;
            $name = basename( $file );
            if ( ! in_array( $name, $include_names, true ) ) continue;
            $zip->addFile( $file, $name );
            $this->log( '  + ' . $name . ' (' . size_format( filesize( $file ) ) . ')' );
        }

        if ( ! $zip->close() || ! file_exists( $archive ) ) {
            return new WP_Error( 'pack_close', '.zip close() failed.' );
        }
        return $archive;
    }

    private function list_entries( $path ) {
        $zip = new ZipArchive();
        $out = [];
        if ( $zip->open( $path ) === true ) {
            for ( $i = 0; $i < $zip->numFiles; $i++ ) $out[] = $zip->getNameIndex( $i );
            $zip->close();
        }
        return $out;
    }

    /* ═══════════════════════════════════
       MISC HELPERS
    ═══════════════════════════════════ */

    private function cleanup_temp() {
        foreach ( glob( $this->backup_dir . '{,.}*', GLOB_BRACE ) as $f ) {
            if ( is_file( $f ) ) wp_delete_file( $f );
        }
        @rmdir( $this->backup_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
        delete_option( $this->state_key() );
        delete_option( $this->cancel_key() );
    }


    private function db_insert( $opts, $status ) {
        if ( $status === 'running' ) {
            do_action( 'bksh_backup_started', $this->backup_id, $opts['label'] ?? $this->backup_id );
        }
        global $wpdb;
        $wpdb->insert( $wpdb->prefix . 'bksh_backups', [
            'backup_id'   => $this->backup_id,
            'label'       => sanitize_text_field( $opts['label'] ) ?: 'Backup ' . current_time( 'Y-m-d H:i' ),
            'type'        => $opts['type'],
            'status'      => $status,
            'storage'     => $opts['storage'],
            'site_url'    => get_site_url(),
            'wp_version'  => get_bloginfo( 'version' ),
            'php_version' => PHP_VERSION,
            'started_at'  => current_time( 'mysql' ),
        ] );
    }

    private function db_update( $status, $file_path = '', $storage_path = '', $size = 0 ) {
        global $wpdb;
        
        // First update the essential fields (fast)
        $fields = [
            'status'       => $status,
            'file_path'    => $file_path,
            'storage_path' => $storage_path,
            'size'         => $size,
            'completed_at' => current_time( 'mysql' ),
        ];
        
        $result = $wpdb->update( $wpdb->prefix . 'bksh_backups', $fields, [ 'backup_id' => $this->backup_id ] );
        if ( $result === false ) {
            // Log the error but don't fail - database might be locked
            error_log( 'BackShift: db_update failed for backup ' . $this->backup_id . ': ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- error reporting for critical backup operations
        }
        
        // Then update the log separately to avoid slow queries on large log strings
        if ( ! empty( $this->log ) ) {
            $log_content = implode( "\n", $this->log );
            $wpdb->update(
                $wpdb->prefix . 'bksh_backups',
                [ 'log' => $log_content ],
                [ 'backup_id' => $this->backup_id ]
            );
        }

        // Calculate duration entirely in MySQL — TIMESTAMPDIFF on two columns in the same row
        // avoids all PHP timezone math since both values share the same timezone offset.
        if ( $status === 'completed' || $status === 'failed' ) {
            $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                "UPDATE {$wpdb->prefix}bksh_backups SET duration_secs = TIMESTAMPDIFF(SECOND, started_at, completed_at) WHERE backup_id = %s AND started_at IS NOT NULL",
                $this->backup_id
            ) );
        }

        // Fire status-specific hooks AFTER the row is updated so listeners (e.g. BKSH_Notifications) read current data.
        if ( $status === 'completed' ) {
            do_action( 'bksh_backup_completed', $this->backup_id, $file_path ? basename( $file_path ) : $this->backup_id );
            $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bksh_backups WHERE backup_id = %s", $this->backup_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            do_action( 'bksh_backup_finished', $this->backup_id, 'completed', $row );
        } elseif ( $status === 'failed' ) {
            do_action( 'bksh_backup_failed', $this->backup_id, 'Backup failed' );
            $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bksh_backups WHERE backup_id = %s", $this->backup_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            do_action( 'bksh_backup_finished', $this->backup_id, 'failed', $row );
        }
    }

    /* ═══════════════════════════════════
       LOG FILE ACCESS (for log viewer)
    ═══════════════════════════════════ */

    public static function get_log_for_backup( $backup_id ) {
        $backup_id = sanitize_key( $backup_id );

        // 1. Live temp file — only exists while backup is running
        $log_path = trailingslashit( BKSH_BACKUP_DIR . $backup_id ) . 'backup.log';
        if ( file_exists( $log_path ) ) {
            return file_get_contents( $log_path );
        }

        // 2. notes column in DB — written by db_update() on every status change
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT `log`, file_path FROM {$wpdb->prefix}bksh_backups WHERE backup_id = %s",
            $backup_id
        ) );
        if ( $row && ! empty( $row->log ) ) {
            return $row->log;
        }

        // 3. Fallback: read backup.log from inside the zip (for old backups without notes)
        if ( $row && $row->file_path && file_exists( $row->file_path ) ) {
            $zip = new ZipArchive();
            if ( $zip->open( $row->file_path ) === true ) {
                $log = $zip->getFromName( 'backup.log' );
                $zip->close();
                if ( $log !== false && $log !== '' ) return $log;
            }
        }

        return null;
    }
}
