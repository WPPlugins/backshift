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
if ( ! defined( 'ABSPATH' ) ) exit;

class BKSH_Restore_Engine {

    private $log = [];

    /**
     * Restore a .zip archive.
     *
     * @param array $options {
     *   file_path      string  Path to .zip file
     *   restore_db     bool
     *   restore_files  bool
     *   old_url        string  Migration: original site URL (auto-detected from manifest)
     *   new_url        string  Migration: new site URL (leave empty to keep same)
     *   old_prefix     string  Original DB prefix
     *   new_prefix     string  New DB prefix (leave empty to keep same)
     * }
     */
    public function run( array $options ) {
        $defaults = [
            'file_path'        => '',
            'restore_db'       => true,
            'restore_files'    => true,
            'old_url'          => '',
            'new_url'          => '',
            'old_prefix'       => '',
            'new_prefix'       => '',
            'source_backup_id' => 0, // DB row id of the backup being restored (for post-restore upsert)
        ];
        $opts = wp_parse_args( $options, $defaults );

        if ( empty( $opts['file_path'] ) || ! file_exists( $opts['file_path'] ) ) {
            return new WP_Error( 'file_missing', 'Backup file not found.' );
        }

        // Determine a label for the restore
        $restore_label = basename( $opts['file_path'] );
        $restore_id    = 'restore_' . time();

        // Give restore plenty of time — large backups can take several minutes.
        set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.DiscouragedFunctions.set_time_limit_set_time_limit,Squiz.PHP.DiscouragedFunctions.Discouraged -- necessary for restore operations

        // Fire restore started hook for other listeners.
        do_action( 'bksh_restore_started', $restore_id, $restore_label );

        $extract_dir = BKSH_BACKUP_DIR . $restore_id . '/';
        wp_mkdir_p( $extract_dir );

        try {
            // Extract archive
            $this->log( 'Extracting archive…' );
            $this->extract( $opts['file_path'], $extract_dir );

            // Read manifest — required for valid BackShift backups
            $manifest = [];
            if ( ! file_exists( $extract_dir . 'manifest.json' ) ) {
                throw new Exception( 'Invalid backup: manifest.json not found. This does not appear to be a BackShift backup archive.' );
            }
            $manifest = json_decode( file_get_contents( $extract_dir . 'manifest.json' ), true );
            if ( empty( $manifest ) || empty( $manifest['plugin'] ) || $manifest['plugin'] !== 'backshift' ) {
                throw new Exception( 'Invalid backup: manifest.json is missing or not a BackShift backup. Restore aborted.' );
            }
            if ( ! file_exists( $extract_dir . 'database.sql' ) && ! file_exists( $extract_dir . 'files.zip' ) ) {
                throw new Exception( 'Invalid backup: no database.sql or files.zip found. This archive contains no restorable content.' );
            }

            // Auto-fill migration URLs from manifest
            if ( empty( $opts['old_url'] ) && ! empty( $manifest['site_url'] ) ) {
                $opts['old_url'] = $manifest['site_url'];
            }
            if ( empty( $opts['old_prefix'] ) && ! empty( $manifest['db_prefix'] ) ) {
                $opts['old_prefix'] = $manifest['db_prefix'];
            }

            $is_migration = ! empty( $opts['new_url'] ) && $opts['new_url'] !== $opts['old_url'];

            // Restore database
            if ( $opts['restore_db'] && file_exists( $extract_dir . 'database.sql' ) ) {
                $this->log( 'Restoring database…' );
                $sql = file_get_contents( $extract_dir . 'database.sql' );

                if ( $is_migration ) {
                    $this->log( "Migrating URLs: {$opts['old_url']} → {$opts['new_url']}" );
                    $sql = $this->migrate_sql( $sql, $opts );
                }

                // BUG FIX #2 & #3: Snapshot the source backup row BEFORE the DB is
                // overwritten.  After import_sql() the bksh_backups table is replaced
                // by the archived one, which either:
                //   (a) does not contain this row at all — it was created after the
                //       snapshot was taken — so the backup disappears from Existing
                //       Backups (Bug #2), or
                //   (b) contains the row with status = 'running' (it was in progress
                //       when the backup was taken) — sanitize_backup_statuses_after_restore()
                //       then marks it 'failed', which shows in the Backup Log (Bug #3).
                // We re-insert / upsert the row with status = 'completed' immediately
                // after the import so neither problem occurs.
                global $wpdb;
                $source_backup_row = null;
                if ( ! empty( $opts['source_backup_id'] ) ) {
                    $source_backup_row = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off lookup after restore; caching would return stale data
                        "SELECT * FROM `{$wpdb->prefix}bksh_backups` WHERE id = %d",
                        intval( $opts['source_backup_id'] )
                    ), ARRAY_A );
                }

                $result = $this->import_sql( $sql );
                if ( is_wp_error( $result ) ) throw new Exception( $result->get_error_message() );
                $this->log( 'Database restored.' );

                // Re-insert the source backup row so it stays visible and shows
                // status = 'completed' (not 'failed') after the restore.
                $exclude_backup_id = '';
                if ( $source_backup_row ) {
                    $source_backup_row['status'] = 'completed';
                    // UPSERT: replace any existing row with same id/backup_id; otherwise insert fresh.
                    $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                        "INSERT INTO `{$wpdb->prefix}bksh_backups`
                            (id, backup_id, label, type, status, file_path, storage_path, size, created_at, completed_at, notes)
                         VALUES (%d, %s, %s, %s, 'completed', %s, %s, %d, %s, %s, %s)
                         ON DUPLICATE KEY UPDATE
                            status       = 'completed',
                            label        = VALUES(label),
                            file_path    = VALUES(file_path),
                            storage_path = VALUES(storage_path),
                            size         = VALUES(size),
                            notes        = VALUES(notes)",
                        $source_backup_row['id'],
                        $source_backup_row['backup_id'],
                        $source_backup_row['label']        ?? '',
                        $source_backup_row['type']         ?? 'full',
                        $source_backup_row['file_path']    ?? '',
                        $source_backup_row['storage_path'] ?? '',
                        $source_backup_row['size']         ?? 0,
                        $source_backup_row['created_at']   ?? current_time( 'mysql' ),
                        $source_backup_row['completed_at'] ?? current_time( 'mysql' ),
                        $source_backup_row['notes']        ?? ''
                    ) );
                    $exclude_backup_id = $source_backup_row['backup_id'] ?? '';
                    $this->log( 'Source backup row restored/updated in backup list.' );
                }

                // After a DB restore the restored DB may contain backup rows still
                // marked 'running' (they were running or pending at backup time).
                // Fix them immediately so they never show misleading statuses.
                // Exclude the source backup — it was just re-inserted as 'completed'.
                // Also delete the stuck-check transient so cleanup_stuck_backups()
                // will re-run on the very next page load instead of waiting for
                // its 10-minute window to expire.
                $this->sanitize_backup_statuses_after_restore( $exclude_backup_id );
            }

            // Restore files
            if ( $opts['restore_files'] && file_exists( $extract_dir . 'files.zip' ) ) {
                $this->log( 'Restoring files…' );
                $result = $this->restore_files( $extract_dir . 'files.zip' );
                if ( is_wp_error( $result ) ) throw new Exception( $result->get_error_message() );
                $this->log( 'Files restored.' );
            }

            // Update wp-config if migration
            if ( $is_migration ) {
                $this->update_wpconfig( $opts );
            }

            // Flush rewrite rules on next load
            update_option( 'bksh_flush_rewrite', 1 );

            $this->cleanup( $extract_dir );
            $this->log( 'Restore completed successfully.' );

            do_action( 'bksh_restore_completed', $restore_id, $restore_label );

            return [ 'success' => true, 'log' => $this->log, 'migration' => $is_migration ];

        } catch ( Exception $e ) {
            $this->cleanup( $extract_dir );
            $this->log( 'ERROR: ' . $e->getMessage() );

            do_action( 'bksh_restore_failed', $restore_id, $e->getMessage() );

            return new WP_Error( 'restore_failed', $e->getMessage(), [ 'log' => $this->log ] );
        }
    }

    /**
     * After a DB restore the restored database may contain backup rows that were
     * marked 'running' at the time the backup snapshot was taken.  Those rows will
     * never transition to any other status on their own — the processes that would
     * have updated them are long gone.  We fix them to 'failed' immediately and
     * also delete the cleanup transient so cleanup_stuck_backups() re-runs on the
     * very next page load instead of sleeping through its 10-minute window.
     */
    private function sanitize_backup_statuses_after_restore( string $exclude_backup_id = '' ): void {
        global $wpdb;

        // Mark every 'running' backup as failed with a clear reason.
        // The source backup used for this restore is excluded: it was just
        // re-inserted with status = 'completed' and must not be overwritten here.
        if ( $exclude_backup_id ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $updated = $wpdb->query( $wpdb->prepare(
                "UPDATE `{$wpdb->prefix}bksh_backups`
                 SET `status` = 'failed',
                     `label`  = CONCAT( COALESCE(`label`,''), ' [interrupted by restore]' )
                 WHERE `status` = 'running'
                   AND `backup_id` != %s",
                $exclude_backup_id
            ) );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
            $updated = $wpdb->query(
                "UPDATE `{$wpdb->prefix}bksh_backups`
                 SET `status` = 'failed',
                     `label`  = CONCAT( COALESCE(`label`,''), ' [interrupted by restore]' )
                 WHERE `status` = 'running'"
            );
        }

        // Remove the transient so cleanup_stuck_backups() is not skipped on next init.
        delete_transient( 'bksh_stuck_backup_check' );

        if ( $updated ) {
            $this->log( "Fixed {$updated} backup row(s) left in 'running' state after DB restore." );
        }
    }

    private function extract( $archive, $dest ) {
        if ( ! class_exists( 'ZipArchive' ) ) {
            throw new Exception( 'ZipArchive not available.' );
        }
        $zip = new ZipArchive();
        if ( $zip->open( $archive ) !== true ) {
            throw new Exception( 'Cannot open archive.' );
        }
        $zip->extractTo( $dest );
        $zip->close();
    }

    private function migrate_sql( $sql, $opts ) {
        // Handle prefix rename
        $safe_prefix = '/^[A-Za-z0-9_]{1,40}$/';
        if ( ! empty( $opts['old_prefix'] ) && ! empty( $opts['new_prefix'] ) && $opts['old_prefix'] !== $opts['new_prefix']
            && preg_match( $safe_prefix, $opts['old_prefix'] ) && preg_match( $safe_prefix, $opts['new_prefix'] ) ) {
            $sql = str_replace(
                [ "CREATE TABLE `{$opts['old_prefix']}", "INSERT INTO `{$opts['old_prefix']}", "DROP TABLE IF EXISTS `{$opts['old_prefix']}" ],
                [ "CREATE TABLE `{$opts['new_prefix']}", "INSERT INTO `{$opts['new_prefix']}", "DROP TABLE IF EXISTS `{$opts['new_prefix']}" ],
                $sql
            );
        }

        // Standard URL replacement (handles serialized data)
        $sql = $this->serialized_replace( $opts['old_url'], $opts['new_url'], $sql );

        // Handle http/https variants
        $old_http  = str_replace( 'https://', 'http://',  $opts['old_url'] );
        $new_http  = str_replace( 'https://', 'http://',  $opts['new_url'] );
        $old_https = str_replace( 'http://', 'https://',  $opts['old_url'] );
        $new_https = str_replace( 'http://', 'https://',  $opts['new_url'] );

        if ( $old_http !== $opts['old_url'] ) {
            $sql = $this->serialized_replace( $old_http, $new_http, $sql );
        }

        return $sql;
    }

    /**
     * Replace URLs in SQL including serialized PHP strings.
     * Properly adjusts byte-length markers.
     */
    private function serialized_replace( $old, $new, $sql ) {
        // Simple direct replacement first
        $sql = str_replace( $old, $new, $sql );

        // Fix serialized string lengths
        $old_len = strlen( $old );
        $new_len = strlen( $new );

        if ( $old_len !== $new_len ) {
            $sql = preg_replace_callback(
                '/s:(\d+):"([^"]*' . preg_quote( $new, '/' ) . '[^"]*)";/',
                function( $matches ) use ( $new ) {
                    $actual_len = strlen( $matches[2] );
                    return "s:{$actual_len}:\"{$matches[2]}\";";
                },
                $sql
            );
        }

        return $sql;
    }

    private function import_sql( $sql ) {
        global $wpdb;

        // Split into individual queries
        $queries = preg_split( '/;\s*\n/', $sql );

        foreach ( $queries as $query ) {
            $query = trim( $query );
            if ( empty( $query ) || strpos( $query, '--' ) === 0 ) continue;

            $wpdb->query( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL imported from trusted backup file, cannot be parameterized
            if ( $wpdb->last_error ) {
                if ( defined('WP_DEBUG') && WP_DEBUG ) { error_log( '[BackShift Restore] SQL error: ' . $wpdb->last_error . ' on: ' . substr( $query, 0, 100 ) ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                // Non-fatal: log and continue
            }
        }

        return true;
    }

    private function restore_files( $zip_path ) {
        $zip = new ZipArchive();
        if ( $zip->open( $zip_path ) !== true ) {
            return new WP_Error( 'zip_open_failed', 'Cannot open files.zip.' );
        }
        // get_home_path() = actual site root; ABSPATH differs in subdirectory installs.
        $zip->extractTo( get_home_path() );
        $zip->close();
        return true;
    }

    private function update_wpconfig( $opts ) {
        // wp-config.php must be edited in place after a restore (table prefix / URL), so ABSPATH is intentional here.
        // It may also live one directory above the WordPress root.
        $config = ABSPATH . 'wp-config.php';
        if ( ! file_exists( $config ) && file_exists( dirname( ABSPATH ) . '/wp-config.php' ) && ! file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) {
            $config = dirname( ABSPATH ) . '/wp-config.php';
        }
        if ( ! file_exists( $config ) || ! wp_is_writable( $config ) ) return;

        $content = file_get_contents( $config );

        // Update prefix
        if ( ! empty( $opts['new_prefix'] ) && preg_match( '/^[A-Za-z0-9_]{1,40}$/', $opts['new_prefix'] ) ) {
            $content = preg_replace(
                "/\\\$table_prefix\s*=\s*['\"][^'\"]*['\"];/",
                "\$table_prefix = '{$opts['new_prefix']}';",
                $content
            );
        }

        // Update URLs if defined in some configs (optional but good)
        if ( ! empty( $opts['new_url'] ) && ! empty( $opts['old_url'] ) ) {
            $content = str_replace( $opts['old_url'], $opts['new_url'], $content );
        }

        file_put_contents( $config, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected -- intentional: restore updates wp-config.php.
        $this->log( 'wp-config.php updated.' );
    }

    private function cleanup( $dir ) {
        if ( ! is_dir( $dir ) ) return;
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ( $files as $f ) {
            if ( $f->isDir() ) { @rmdir( $f->getRealPath() ); } else { wp_delete_file( $f->getRealPath() ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
        }
        @rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
    }

    private function log( $msg ) {
        $this->log[] = '[' . gmdate( 'H:i:s' ) . '] ' . $msg;
        if ( defined('WP_DEBUG') && WP_DEBUG ) { error_log( '[BackShift Restore] ' . $msg ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
    }
}
