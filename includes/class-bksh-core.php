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

class BKSH_Core {

    private static $instance = null;

    /**
     * Returns the backup directory path, resolved at call-time so WP_Filesystem
     * is only initialised when a backup operation actually needs it.
     *
     * Custom paths are restricted to subdirectories of the WordPress uploads
     * directory so that backups are never stored outside an approved location.
     */
    public static function backup_dir(): string {
        $upload_base = wp_upload_dir()['basedir'];
        $default     = trailingslashit( $upload_base . '/backshift-backups' );

        $custom = get_option( 'bksh_local_backup_path', '' );
        if ( $custom ) {
            // Resolve the real path; reject anything that escapes the uploads dir.
            $real_custom  = realpath( $custom );
            $real_uploads = realpath( $upload_base );

            if (
                false !== $real_custom &&
                false !== $real_uploads &&
                strpos( trailingslashit( $real_custom ), trailingslashit( $real_uploads ) ) === 0
            ) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
                WP_Filesystem();
                global $wp_filesystem;
                if ( ! empty( $wp_filesystem ) && $wp_filesystem->is_writable( $real_custom ) ) {
                    return trailingslashit( $real_custom );
                }
            }
        }

        return $default;
    }

    public static function get_instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->load_dependencies();
        $this->init_hooks();
    }

    private function load_dependencies() {
        require_once BKSH_PLUGIN_DIR . 'includes/backup/class-bksh-backup-engine.php';
        require_once BKSH_PLUGIN_DIR . 'includes/backup/class-bksh-zip-writer.php';
        require_once BKSH_PLUGIN_DIR . 'includes/restore/class-bksh-restore-engine.php';
        require_once BKSH_PLUGIN_DIR . 'includes/schedule/class-bksh-scheduler.php';
        require_once BKSH_PLUGIN_DIR . 'includes/class-bksh-notifications.php';
        require_once BKSH_PLUGIN_DIR . 'includes/class-bksh-templates.php';
        require_once BKSH_PLUGIN_DIR . 'includes/class-bksh-ajax.php';
        require_once BKSH_PLUGIN_DIR . 'includes/class-bksh-admin.php';
    }

    private function init_hooks() {
        add_action( 'plugins_loaded', [ __CLASS__, 'maybe_upgrade' ] );
        add_action( 'init', [ __CLASS__, 'cleanup_stuck_backups' ], 5 );

        new BKSH_Admin();
        new BKSH_Ajax();
        new BKSH_Scheduler();
    }

    /**
     * Mark backups stuck in 'running' as 'failed'.
     *
     * Two cases are handled:
     *  - Old stuck backups: running for more than 2 hours (original behaviour).
     *  - Post-restore orphans: any 'running' backup whose wp_options state key no
     *    longer exists.  This catches rows that were left over by a DB restore and
     *    were not yet 2 hours old, so the time-based rule would have missed them.
     *
     * Runs on every init — uses a transient to avoid a DB query on every request.
     */
    public static function cleanup_stuck_backups(): void {
        if ( get_transient( 'bksh_stuck_backup_check' ) ) return;
        set_transient( 'bksh_stuck_backup_check', 1, 10 * MINUTE_IN_SECONDS );
        global $wpdb;

        // 1. Classic rule: running for more than 2 hours, or stuck in 'finalising'
        //    for more than 30 minutes (pack_archive should never take that long).
        $wpdb->query( "UPDATE `{$wpdb->prefix}bksh_backups` SET `status` = 'failed' WHERE `status` = 'running' AND `created_at` < DATE_SUB(NOW(), INTERVAL 2 HOUR)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- no user input, table name via $wpdb->prefix
        $wpdb->query( "UPDATE `{$wpdb->prefix}bksh_backups` SET `status` = 'failed' WHERE `status` = 'finalising' AND `created_at` < DATE_SUB(NOW(), INTERVAL 30 MINUTE)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- no user input, table name via $wpdb->prefix

        // 2. Post-restore orphan rule: running/finalising backups whose state option is gone.
        //    When a DB is restored the wp_options rows for those state keys are
        //    wiped out, so there is nothing driving those backups forward.  Waiting
        //    2 hours for rule 1 to kick in produces confusing UI, so we fix them now.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
        $running = $wpdb->get_results( "SELECT `id`, `backup_id` FROM `{$wpdb->prefix}bksh_backups` WHERE `status` IN ('running','finalising')" );
        if ( ! empty( $running ) ) {
            $orphan_ids = [];
            foreach ( $running as $row ) {
                $state_key = 'bksh_state_' . $row->backup_id;
                // get_option returns false when the option does not exist.
                if ( get_option( $state_key ) === false ) {
                    $orphan_ids[] = (int) $row->id;
                }
            }
            if ( ! empty( $orphan_ids ) ) {
                $placeholders = implode( ',', array_fill( 0, count( $orphan_ids ), '%d' ) );
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholder string is built from count(), all values passed via prepare() spread operator; direct query needed for custom table with real-time data
                $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->prefix}bksh_backups` SET `status` = 'failed' WHERE `id` IN ({$placeholders})", ...$orphan_ids ) );
                // phpcs:enable
            }
        }
    }

    /**
     * Keep a directory from being browsed or downloaded directly.
     *
     * Works on Apache 2.4 and 2.2 (.htaccess) and adds an index.php so directory
     * listings stay empty on any server. Nginx ignores .htaccess, so on Nginx the
     * long random file names are the main protection; see the notice in Settings.
     */
    public static function protect_dir( string $dir ): void {
        $dir = trailingslashit( $dir );
        if ( ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
            return;
        }
        $htaccess = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n";
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- small security files written on activation/upgrade
        if ( ! file_exists( $dir . '.htaccess' ) || false === strpos( (string) file_get_contents( $dir . '.htaccess' ), 'mod_authz_core' ) ) {
            file_put_contents( $dir . '.htaccess', $htaccess );
        }
        if ( ! file_exists( $dir . 'index.php' ) ) {
            file_put_contents( $dir . 'index.php', "<?php\n// Silence is golden.\n" );
        }
        // phpcs:enable
    }

    public static function maybe_upgrade() {
        if ( get_option( 'bksh_version' ) !== BKSH_VERSION ) {
            self::activate();
        }
    }

    public static function activate() {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();

        $sql1 = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}bksh_backups (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            backup_id VARCHAR(36) NOT NULL,
            label VARCHAR(255) NOT NULL DEFAULT '',
            type VARCHAR(20) NOT NULL DEFAULT 'full',
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            size BIGINT(20) NOT NULL DEFAULT 0,
            file_path TEXT,
            storage VARCHAR(50) NOT NULL DEFAULT 'local',
            storage_path TEXT,
            includes LONGTEXT,
            site_url VARCHAR(255),
            wp_version VARCHAR(20),
            php_version VARCHAR(20),
            db_version VARCHAR(20),
            notes TEXT,
            log LONGTEXT,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            started_at DATETIME,
            completed_at DATETIME,
            duration_secs INT UNSIGNED,
            PRIMARY KEY (id),
            UNIQUE KEY backup_id (backup_id)
        ) $charset;";

        $sql2 = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}bksh_schedules (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            type VARCHAR(20) NOT NULL DEFAULT 'full',
            frequency VARCHAR(20) NOT NULL DEFAULT 'daily',
            time_of_day TIME NOT NULL DEFAULT '02:00:00',
            day_of_week TINYINT(1),
            day_of_month TINYINT(2),
            storage VARCHAR(50) NOT NULL DEFAULT 'local',
            retention INT(3) NOT NULL DEFAULT 7,
            active TINYINT(1) NOT NULL DEFAULT 1,
            last_run DATETIME,
            next_run DATETIME,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) $charset;";

        // Direct table creation for maximum reliability (avoiding dbDelta issues on some hosts)
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Schema creation in activation hook
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- activation hook table creation
        $wpdb->query( $sql1 );
        $wpdb->query( $sql2 );
        // phpcs:enable

        // Ensure started_at column exists — stamps when backup actually begins executing (not when queued)
        $wpdb->query( "ALTER TABLE {$wpdb->prefix}bksh_backups ADD COLUMN IF NOT EXISTS `started_at` DATETIME NULL AFTER `created_at`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- one-time migration

        // Ensure duration_secs column exists — integer seconds, no timezone math needed
        $wpdb->query( "ALTER TABLE {$wpdb->prefix}bksh_backups ADD COLUMN IF NOT EXISTS `duration_secs` INT UNSIGNED NULL AFTER `started_at`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- one-time migration

        // Ensure log column exists on installs that predate it
        $wpdb->query( "ALTER TABLE {$wpdb->prefix}bksh_backups ADD COLUMN IF NOT EXISTS `log` LONGTEXT AFTER `notes`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- one-time migration

        // Clear any previous DB errors
        delete_option('bksh_log_db_error');

        // Fix stuck 'running' backups — these are leftover from a crashed or interrupted backup.
        // Any backup still marked 'running' at activate time is definitively stuck.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- no user input, table name via $wpdb->prefix
        $wpdb->query( "UPDATE `{$wpdb->prefix}bksh_backups` SET `status` = 'failed' WHERE `status` IN ('running','finalising')" );

        $backup_dir = self::backup_dir();
        if ( ! file_exists( $backup_dir ) ) {
            wp_mkdir_p( $backup_dir );
        }
        // Runs on every activation/upgrade so existing installs get the improved protection too.
        self::protect_dir( $backup_dir );

        update_option( 'bksh_version', BKSH_VERSION );
        update_option( 'bksh_installed_at', current_time( 'mysql' ) );
    }

    public static function deactivate() {
        wp_clear_scheduled_hook( 'bksh_run_scheduled_backup' );
    }
}