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
if ( ! defined( 'ABSPATH' ) ) exit;

class BKSH_Scheduler {

    public function __construct() {
        add_action( 'bksh_run_scheduled_backup',  [ $this, 'run_scheduled' ] );
        add_action( 'bksh_scheduled_backup_run',  [ $this, 'run_scheduled_backup' ], 10, 5 );
        add_action( 'init', [ $this, 'maybe_register_cron' ] );

        // Background backup continuation — fires when the browser leaves mid-backup.
        add_action( 'bksh_background_chunk',    [ $this, 'background_chunk' ] );
        add_action( 'bksh_background_finalise', [ $this, 'background_finalise' ] );
    }

    public function maybe_register_cron() {
        if ( ! wp_next_scheduled( 'bksh_run_scheduled_backup' ) ) {
            wp_schedule_event( time(), 'hourly', 'bksh_run_scheduled_backup' );
        }
    }

    public function run_scheduled() {
        global $wpdb;
        $now       = current_time( 'mysql' ); // WP local time — matches next_run column
        $schedules = $wpdb->get_results(
            $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bksh_schedules WHERE active=1 AND (next_run IS NULL OR next_run <= %s)", $now ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        );

        foreach ( $schedules as $schedule ) {
            // Always update next_run first so a fatal during the backup
            // doesn't cause the schedule to re-fire on the next cron tick.
            $next = $this->calculate_next_run( $schedule );
            $wpdb->update(
                $wpdb->prefix . 'bksh_schedules',
                [ 'last_run' => $now, 'next_run' => $next ],
                [ 'id' => $schedule->id ]
            );

            // Fire the backup as a background job so cron doesn't time out.
            $backup_id = wp_generate_uuid4();
            wp_schedule_single_event( time(), 'bksh_scheduled_backup_run', [
                $backup_id,
                $schedule->type,
                $schedule->storage,
                $schedule->name,
                (int) $schedule->id,
            ] );

            // Enforce retention
            $this->enforce_retention( $schedule );
        }
    }

    /**
     * Run a single scheduled backup — called as a background WP-Cron job.
     */
    public function run_scheduled_backup( $backup_id, $type, $storage, $name, $schedule_id ) {
        global $wpdb;

        $engine = new BKSH_Backup_Engine( $backup_id );
        $result = $engine->init([
            'type'    => $type,
            'storage' => $storage,
            'label'   => 'Scheduled: ' . $name,
        ]);

        if ( is_wp_error( $result ) ) {
            return;
        }

        // Run all chunks directly in this cron job — no waiting for page requests.
        $max_iterations = 2000; // safety limit
        $i = 0;
        while ( $i++ < $max_iterations ) {
            $chunk_result = $engine->process_chunk();
            if ( is_wp_error( $chunk_result ) ) {
                return; // failed or cancelled
            }
            if ( isset( $chunk_result['phase'] ) && $chunk_result['phase'] === 'finalise' ) {
                $engine->finalise();
                return;
            }
        }
    }

    private function calculate_next_run( $schedule ) {
        // Use WP local time — must match current_time('mysql') used in the WHERE clause.
        $now   = current_time( 'timestamp' ); // WP local timestamp
        $parts = explode( ':', $schedule->time_of_day ?? '02:00' );
        $hour  = isset( $parts[0] ) ? intval( $parts[0] ) : 2;
        $min   = isset( $parts[1] ) ? intval( $parts[1] ) : 0;

        // Today's scheduled moment in WP local time
        $today_run = mktime( $hour, $min, 0, (int) date( 'n', $now ), (int) date( 'j', $now ), (int) date( 'Y', $now ) ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date

        switch ( $schedule->frequency ) {
            case 'hourly':
                return date( 'Y-m-d H:i:s', $now + 3600 ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date

            case 'weekly':
                $next = ( $today_run > $now ) ? $today_run : $today_run + WEEK_IN_SECONDS;
                return date( 'Y-m-d H:i:s', $next ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date

            case 'monthly':
                if ( $today_run > $now ) {
                    $next = $today_run;
                } else {
                    $m = (int) date( 'n', $now ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
                    $y = (int) date( 'Y', $now ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
                    if ( ++$m > 12 ) { $m = 1; $y++; }
                    $next = mktime( $hour, $min, 0, $m, 1, $y );
                }
                return date( 'Y-m-d H:i:s', $next ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date

            case 'daily':
            default:
                $next = ( $today_run > $now ) ? $today_run : $today_run + DAY_IN_SECONDS;
                return date( 'Y-m-d H:i:s', $next ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
        }
    }

    private function enforce_retention( $schedule ) {
        global $wpdb;
        $retention = (int) $schedule->retention;
        if ( $retention <= 0 ) return;

        $old_backups = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}bksh_backups WHERE status='completed' ORDER BY created_at DESC LIMIT 999 OFFSET %d",
            $retention
        ));

        foreach ( $old_backups as $backup ) {
            if ( $backup->file_path && file_exists( $backup->file_path ) ) {
                wp_delete_file( $backup->file_path );
            }
            $wpdb->delete( $wpdb->prefix . 'bksh_backups', [ 'id' => $backup->id ] );
        }
    }

    /**
     * Background chunk continuation — runs via WP-Cron when the browser leaves
     * mid-backup (tab closed, navigated away, network drop).
     *
     * Processes chunks one at a time, re-scheduling itself after each one until
     * the backup reaches the finalise phase or is cancelled.
     *
     * @param string $backup_id UUID of the backup to continue.
     */
    public function background_chunk( string $backup_id ): void {
        if ( ! $backup_id ) return;

        $engine = new BKSH_Backup_Engine( $backup_id );
        $result = $engine->process_chunk();

        if ( is_wp_error( $result ) ) {
            // Chunk failed or was cancelled — nothing more to do.
            return;
        }

        if ( $result['phase'] === 'finalise' ) {
            // Move straight to finalise — no delay needed in cron context.
            $this->background_finalise( $backup_id );
        } else {
            // Schedule the next chunk immediately (0-second delay triggers on the
            // next WP-Cron run, which WordPress fires within ~1 minute on most hosts).
            wp_schedule_single_event( time(), 'bksh_background_chunk', [ $backup_id ] );
        }
    }

    /**
     * Background finalise — runs via WP-Cron when the browser leaves after all
     * chunks are done but before the archive was assembled.
     *
     * @param string $backup_id UUID of the backup to finalise.
     */
    public function background_finalise( string $backup_id ): void {
        if ( ! $backup_id ) return;

        $engine = new BKSH_Backup_Engine( $backup_id );
        $engine->finalise();
        // No further scheduling needed — backup is complete (or failed).
    }
}
