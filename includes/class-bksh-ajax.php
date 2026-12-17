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
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin custom tables, real-time data, caching not appropriate
// phpcs:disable WordPress.Security.NonceVerification.Missing -- all public methods call $this->verify() which performs nonce verification before any $_POST/$_FILES/$_GET access
if ( ! defined( 'ABSPATH' ) ) exit;

class BKSH_Ajax {

    public function __construct() {
        /* ── Free AJAX actions ── */
        $free_actions = [
            'backup_init', 'backup_chunk', 'backup_finalise', 'backup_cancel',
            'delete_backup', 'restore_backup',
            'save_settings', 'get_status',
            'upload_backup', 'upload_chunk', 'upload_assemble',
            'save_backup_path', 'test_backup_path',
            'get_backup_log', 'download_archive', 'get_backup_url',
            // ── Schedule actions ──
            'save_schedule', 'toggle_schedule', 'delete_schedule',
            'delete_all_backups', 'reset_settings',
            // ── Log management ──
            'clear_backup_log',
        ];

        foreach ( $free_actions as $action ) {
            add_action( 'wp_ajax_bksh_' . $action, [ $this, $action ] );
        }

        /* Legacy alias */
        add_action( 'wp_ajax_bksh_start_backup', [ $this, 'backup_init' ] );

        /*
         * Serve backup file — token-authenticated via hash_hmac SHA-256, no WP login required.
         * The token is validated inside serve_backup() before any file is served.
         */
        add_action( 'wp_ajax_nopriv_bksh_serve_backup', [ $this, 'serve_backup' ] );
        add_action( 'wp_ajax_bksh_serve_backup',        [ $this, 'serve_backup' ] );

        /*
         * ── Background self-runner — no WP login required ──
         * Allows the server to continue a backup without browser or WP-Cron.
         * Token-authenticated via hash_hmac SHA-256; backup_id validated.
         */
        add_action( 'wp_ajax_nopriv_bksh_background_run', [ $this, 'background_run' ] );
        add_action( 'wp_ajax_bksh_background_run',        [ $this, 'background_run' ] );


    }

    /**
     * Verify current user has manage_options capability and a valid nonce.
     * Terminates execution on failure.
     */
    private function verify() {
        if ( ! current_user_can( 'manage_options' ) ) {
            while ( ob_get_level() ) ob_end_clean();
            wp_send_json_error( [ 'message' => 'Access denied: insufficient permissions.' ], 403 );
            wp_die();
        }
        if ( ! check_ajax_referer( 'bksh_nonce', 'nonce', false ) ) {
            while ( ob_get_level() ) ob_end_clean();
            wp_send_json_error( [ 'message' => 'Access denied: security token expired. Please reload the page and try again.' ], 403 );
            wp_die();
        }
    }

    /**
     * Confirm a given absolute path is within the allowed backup directory.
     * Prevents directory traversal and arbitrary file access.
     *
     * @param string $path Absolute path to check.
     * @return bool True if path is inside BKSH_BACKUP_DIR.
     */
    private function is_within_backup_dir( $path ) {
        // Try realpath first (works when directories already exist).
        $real_path = realpath( $path );
        $real_base = realpath( BKSH_BACKUP_DIR );

        if ( false !== $real_path && false !== $real_base ) {
            return strpos( trailingslashit( $real_path ), trailingslashit( $real_base ) ) === 0;
        }

        // Fallback: normalise the path strings without requiring the directories
        // to exist on disk yet (e.g. before the backup dir is first created).
        $norm_path = trailingslashit( wp_normalize_path( $path ) );
        $norm_base = trailingslashit( wp_normalize_path( BKSH_BACKUP_DIR ) );

        if ( empty( $norm_path ) || empty( $norm_base ) ) {
            return false;
        }

        return strpos( $norm_path, $norm_base ) === 0;
    }

    /**
     * Calculate the next run timestamp for a given frequency and time-of-day.
     *
     * @param string $frequency  hourly|daily|weekly|monthly
     * @param string $time_of_day HH:MM
     * @return string MySQL UTC datetime string
     */
    private function calculate_next_run( $frequency, $time_of_day, $skip_today = false ) {
        $now        = current_time( 'timestamp', true ); // UTC
        $parts      = explode( ':', $time_of_day );
        $hour       = isset( $parts[0] ) ? intval( $parts[0] ) : 2;
        $minute     = isset( $parts[1] ) ? intval( $parts[1] ) : 0;

        // Build today's scheduled time in UTC
        $today_run = mktime( $hour, $minute, 0, gmdate( 'n', $now ), gmdate( 'j', $now ), gmdate( 'Y', $now ) );

        switch ( $frequency ) {
            case 'hourly':
                $next = $now + 3600;
                break;

            case 'weekly':
                $next = $skip_today ? $today_run + WEEK_IN_SECONDS
                      : ( ( $today_run > $now ) ? $today_run : $today_run + WEEK_IN_SECONDS );
                break;

            case 'monthly':
                $m = intval( gmdate( 'n', $now ) );
                $y = intval( gmdate( 'Y', $now ) );
                if ( $skip_today || $today_run <= $now ) {
                    if ( ++$m > 12 ) { $m = 1; $y++; }
                }
                $next = mktime( $hour, $minute, 0, $m, 1, $y );
                break;

            case 'daily':
            default:
                $next = $skip_today ? $today_run + DAY_IN_SECONDS
                      : ( ( $today_run > $now ) ? $today_run : $today_run + DAY_IN_SECONDS );
                break;
        }

        return gmdate( 'Y-m-d H:i:s', $next );
    }

    // -------------------------------------------------------------------------
    // Backup
    // -------------------------------------------------------------------------

    public function backup_init() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verify() handles nonce; sanitized via sanitize_text_field()
        $raw_includes  = isset( $_POST['include_paths'] ) ? sanitize_text_field( wp_unslash( $_POST['include_paths'] ) ) : '';
        $include_paths = [];
        if ( $raw_includes ) {
            $decoded = json_decode( $raw_includes, true );
            if ( is_array( $decoded ) ) {
                $include_paths = array_map( 'sanitize_text_field', $decoded );
            }
        }
        $engine = new BKSH_Backup_Engine();
        $result = $engine->init( [
            'type'            => sanitize_key( $_POST['type'] ?? 'full' ),  // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
            'storage'         => 'local',
            'label'           => sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
            'exclude_uploads' => ! empty( $_POST['exclude_uploads'] ),  // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
            'include_paths'   => $include_paths,
        ] );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }

        // Always schedule a background cron fallback immediately after init.
        // If the browser tab is closed before the JS can call backup_chunk or
        // backup_finalise (e.g. db-only backup where phase=finalise skips chunks
        // entirely, or the user navigates away right after clicking Run), the
        // cron will pick up and complete the backup server-side.
        $backup_id = $engine->get_backup_id();
        if ( $result['phase'] === 'finalise' ) {
            // DB-only backup: no chunks needed, go straight to finalise.
            wp_schedule_single_event( time() + 45, 'bksh_background_finalise', [ $backup_id ] );
        } else {
            // File backup: schedule first chunk as fallback.
            wp_schedule_single_event( time() + 45, 'bksh_background_chunk', [ $backup_id ] );
        }

        // Also fire a non-blocking loopback request so the backup continues
        // server-side immediately — independent of WP-Cron and the browser.
        // This is the primary mechanism; the cron above is the secondary fallback.
        self::bksh_spawn_background_runner( $backup_id );

        wp_send_json_success( array_merge( $result, [ 'backup_id' => $backup_id ] ) );
    }

    public function backup_chunk() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        $backup_id = sanitize_text_field( wp_unslash( $_POST['backup_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce

        // Browser is actively requesting chunks — cancel any pending background cron
        // so cron and browser never process the same chunk concurrently.
        wp_clear_scheduled_hook( 'bksh_background_chunk',    [ $backup_id ] );
        wp_clear_scheduled_hook( 'bksh_background_finalise', [ $backup_id ] );

        // Set the browser-active lock — background_run checks this and exits if set.
        // TTL of 60 s: if the browser doesn't call again within 60 s, the lock
        // expires and the background runner will take over on the next poll.
        set_transient( 'bksh_bg_lock_' . $backup_id, 1, 60 );

        $engine = new BKSH_Backup_Engine( $backup_id );
        $result = $engine->process_chunk();
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }

        // Schedule a background cron fallback: if the browser does not request
        // the next chunk within 45 seconds (tab closed, navigated away, network
        // drop) the cron job will continue the backup server-side.
        if ( $result['phase'] !== 'finalise' ) {
            wp_schedule_single_event( time() + 45, 'bksh_background_chunk', [ $backup_id ] );
        } else {
            wp_schedule_single_event( time() + 45, 'bksh_background_finalise', [ $backup_id ] );
        }

        // Re-spawn the loopback background runner on every chunk reply.
        // The runner exits immediately while the browser lock is set (we just
        // refreshed it above), so there is no duplicate work. But the instant
        // the browser tab closes, the very next runner iteration finds no lock
        // and takes over — much faster than waiting up to 45 s for WP-Cron.
        self::bksh_spawn_background_runner( $backup_id );

        wp_send_json_success( $result );
    }

    public function backup_finalise() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        $backup_id = sanitize_text_field( wp_unslash( $_POST['backup_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce

        // Cancel any pending background cron for this backup — browser is here.
        wp_clear_scheduled_hook( 'bksh_background_chunk',   [ $backup_id ] );
        wp_clear_scheduled_hook( 'bksh_background_finalise', [ $backup_id ] );

        // Claim the browser-active lock so background_run() sees the browser is
        // present and exits without also calling finalise() — preventing duplicate
        // log entries and double archive-packing.  TTL of 300 s covers the full
        // pack_archive step even on very large sites.
        set_transient( 'bksh_bg_lock_' . $backup_id, 1, 300 );

        // Schedule a NEW fallback in case the browser navigates away during the
        // (potentially slow) pack_archive step.  The engine is idempotent: if the
        // browser completes finalise first, cleanup_temp() removes the state option
        // and the cron becomes a no-op.
        wp_schedule_single_event( time() + 120, 'bksh_background_finalise', [ $backup_id ] );

        $engine = new BKSH_Backup_Engine( $backup_id );
        $result = $engine->finalise();

        // Finalise completed (success or failure) — cancel the safety-net cron and lock.
        wp_clear_scheduled_hook( 'bksh_background_finalise', [ $backup_id ] );
        delete_transient( 'bksh_bg_lock_' . $backup_id );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }

        wp_send_json_success( $result );
    }

    public function backup_cancel() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        $engine = new BKSH_Backup_Engine( sanitize_text_field( wp_unslash( $_POST['backup_id'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $engine->cancel();
        wp_send_json_success( [ 'message' => 'Backup cancelled.' ] );
    }

    // -------------------------------------------------------------------------
    // Background self-runner
    // -------------------------------------------------------------------------

    /**
     * Token-authenticated endpoint that continues a backup entirely server-side.
     * Called via a non-blocking loopback HTTP request from backup_init/backup_chunk
     * so the backup survives even when the browser tab is closed and WP-Cron has
     * not fired yet (DISABLE_WP_CRON, no site visitors, etc.).
     *
     * Security: token = hash_hmac('sha256', 'run|' . backup_id, wp_salt('auth')).
     * No WP login required — the token is the authentication.
     */
    public function background_run() {
        // Prevent PHP from aborting when the HTTP client disconnects.
        ignore_user_abort( true );
        set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.DiscouragedFunctions.set_time_limit_set_time_limit,Squiz.PHP.DiscouragedFunctions.Discouraged -- necessary for background backup operations

        $backup_id = sanitize_text_field( wp_unslash( $_POST['backup_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- token-authenticated
        $token     = sanitize_text_field( wp_unslash( $_POST['token']     ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

        // Validate token
        $expected = self::sign( 'run|' . $backup_id );
        if ( empty( $backup_id ) || ! hash_equals( $expected, $token ) ) {
            wp_send_json_error( [ 'message' => 'Invalid token.' ], 403 );
        }

        // Check backup still exists and is running
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT status FROM {$wpdb->prefix}bksh_backups WHERE backup_id=%s", $backup_id
        ) );
        if ( ! $row || ! in_array( $row->status, [ 'running', 'finalising' ], true ) ) {
            wp_send_json_success( [ 'message' => 'Nothing to do.' ] );
        }

        // Acquire an exclusive lock so the background runner and the browser's
        // chunk loop never process the same backup simultaneously.
        // If the browser is actively chunking, the lock will be held and we exit.
        $lock_key  = 'bksh_bg_lock_' . $backup_id;
        $lock_ttl  = 60; // seconds — browser must call backup_chunk within this window
        if ( get_transient( $lock_key ) ) {
            // Browser is actively running chunks — background runner not needed yet.
            wp_send_json_success( [ 'message' => 'Browser chunk loop is active.' ] );
        }
        set_transient( $lock_key, 1, $lock_ttl );

        // Send response immediately so the HTTP client (which is us) can disconnect.
        // The backup continues running after the response is flushed.
        wp_send_json_success( [ 'message' => 'Background runner started.' ] );

        // Flush output buffers and close the HTTP connection.
        while ( ob_get_level() ) ob_end_flush();
        flush();
        if ( function_exists( 'fastcgi_finish_request' ) ) {
            fastcgi_finish_request();
        }

        // Continue backup server-side — loop chunks then finalise.
        $engine = new BKSH_Backup_Engine( $backup_id );

        // Check state to know which phase to run
        wp_cache_delete( 'bksh_state_' . $backup_id, 'options' );
        $state = get_option( 'bksh_state_' . $backup_id );
        if ( ! $state ) {
            delete_transient( $lock_key );
            $engine->finalise();
            return;
        }

        $phase = $state['phase'] ?? 'files';

        if ( $phase === 'finalise' ) {
            // Re-check the lock: backup_finalise() sets it with a 300-second TTL when
            // the browser is handling finalise. If set now, the browser got here first —
            // the engine's idempotence guard will catch it anyway, but skip the call
            // entirely to avoid the duplicate log entries.
            wp_cache_delete( $lock_key, 'transient' );
            if ( get_transient( $lock_key ) ) {
                // Browser is finalising — background runner not needed.
                return;
            }
            delete_transient( $lock_key );
            $engine->finalise();
            return;
        }

        // Chunk loop — refresh lock on each iteration
        $max_iterations = 500; // safety cap
        $i = 0;
        while ( $i++ < $max_iterations ) {
            // Refresh lock so browser can still take over
            set_transient( $lock_key, 1, $lock_ttl );

            // If browser has taken over (it sets its own lock), stop background runner
            // — this is detected via the cancel key or by the state being gone.
            if ( get_option( 'bksh_cancel_' . $backup_id ) ) break;

            $result = ( new BKSH_Backup_Engine( $backup_id ) )->process_chunk();
            if ( is_wp_error( $result ) ) break;
            if ( $result['phase'] === 'finalise' ) {
                delete_transient( $lock_key );
                ( new BKSH_Backup_Engine( $backup_id ) )->finalise();
                break;
            }
        }

        delete_transient( $lock_key );
    }

    /**
     * Fire a non-blocking loopback HTTP POST to bksh_background_run.
     * Returns immediately — the loopback request runs independently in the background.
     *
     * @param string $backup_id UUID of the running backup.
     */
    /**
     * Sign a value with the site's auth salt. The purpose prefix keeps tokens for
     * different actions (background run vs. download) from being interchangeable.
     */
    private static function sign( string $data ): string {
        return hash_hmac( 'sha256', $data, wp_salt( 'auth' ) );
    }

    public static function bksh_spawn_background_runner( string $backup_id ): void {
        if ( empty( $backup_id ) ) return;

        $token = self::sign( 'run|' . $backup_id );
        $url   = admin_url( 'admin-ajax.php' );

        wp_remote_post( $url, [
            'timeout'   => 0.01,   // fire-and-forget — don't wait for response
            'blocking'  => false,
            'sslverify' => apply_filters( 'bksh_https_local_ssl_verify', false ),
            'body'      => [
                'action'    => 'bksh_background_run',
                'backup_id' => $backup_id,
                'token'     => $token,
            ],
        ] );
    }


    public function delete_backup() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        global $wpdb;
        $id  = intval( $_POST['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bksh_backups WHERE id=%d", $id ) );
        if ( $row && $row->file_path && file_exists( $row->file_path ) ) {
            wp_delete_file( $row->file_path );
        }
        if ( $row ) {
            do_action( 'bksh_backup_deleted', $row->backup_id, $row->label ?: $row->backup_id );
        }
        $wpdb->delete( $wpdb->prefix . 'bksh_backups', [ 'id' => $id ] );
        wp_send_json_success( [ 'message' => 'Backup deleted.' ] );
    }

    public function delete_all_backups() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        global $wpdb;
        $rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}bksh_backups" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- no user input, full table needed to delete physical files
        $deleted = 0;
        foreach ( $rows as $row ) {
            if ( $row->file_path && file_exists( $row->file_path ) ) {
                wp_delete_file( $row->file_path );
            }
            do_action( 'bksh_backup_deleted', $row->backup_id, $row->label ?: $row->backup_id );
            $deleted++;
        }
        $wpdb->query( "DELETE FROM {$wpdb->prefix}bksh_backups" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- no user input, intentional full table delete
        wp_send_json_success( [ 'message' => $deleted . ' backup(s) permanently deleted.' ] );
    }

    public function reset_settings() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        delete_option( 'bksh_settings' );
        wp_send_json_success( [ 'message' => 'All settings have been reset to defaults.' ] );
    }

    /**
     * FIX #1 (Kritiek): $file_path from $_POST is now strictly validated to
     * be inside BKSH_BACKUP_DIR, preventing arbitrary file restore attacks.
     */
    public function restore_backup() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        global $wpdb;
        $id        = intval( $_POST['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $file_path = sanitize_text_field( wp_unslash( $_POST['file_path'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $row       = $id ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bksh_backups WHERE id=%d", $id ) ) : null;

        // Prefer DB record; fall back to directly-uploaded path.
        if ( $row && ! empty( $row->file_path ) && file_exists( $row->file_path ) ) {
            $file_path = $row->file_path;
        } else {
            // JS sends only a filename (not an absolute path) after upload_backup
            // or upload_assemble — resolve it relative to the backup directory.
            if ( ! empty( $file_path ) && ! path_is_absolute( $file_path ) ) {
                $file_path = trailingslashit( BKSH_BACKUP_DIR ) . basename( $file_path );
            }

            if ( ! empty( $file_path ) && file_exists( $file_path ) ) {
                // FIX #1: Reject any path that is not within our backup directory.
                if ( ! $this->is_within_backup_dir( $file_path ) ) {
                    wp_send_json_error( [ 'message' => 'Invalid file path.' ] );
                }
            } else {
                wp_send_json_error( [ 'message' => 'Backup file not found.' ] );
            }
        }

        // Validate migration input: the prefix ends up in SQL and wp-config.php, the URL in the database.
        $new_prefix = sanitize_text_field( wp_unslash( $_POST['new_prefix'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        if ( '' !== $new_prefix && ! preg_match( '/^[A-Za-z0-9_]{1,40}$/', $new_prefix ) ) {
            wp_send_json_error( [ 'message' => 'Invalid table prefix. Use only letters, numbers and underscores.' ] );
        }
        $new_url = untrailingslashit( esc_url_raw( wp_unslash( $_POST['new_url'] ?? '' ), [ 'http', 'https' ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        if ( ! empty( $_POST['new_url'] ) && '' === $new_url ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
            wp_send_json_error( [ 'message' => 'Invalid site URL. Use a full address such as https://example.com.' ] );
        }
        // The restore screen sends no URL. Default to this site's own address, so a backup
        // restored onto a new domain gets its URLs rewritten. On the same site old == new: no change.
        if ( '' === $new_url ) {
            $new_url = untrailingslashit( site_url() );
        }

        $engine = new BKSH_Restore_Engine();
        $result = $engine->run( [
            'file_path'        => $file_path,
            'restore_db'       => ! empty( $_POST['restore_db'] ),    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
            'restore_files'    => ! empty( $_POST['restore_files'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
            'new_url'          => $new_url,
            'new_prefix'       => $new_prefix,
            'source_backup_id' => $row ? (int) $row->id : 0, // needed to preserve the backup row after DB restore
        ] );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message(), 'log' => $result->get_error_data()['log'] ?? [] ] );
        }
        wp_send_json_success( $result );
    }

    // -------------------------------------------------------------------------
    // Upload
    // -------------------------------------------------------------------------

    /**
     * Single-shot backup upload (used by the legacy restore-page dropzone).
     */
    public function upload_backup() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verify() handles nonce; $_FILES is upload data not form POST
        $backup_file_error = isset( $_FILES['backup_file']['error'] ) ? intval( $_FILES['backup_file']['error'] ) : UPLOAD_ERR_NO_FILE; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- intval() sanitizes
        if ( empty( $_FILES['backup_file'] ) || $backup_file_error !== UPLOAD_ERR_OK ) {
            $err_code = $backup_file_error;
            $messages = [
                UPLOAD_ERR_INI_SIZE   => 'File exceeds upload_max_filesize in php.ini.',
                UPLOAD_ERR_FORM_SIZE  => 'File exceeds MAX_FILE_SIZE in the form.',
                UPLOAD_ERR_PARTIAL    => 'File was only partially uploaded.',
                UPLOAD_ERR_NO_FILE    => 'No file was uploaded.',
                UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary upload directory.',
                UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.',
                UPLOAD_ERR_EXTENSION  => 'A PHP extension stopped the upload.',
            ];
            $msg = $messages[ $err_code ] ?? 'Unknown upload error (code ' . $err_code . ').';
            wp_send_json_error( [ 'message' => $msg ] );
        }

        $original_name = sanitize_file_name( wp_unslash( isset( $_FILES['backup_file']['name'] ) ? $_FILES['backup_file']['name'] : '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- verify() handles nonce; isset() validates
        $ext           = strtolower( pathinfo( $original_name, PATHINFO_EXTENSION ) );
        if ( 'zip' !== $ext ) {
            wp_send_json_error( [ 'message' => 'Invalid file type. Only .zip backups are accepted.' ] );
        }

        if ( ! class_exists( 'ZipArchive' ) ) {
            wp_send_json_error( [ 'message' => 'ZipArchive is not available on this server. Cannot validate the uploaded archive.' ] );
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';

        if ( ! is_dir( BKSH_BACKUP_DIR ) ) {
            wp_mkdir_p( BKSH_BACKUP_DIR );
        }

        $dest_filename = 'uploaded-' . sanitize_key( wp_generate_uuid4() ) . '-' . $original_name;
        $dest_path     = trailingslashit( BKSH_BACKUP_DIR ) . $dest_filename;

        // Move directly from PHP's temp dir to our protected backup directory,
        // bypassing wp_handle_upload() which would place the file in the public
        // wp-content/uploads/ folder first — even briefly — exposing it on the web.
        $tmp_name = isset( $_FILES['backup_file']['tmp_name'] ) ? $_FILES['backup_file']['tmp_name'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- server-generated tmp path
        if ( empty( $tmp_name ) || ! is_uploaded_file( $tmp_name ) ) {
            wp_send_json_error( [ 'message' => 'Invalid upload source.' ] );
        }

        $zip = new ZipArchive();
        if ( $zip->open( $tmp_name ) !== true ) {
            wp_send_json_error( [ 'message' => 'Uploaded file is not a valid ZIP archive.' ] );
        }
        $zip->close();

        // Use WP_Filesystem to move file instead of move_uploaded_file()
        WP_Filesystem();
        global $wp_filesystem;
        
        if ( ! $wp_filesystem->copy( $tmp_name, $dest_path ) ) {
            wp_send_json_error( [ 'message' => 'Could not move uploaded file to backup directory.' ] );
        }
        
        // Clean up temp file
        wp_delete_file( $tmp_name );

        wp_send_json_success( [
            'message'   => 'Upload complete.',
            'file_path' => $dest_filename,
            'filename'  => $original_name,
        ] );
    }

    /**
     * FIX #4 (Middel): sanitize_key() used consistently for upload_id in path.
     * FIX #5 (Middel): test_type enabled with explicit ZIP MIME whitelist.
     */
    public function upload_chunk() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }

        $upload_id    = sanitize_text_field( wp_unslash( $_POST['upload_id']    ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $chunk_index  = isset( $_POST['chunk_index'] )  ? intval( $_POST['chunk_index'] )  : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $total_chunks = isset( $_POST['total_chunks'] ) ? intval( $_POST['total_chunks'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $filename     = sanitize_file_name( wp_unslash( $_POST['filename'] ?? 'upload.zip' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce

        if ( empty( $upload_id ) || empty( $_FILES['chunk'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
            wp_send_json_error( [ 'message' => 'Missing upload data.' ] );
        }

        $file_ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
        if ( 'zip' !== $file_ext ) {
            wp_send_json_error( [ 'message' => 'Invalid file type.' ] );
        }

        $tmp_dir = trailingslashit( BKSH_BACKUP_DIR ) . 'tmp-' . sanitize_key( $upload_id ) . '/';
        if ( ! is_dir( $tmp_dir ) ) {
            wp_mkdir_p( $tmp_dir );
        }

        if ( $total_chunks < 1 ) {
            wp_send_json_error( [ 'message' => 'Invalid total_chunks.' ] );
        }
        if ( $chunk_index < 0 || $chunk_index >= $total_chunks ) {
            wp_send_json_error( [ 'message' => 'Invalid chunk index.' ] );
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verify() handles nonce; $_FILES is upload data not form POST
        $chunk_error = isset( $_FILES['chunk']['error'] ) ? intval( $_FILES['chunk']['error'] ) : UPLOAD_ERR_NO_FILE; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- intval() sanitizes
        if ( $chunk_error !== UPLOAD_ERR_OK ) {
            $err_messages = [
                UPLOAD_ERR_INI_SIZE   => 'Chunk exceeds upload_max_filesize in php.ini.',
                UPLOAD_ERR_FORM_SIZE  => 'Chunk exceeds MAX_FILE_SIZE in the form.',
                UPLOAD_ERR_PARTIAL    => 'Chunk was only partially uploaded.',
                UPLOAD_ERR_NO_FILE    => 'No chunk data received.',
                UPLOAD_ERR_NO_TMP_DIR => 'Missing server temp directory.',
                UPLOAD_ERR_CANT_WRITE => 'Failed to write chunk to disk.',
                UPLOAD_ERR_EXTENSION  => 'A PHP extension stopped the upload.',
            ];
            $code = $chunk_error;
            wp_send_json_error( [ 'message' => $err_messages[ $code ] ?? 'Upload error code ' . $code . '.' ] );
        }

        $chunk_path = $tmp_dir . 'chunk-' . $chunk_index;

        if ( ! $this->is_within_backup_dir( $tmp_dir ) ) {
            wp_send_json_error( [ 'message' => 'Invalid upload destination.' ] );
        }

        $tmp_name = isset( $_FILES['chunk']['tmp_name'] ) ? $_FILES['chunk']['tmp_name'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- tmp_name is server-generated, not user input
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        if ( empty( $tmp_name ) || ! is_uploaded_file( $tmp_name ) || ! copy( $tmp_name, $chunk_path ) ) {
            wp_send_json_error( [ 'message' => 'Failed to store chunk ' . $chunk_index . '. Check server temp directory permissions.' ] );
        }

        wp_send_json_success( [
            'message'      => 'Chunk ' . $chunk_index . ' received.',
            'chunk_index'  => $chunk_index,
            'total_chunks' => $total_chunks,
        ] );
    }

    /**
     * FIX #4 (Middel): sanitize_key() now used for upload_id in tmp_dir and dest_path.
     * FIX #6 (Middel): ZipArchive availability is now required, not optional.
     * FIX #7 (Laag):   Absolute file_path removed from success response.
     */
    public function upload_assemble() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }

        $upload_id    = sanitize_text_field( wp_unslash( $_POST['upload_id']    ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $total_chunks = intval( $_POST['total_chunks'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $filename     = sanitize_file_name( wp_unslash( $_POST['filename']      ?? 'upload.zip' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce

        if ( empty( $upload_id ) || $total_chunks < 1 ) {
            wp_send_json_error( [ 'message' => 'Invalid assembly request.' ] );
        }

        if ( ! class_exists( 'ZipArchive' ) ) {
            wp_send_json_error( [ 'message' => 'ZipArchive is not available on this server. Cannot validate the uploaded archive.' ] );
        }

        if ( 'zip' !== strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) ) ) {
            $filename .= '.zip';
        }

        $tmp_dir   = trailingslashit( BKSH_BACKUP_DIR ) . 'tmp-'      . sanitize_key( $upload_id ) . '/';
        $dest_path = trailingslashit( BKSH_BACKUP_DIR ) . 'uploaded-' . sanitize_key( $upload_id ) . '-' . $filename;

        global $wp_filesystem;
        if ( empty( $wp_filesystem ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }

        // Ensure the backup directory exists before validating or writing.
        if ( ! is_dir( BKSH_BACKUP_DIR ) ) {
            wp_mkdir_p( BKSH_BACKUP_DIR );
        }

        if ( ! $this->is_within_backup_dir( dirname( $dest_path ) ) ) {
            wp_send_json_error( [ 'message' => 'Invalid assembly destination.' ] );
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- binary write; WP_Filesystem does not support binary append mode
        $out = fopen( $dest_path, 'wb' );
        if ( ! $out ) {
            wp_send_json_error( [ 'message' => 'Cannot create destination file.' ] );
        }

        for ( $i = 0; $i < $total_chunks; $i++ ) {
            $chunk_path = $tmp_dir . 'chunk-' . $i;
            if ( ! file_exists( $chunk_path ) ) {
                fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                wp_send_json_error( [ 'message' => 'Missing chunk ' . $i . ' during assembly.' ] );
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- binary chunk read from local temp file
            $data = file_get_contents( $chunk_path );
            fwrite( $out, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        }
        fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

        $zip = new ZipArchive();
        if ( $zip->open( $dest_path ) !== true ) {
            wp_delete_file( $dest_path );
            wp_send_json_error( [ 'message' => 'Assembled file is not a valid ZIP archive. Please check your backup file.' ] );
        }

        // Validate BackShift manifest
        $manifest_json = $zip->getFromName( 'manifest.json' );
        $zip->close();

        if ( $manifest_json === false ) {
            wp_delete_file( $dest_path );
            wp_send_json_error( [ 'message' => 'Invalid backup: this ZIP does not contain a BackShift manifest. Only BackShift backup archives can be restored.' ] );
        }

        $manifest = json_decode( $manifest_json, true );
        if ( empty( $manifest['plugin'] ) || $manifest['plugin'] !== 'backshift' ) {
            wp_delete_file( $dest_path );
            wp_send_json_error( [ 'message' => 'Invalid backup: manifest.json is not a BackShift backup signature. Only BackShift backup archives can be restored.' ] );
        }

        if ( empty( $manifest['backup_id'] ) || empty( $manifest['created_at'] ) ) {
            wp_delete_file( $dest_path );
            wp_send_json_error( [ 'message' => 'Invalid backup: manifest.json is incomplete or corrupted.' ] );
        }

        array_map( 'wp_delete_file', glob( $tmp_dir . 'chunk-*' ) ?: [] );
        if ( is_dir( $tmp_dir ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
            global $wp_filesystem;
            if ( $wp_filesystem ) {
                $wp_filesystem->rmdir( $tmp_dir );
            }
        }

        wp_send_json_success( [
            'message'  => 'Upload complete.',
            'filename' => $filename,
            // Stored name only (no server path): needed to find the file on restore.
            'file_path' => basename( $dest_path ),
        ] );
    }

    // -------------------------------------------------------------------------
    // Settings & paths
    // -------------------------------------------------------------------------

    public function save_backup_path() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        $path = rtrim( sanitize_text_field( wp_unslash( $_POST['path'] ?? '' ) ), '/' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        if ( empty( $path ) ) {
            delete_option( 'bksh_local_backup_path' );
            wp_send_json_success( [ 'message' => 'Reset to default.', 'path' => '' ] );
        }

        // Reject paths that fall outside the WordPress uploads directory.
        $upload_base  = realpath( wp_upload_dir()['basedir'] );
        if ( ! is_dir( $path ) ) {
            wp_mkdir_p( $path );
        }
        $real_path = realpath( $path );
        if (
            false === $real_path ||
            false === $upload_base ||
            strpos( trailingslashit( $real_path ), trailingslashit( $upload_base ) ) !== 0
        ) {
            wp_send_json_error( [ 'message' => 'Path must be inside the WordPress uploads directory.' ] );
        }

        global $wp_filesystem;
        if ( empty( $wp_filesystem ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }
        if ( ! $wp_filesystem->is_writable( $real_path ) ) {
            wp_send_json_error( [ 'message' => 'Directory is not writable.' ] );
        }

        // Protect the directory with a .htaccess file using WP_Filesystem.
        BKSH_Core::protect_dir( $real_path );

        update_option( 'bksh_local_backup_path', $real_path );
        wp_send_json_success( [ 'message' => 'Path saved: ' . $real_path, 'path' => $real_path ] );
    }

    public function test_backup_path() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        $path = rtrim( sanitize_text_field( wp_unslash( $_POST['path'] ?? '' ) ), '/' ) ?: rtrim( wp_upload_dir()['basedir'] . '/backshift-backups', '/' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        global $wp_filesystem;
        if ( empty( $wp_filesystem ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }
        $ok     = ( is_dir( $path ) && $wp_filesystem->is_writable( $path ) ) || ( ! is_dir( $path ) && $wp_filesystem->is_writable( dirname( $path ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- pre-flight check via WP_Filesystem
        $result = [
            'path'     => $path,
            'exists'   => is_dir( $path ),
            'writable' => $ok,
            'message'  => $ok ? '✓ Path is valid and writable.' : '✗ Path is not writable.',
        ];
        if ( $ok ) {
            wp_send_json_success( $result );
        } else {
            wp_send_json_error( $result );
        }
    }

    public function save_settings() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }

        // JS sends: { group: 'settings_notifications', data: { on_success: '1', email: '...' } }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $group    = sanitize_key( wp_unslash( $_POST['group'] ?? '' ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- verify() handles nonce; wp_unslash applied here; sanitized per-field below
        $raw_data = ( isset( $_POST['data'] ) && is_array( $_POST['data'] ) ) ? wp_unslash( $_POST['data'] ) : [];

        if ( $group === 'settings_notifications' ) {
            $on_success = ! empty( $raw_data['on_success'] );
            $on_failure = ! empty( $raw_data['on_failure'] );

            $clean = [
                'enabled'    => ( $on_success || $on_failure ) ? 1 : 0,
                'on_success' => $on_success ? 1 : 0,
                'on_failure' => $on_failure ? 1 : 0,
                'notify_on'  => ( $on_success && $on_failure ) ? 'both' : ( $on_success ? 'success' : 'failure' ),
                'email'      => sanitize_email( wp_unslash( $raw_data['email'] ?? '' ) ),
                'webhook_url'=> esc_url_raw( wp_unslash( $raw_data['webhook_url'] ?? '' ) ),
            ];

            // Write to both keys: view reads bksh_settings_notifications, mailer reads bksh_notifications
            update_option( 'bksh_settings_notifications', $clean );
            update_option( 'bksh_notifications', $clean );

        } elseif ( $group === 'settings_general' ) {
            $allowed_types = [ 'full', 'db', 'files' ];

            $default_type = sanitize_key( wp_unslash( $raw_data['default_type'] ?? 'full' ) );
            if ( ! in_array( $default_type, $allowed_types, true ) ) { $default_type = 'full'; }

            $clean = [
                'default_type'     => $default_type,
                'filename_prefix'  => sanitize_text_field( wp_unslash( $raw_data['filename_prefix'] ?? 'backshift' ) ),
                'debug_log'        => ! empty( $raw_data['debug_log'] ) ? 1 : 0,
            ];
            update_option( 'bksh_settings_general', $clean );

        } elseif ( $group === 'settings_exclusions' ) {
            $clean = [
                'exclude_paths'  => sanitize_textarea_field( wp_unslash( $raw_data['exclude_paths'] ?? '' ) ),
                'exclude_tables' => sanitize_textarea_field( wp_unslash( $raw_data['exclude_tables'] ?? '' ) ),
            ];
            update_option( 'bksh_settings_exclusions', $clean );
        }

        wp_send_json_success( [ 'message' => 'Settings saved.' ] );
    }

    // -------------------------------------------------------------------------
    // Schedules
    // -------------------------------------------------------------------------

    /**
     * Create a new backup schedule.
     * Called by the "New Schedule" form in admin/views/schedule.php.
     */
    public function save_schedule() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        global $wpdb;

        $allowed_types      = [ 'full', 'db', 'files' ];
        $allowed_freqs      = [ 'hourly', 'daily', 'weekly', 'monthly' ];
        $allowed_storages   = [ 'local' ];

        $name       = sanitize_text_field( wp_unslash( $_POST['name']        ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $type       = sanitize_key( $_POST['type']        ?? 'full' );                   // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $frequency  = sanitize_key( $_POST['frequency']   ?? 'daily' );                  // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $time_of_day= sanitize_text_field( wp_unslash( $_POST['time_of_day'] ?? '02:00' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $storage    = sanitize_key( $_POST['storage']     ?? 'local' );                  // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $retention  = absint( $_POST['retention']         ?? 7 );                        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce

        if ( empty( $name ) ) {
            wp_send_json_error( [ 'message' => 'Schedule name is required.' ] );
        }

        if ( ! in_array( $type,      $allowed_types,    true ) ) { $type      = 'full';  }
        if ( ! in_array( $frequency, $allowed_freqs,    true ) ) { $frequency = 'daily'; }
        if ( ! in_array( $storage,   $allowed_storages, true ) ) { $storage   = 'local'; }

        // Validate HH:MM format
        if ( ! preg_match( '/^\d{2}:\d{2}$/', $time_of_day ) ) {
            $time_of_day = '02:00';
        }

        $retention = max( 1, min( 30, $retention ) );

        $next_run = $this->calculate_next_run( $frequency, $time_of_day );

        $inserted = $wpdb->insert(
            $wpdb->prefix . 'bksh_schedules',
            [
                'name'        => $name,
                'type'        => $type,
                'frequency'   => $frequency,
                'time_of_day' => $time_of_day,
                'storage'     => $storage,
                'retention'   => $retention,
                'active'      => 1,
                'created_at'  => current_time( 'mysql', true ),
                'next_run'    => $next_run,
            ],
            [ '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s' ]
        );

        if ( ! $inserted || $wpdb->last_error ) {
            wp_send_json_error( [ 'message' => 'Could not save schedule: ' . $wpdb->last_error ] );
        }

        // Capture insert_id immediately — a subsequent wpdb->update() call below
        // would overwrite it, causing the success response to return id = 0.
        $new_schedule_id = $wpdb->insert_id;

        // Only fire immediately if next_run is already in the past
        // (e.g. schedule time today has already passed).
        $next_run_ts = strtotime( $next_run );
        if ( $next_run_ts <= current_time( 'timestamp' ) ) {
            $schedule_id = $new_schedule_id;
            $backup_id   = wp_generate_uuid4();
            $wpdb->update(
                $wpdb->prefix . 'bksh_schedules',
                [ 'last_run' => current_time( 'mysql' ), 'next_run' => $this->calculate_next_run( $frequency, $time_of_day, true ) ],
                [ 'id' => $schedule_id ]
            );
            wp_schedule_single_event( time(), 'bksh_scheduled_backup_run', [
                $backup_id, $type, $storage, $name, $schedule_id,
            ] );
        }

        wp_send_json_success( [
            'message' => 'Schedule created.',
            'id'      => $new_schedule_id,
        ] );
    }

    /**
     * Enable or disable a schedule.
     * Called by the toggle switch in the Active Schedules list.
     */
    public function toggle_schedule() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        global $wpdb;

        $id     = absint( $_POST['id']     ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $active = absint( $_POST['active'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce

        if ( ! $id ) {
            wp_send_json_error( [ 'message' => 'Invalid schedule ID.' ] );
        }

        $wpdb->update(
            $wpdb->prefix . 'bksh_schedules',
            [ 'active' => $active ? 1 : 0 ],
            [ 'id'     => $id ],
            [ '%d' ],
            [ '%d' ]
        );

        wp_send_json_success( [ 'message' => 'Schedule ' . ( $active ? 'enabled' : 'disabled' ) . '.' ] );
    }

    /**
     * Delete a schedule row.
     * Called by the delete button in the Active Schedules list.
     */
    public function delete_schedule() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        global $wpdb;

        $id = absint( $_POST['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce

        if ( ! $id ) {
            wp_send_json_error( [ 'message' => 'Invalid schedule ID.' ] );
        }

        $wpdb->delete(
            $wpdb->prefix . 'bksh_schedules',
            [ 'id' => $id ],
            [ '%d' ]
        );

        wp_send_json_success( [ 'message' => 'Schedule deleted.' ] );
    }

    // -------------------------------------------------------------------------
    // Status & logs
    // -------------------------------------------------------------------------

    /**
     * FIX #8 (Laag): Only a safe whitelist of columns is returned, not the full DB row.
     */

    public function get_status() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        global $wpdb;
        $id  = sanitize_text_field( wp_unslash( $_POST['backup_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bksh_backups WHERE backup_id=%s", $id ) );
        if ( ! $row ) {
            wp_send_json_error( [ 'message' => 'Not found.' ] );
        }

        // For running backups: check the live log file to determine if the backup
        // is still actively making progress, and spawn WP-Cron if it appears stalled.
        // This fixes the case where the user navigated away and WP pseudo-cron has
        // not fired yet (e.g. no site visitors since the tab was closed).
        $last_activity = null;
        if ( $row->status === 'running' ) {
            $log_path = trailingslashit( BKSH_BACKUP_DIR . $row->backup_id ) . 'backup.log';
            if ( file_exists( $log_path ) ) {
                $last_activity = filemtime( $log_path );
                $idle_seconds  = time() - $last_activity;

                // If no log activity for more than 60 s, the browser tab was probably
                // closed. Check whether a cron fallback is already scheduled.
                // If not (e.g. db-only backup that never went through backup_chunk),
                // schedule one now and spawn cron immediately.
                if ( $idle_seconds > 60 ) {
                    $has_chunk    = wp_next_scheduled( 'bksh_background_chunk',    [ $row->backup_id ] );
                    $has_finalise = wp_next_scheduled( 'bksh_background_finalise', [ $row->backup_id ] );
                    if ( ! $has_chunk && ! $has_finalise ) {
                        // Determine which phase to rescue based on saved state option.
                        wp_cache_delete( 'bksh_state_' . $row->backup_id, 'options' );
                        $state = get_option( 'bksh_state_' . $row->backup_id );
                        if ( $state && ( $state['phase'] ?? '' ) === 'finalise' ) {
                            wp_schedule_single_event( time(), 'bksh_background_finalise', [ $row->backup_id ] );
                        } else {
                            wp_schedule_single_event( time(), 'bksh_background_chunk', [ $row->backup_id ] );
                        }
                    }
                    spawn_cron();
                }
            } else {
                // Log file gone but status still running — cron may not have started yet.
                // Ensure a background event is scheduled and spawn cron.
                if ( ! wp_next_scheduled( 'bksh_background_chunk', [ $row->backup_id ] ) &&
                     ! wp_next_scheduled( 'bksh_background_finalise', [ $row->backup_id ] ) ) {
                    wp_schedule_single_event( time(), 'bksh_background_chunk', [ $row->backup_id ] );
                }
                spawn_cron();
            }
        }

        wp_send_json_success( [
            'id'            => (int) $row->id,
            'backup_id'     => $row->backup_id,
            'label'         => $row->label,
            'status'        => $row->status,
            'type'          => $row->type,
            'size'          => $row->size,
            'created_at'    => $row->created_at,
            'progress'      => isset( $row->progress ) ? $row->progress : null,
            'last_activity' => $last_activity,
        ] );
    }

    public function get_backup_log() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        $id  = sanitize_text_field( wp_unslash( $_POST['backup_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $log = BKSH_Backup_Engine::get_log_for_backup( $id ) ?? '';
        wp_send_json_success( [ 'log' => $log ] );
    }

    // -------------------------------------------------------------------------
    // Downloads
    // -------------------------------------------------------------------------

    public function download_archive() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        global $wpdb;
        $id  = intval( $_GET['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verify() handles nonce
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bksh_backups WHERE id=%d", $id ) );
        if ( ! $row || ! file_exists( $row->file_path ) ) {
            wp_die( 'Backup file not found.' );
        }

        do_action( 'bksh_backup_downloaded', $row->backup_id, $row->label ?: $row->backup_id );

        $filename = basename( $row->file_path );

        while ( ob_get_level() ) ob_end_clean();

        header( 'Content-Type: application/zip' );
        header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
        header( 'Content-Length: ' . filesize( $row->file_path ) );
        header( 'Cache-Control: no-cache, must-revalidate' );
        header( 'Pragma: no-cache' );
        readfile( $row->file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- direct binary streaming download; WP_Filesystem not suitable for output buffering
        exit;
    }


    /**
     * FIX #2 (Hoog): Token now uses hash_hmac SHA-256 instead of md5.
     */
    public function get_backup_url() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }
        global $wpdb;
        $id  = intval( $_POST['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bksh_backups WHERE id=%d", $id ) );
        if ( ! $row ) {
            wp_send_json_error( [ 'message' => 'Backup not found.' ] );
        }
        // Signed link that expires after 15 minutes, so a leaked URL stops working.
        $expires = time() + 15 * MINUTE_IN_SECONDS;
        $token   = self::sign( 'download|' . $row->backup_id . '|' . $expires );
        $url     = admin_url( 'admin-ajax.php?action=bksh_serve_backup&backup_id=' . rawurlencode( $row->backup_id ) . '&expires=' . $expires . '&token=' . $token );
        wp_send_json_success( [ 'url' => $url, 'expires' => $expires ] );
    }

    /**
     * Token-authenticated file download — no WP login required.
     * FIX #2 (Hoog): Validates token with hash_hmac SHA-256 + hash_equals (timing-safe).
     */
    public function serve_backup() {
        global $wpdb;
        $backup_id = sanitize_text_field( wp_unslash( $_GET['backup_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token-authenticated endpoint, no nonce used
        $token     = sanitize_text_field( wp_unslash( $_GET['token']     ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token-authenticated endpoint, no nonce used
        $expires   = absint( $_GET['expires'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token-authenticated endpoint, no nonce used
        $row       = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bksh_backups WHERE backup_id=%s", $backup_id ) );

        // The link must not be expired, and the signature must match backup + expiry.
        $expected = self::sign( 'download|' . ( $row ? $row->backup_id : 'invalid' ) . '|' . $expires );
        if ( ! $row || $expires < time() || ! hash_equals( $expected, $token ) || ! file_exists( $row->file_path ) ) {
            wp_die( 'Invalid or expired link.', 'Forbidden', [ 'response' => 403 ] );
        }

        while ( ob_get_level() ) ob_end_clean();

        header( 'Content-Type: application/zip' );
        header( 'Content-Disposition: attachment; filename="' . basename( $row->file_path ) . '"' );
        header( 'Content-Length: ' . filesize( $row->file_path ) );
        header( 'Cache-Control: no-cache, must-revalidate' );
        header( 'Pragma: no-cache' );

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- direct binary streaming; WP_Filesystem::get_contents() loads entire file into memory which fails on large backups
        readfile( $row->file_path );
        exit;
    }

    // -------------------------------------------------------------------------
    // Log management
    // -------------------------------------------------------------------------



    /**
     * Clear backup log entries (bksh_backups table).
     *
     * POST params:
     *   scope  string  'failed' | 'all'
     */
    public function clear_backup_log() {
        check_ajax_referer( 'bksh_nonce', 'nonce' ); // nonce verified
        if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( [ 'message' => 'Access denied.' ], 403 ); }

        global $wpdb;
        $scope = sanitize_key( $_POST['scope'] ?? 'failed' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify() handles nonce

        if ( $scope === 'all' ) {
            // Delete physical files first, then the DB rows.
            $rows = $wpdb->get_results( "SELECT file_path FROM {$wpdb->prefix}bksh_backups" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
            foreach ( $rows as $row ) {
                if ( ! empty( $row->file_path ) && file_exists( $row->file_path ) ) {
                    wp_delete_file( $row->file_path );
                }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}bksh_backups" );
            wp_send_json_success( [ 'message' => 'All backup log entries deleted.' ] );
        } else {
            // Only remove failed/cancelled rows — physical files are already gone for these.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $deleted = $wpdb->query(
                "DELETE FROM {$wpdb->prefix}bksh_backups WHERE status IN ('failed','cancelled')"
            );
            wp_send_json_success( [
                'message' => sprintf( '%d failed/cancelled entr%s cleared.',
                    $deleted, $deleted === 1 ? 'y' : 'ies' ),
            ] );
        }
    }

    /**
     * Scan for orphaned UUID folders — folders in BKSH_BACKUP_DIR that have
     * no matching backup_id in the database (or whose only DB record is a
     * placeholder/failed/cancelled entry with no real archive file).
     *
     * Returns: { count, folders[], total_size_bytes }
     */
    public function scan_orphaned_folders() {
        global $wpdb;
        $this->verify();

        $base = trailingslashit( BKSH_BACKUP_DIR );
        if ( ! is_dir( $base ) ) {
            wp_send_json_success( [ 'count' => 0, 'folders' => [], 'total_size_bytes' => 0 ] );
            return;
        }

        // Fetch all known backup_ids from the DB.
        $known_ids = $wpdb->get_col( "SELECT backup_id FROM {$wpdb->prefix}bksh_backups" );
        $known_ids = array_flip( array_map( 'trim', $known_ids ) );

        $uuid_pattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
        $orphans      = [];
        $total_bytes  = 0;

        $entries = @scandir( $base );
        if ( ! $entries ) {
            wp_send_json_success( [ 'count' => 0, 'folders' => [], 'total_size_bytes' => 0 ] );
            return;
        }

        foreach ( $entries as $entry ) {
            if ( $entry === '.' || $entry === '..' ) {
                continue;
            }
            $full = $base . $entry;
            if ( ! is_dir( $full ) ) {
                continue;
            }
            // Only consider UUID-named folders.
            if ( ! preg_match( $uuid_pattern, $entry ) ) {
                continue;
            }
            // If this UUID is not in the DB at all, it is orphaned.
            if ( ! isset( $known_ids[ $entry ] ) ) {
                $size          = $this->dir_size( $full );
                $total_bytes  += $size;
                $orphans[]     = [ 'folder' => $entry, 'size_bytes' => $size ];
            }
        }

        wp_send_json_success( [
            'count'             => count( $orphans ),
            'folders'           => $orphans,
            'total_size_bytes'  => $total_bytes,
        ] );
    }

    /**
     * Recursively calculate directory size in bytes.
     *
     * @param string $dir Absolute path.
     * @return int
     */
    private function dir_size( $dir ) {
        $size    = 0;
        $entries = @scandir( $dir );
        if ( ! $entries ) {
            return $size;
        }
        foreach ( $entries as $entry ) {
            if ( $entry === '.' || $entry === '..' ) {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if ( is_file( $path ) ) {
                $size += (int) @filesize( $path );
            } elseif ( is_dir( $path ) ) {
                $size += $this->dir_size( $path );
            }
        }
        return $size;
    }

    /**
     * Recursively remove a directory and all its contents.
     *
     * @param string $dir Absolute path.
     * @return bool
     */
    private function rmdir_recursive( $dir ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();
        global $wp_filesystem;
        if ( ! $wp_filesystem ) {
            return false;
        }
        $entries = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- scandir failure handled below
        if ( ! $entries ) {
            return false;
        }
        foreach ( $entries as $entry ) {
            if ( $entry === '.' || $entry === '..' ) {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if ( is_dir( $path ) ) {
                $this->rmdir_recursive( $path );
            } else {
                wp_delete_file( $path );
            }
        }
        return $wp_filesystem->rmdir( $dir );
    }
}