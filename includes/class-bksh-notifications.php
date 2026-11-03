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
/**
 * BKSH_Notifications — sends email alerts on backup completion or failure.
 *
 * Settings stored in wp_options as 'bksh_notifications' (array).
 * Fires on the custom action: do_action( 'bksh_backup_finished', $backup_id, $status, $row )
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class BKSH_Notifications {

    public function __construct() {
        add_action( 'bksh_backup_finished', [ $this, 'maybe_send' ], 10, 3 );

        // Rate Us notice
        add_action( 'admin_notices', [ $this, 'rate_us_notice' ] );
        add_action( 'admin_init',    [ $this, 'rate_us_handle' ] );
    }

    // ── Rate Us Notice ────────────────────────────────────────────────────────

    /**
     * Show a "Rate Us" notice in WP Admin after 14 days.
     * Dismissed permanently via "Never" or snoozed 7 days via "Later".
     */
    public function rate_us_notice() {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $status = get_option( 'bksh_rate_us_status', '' );

        if ( $status === 'never' ) return;

        if ( is_array( $status ) && isset( $status['snoozed_until'] ) ) {
            if ( time() < (int) $status['snoozed_until'] ) return;
        }

        $activated = (int) get_option( 'bksh_activated_time', 0 );
        if ( ! $activated ) {
            update_option( 'bksh_activated_time', time() );
            return;
        }
        if ( time() < $activated + ( 14 * DAY_IN_SECONDS ) ) return;

        $base      = admin_url( 'admin.php?page=backshift' );
        $url_rate  = 'https://wordpress.org/support/plugin/backshift/reviews/#new-post';
        $url_later = wp_nonce_url( add_query_arg( 'bksh_rate', 'later', $base ), 'bksh_rate' );
        $url_never = wp_nonce_url( add_query_arg( 'bksh_rate', 'never', $base ), 'bksh_rate' );
        ?>
        <div class="notice notice-info" style="border-left-color:#638CFF;padding:14px 16px;display:flex;align-items:center;gap:20px;flex-wrap:wrap;">
            <img src="<?php echo esc_url( plugins_url( 'admin/images/backshift-logo-light.png', dirname( __FILE__ ) ) ); ?>"
                 alt="BackShift" style="width:36px;height:36px;border-radius:8px;flex-shrink:0;">
            <div style="flex:1;min-width:200px;">
                <strong>Enjoying BackShift?</strong>
                If BackShift is helping your site, please consider leaving a quick review on WordPress.org.
                Your feedback helps improve the plugin and helps others discover it.
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                <a href="<?php echo esc_url( $url_rate ); ?>"
                   target="_blank" rel="noopener noreferrer"
                   class="button button-primary"
                   style="background:#638CFF;border-color:#4B70F0;text-decoration:none;">
                    ⭐ Rate BackShift
                </a>
                <a href="<?php echo esc_url( $url_later ); ?>" class="button" style="text-decoration:none;">
                    Later
                </a>
                <a href="<?php echo esc_url( $url_never ); ?>"
                   style="color:#999;font-size:12px;text-decoration:none;margin-left:4px;">
                    Never
                </a>
            </div>
        </div>
        <?php
    }

    /**
     * Handle "Later" and "Never" button clicks.
     */
    public function rate_us_handle() {
        if ( empty( $_GET['bksh_rate'] ) ) return;
        if ( ! check_admin_referer( 'bksh_rate' ) ) return;
        if ( ! current_user_can( 'manage_options' ) ) return;

        $action = sanitize_text_field( wp_unslash( $_GET['bksh_rate'] ) );

        if ( $action === 'never' ) {
            update_option( 'bksh_rate_us_status', 'never' );
        } elseif ( $action === 'later' ) {
            update_option( 'bksh_rate_us_status', [ 'snoozed_until' => time() + ( 7 * DAY_IN_SECONDS ) ] );
        }

        wp_safe_redirect( admin_url( 'admin.php?page=backshift' ) );
        exit;
    }

    // ── End Rate Us Notice ────────────────────────────────────────────────────

    /** Called by backup engine after each backup completes or fails. */
    public function maybe_send( $backup_id, $status, $row ) {
        $opts = get_option( 'bksh_notifications', [] );

        if ( empty( $opts['enabled'] ) ) return;

        $notify_on = $opts['notify_on'] ?? 'both'; // 'success', 'failure', 'both'
        if ( $notify_on === 'success' && $status !== 'completed' ) return;
        if ( $notify_on === 'failure' && $status !== 'failed'    ) return;

        $to      = sanitize_email( $opts['email'] ?? get_option( 'admin_email' ) );
        $subject = $this->build_subject( $status, $row );
        $body    = $this->build_body( $backup_id, $status, $row, $opts );
        $headers = [ 'Content-Type: text/html; charset=UTF-8' ];

        wp_mail( $to, $subject, $body, $headers );
    }

    private function build_subject( $status, $row ) {
        $site  = get_bloginfo( 'name' );
        $icon  = $status === 'completed' ? '✅' : '❌';
        $label = esc_html( $row->label ?? 'Backup' );
        $ts    = $row->completed_at ? gmdate( 'd M Y H:i', strtotime( $row->completed_at ) ) : gmdate( 'd M Y H:i' );
        return "{$icon} BackShift — {$label} {$status} on {$site} ({$ts})";
    }

    private function build_body( $backup_id, $status, $row, $opts ) {
        $site_name = get_bloginfo( 'name' );
        $site_url  = get_site_url();
        $admin_url = admin_url( 'admin.php?page=bksh-log' );

        $status_color = $status === 'completed' ? '#34d399' : '#f87171';
        $status_label = strtoupper( $status );
        $label        = esc_html( $row->label ?? 'Unnamed' );
        $type         = strtoupper( $row->type    ?? '—' );
        $storage      = strtoupper( $row->storage ?? '—' );
        $size         = $row->size ? size_format( (int) $row->size ) : '—';
        $started      = $row->started_at  ? gmdate( 'd M Y H:i:s', strtotime( $row->started_at ) )
                      : ( $row->created_at ? gmdate( 'd M Y H:i:s', strtotime( $row->created_at ) ) : '—' );
        $finished     = $row->completed_at ? gmdate( 'd M Y H:i:s', strtotime( $row->completed_at ) ) : '—';

        // Human-readable duration — use duration_secs (pure integer, no timezone issues)
        $duration = '—';
        $secs     = null;
        if ( isset( $row->duration_secs ) && $row->duration_secs !== null ) {
            $secs = (int) $row->duration_secs;
        }
        if ( $secs !== null ) {
            if ( $secs < 60 ) {
                $duration = $secs . 's';
            } elseif ( $secs < 3600 ) {
                $duration = floor( $secs / 60 ) . 'm ' . ( $secs % 60 ) . 's';
            } else {
                $duration = floor( $secs / 3600 ) . 'h ' . floor( ( $secs % 3600 ) / 60 ) . 'm';
            }
        }

        // Include last 20 log lines if available (fall back to DB log column)
        $log_excerpt = '';
        $log_file    = trailingslashit( BKSH_BACKUP_DIR ) . $backup_id . '/backup.log';
        $log_lines   = [];
        if ( file_exists( $log_file ) ) {
            $log_lines = array_filter( explode( "\n", file_get_contents( $log_file ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading local log file
        } elseif ( ! empty( $row->log ) ) {
            $log_lines = array_filter( explode( "\n", $row->log ) );
        }
        if ( $log_lines ) {
            $last        = array_slice( array_values( $log_lines ), -20 );
            $log_excerpt = '<div style="padding:0 28px 20px">'
                . '<pre style="background:#0d1017;color:#8b97b5;padding:14px 16px;border-radius:10px;font-size:11.5px;line-height:1.75;overflow:auto;margin:0;white-space:pre-wrap;word-break:break-word">'
                . esc_html( implode( "\n", $last ) )
                . '</pre></div>';
        }

        $logo_url = BKSH_PLUGIN_URL . 'admin/images/backshift-logo-dark.png';
        $tpl = file_get_contents( BKSH_PLUGIN_DIR . 'includes/templates/email.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading local plugin template
        return str_replace(
            [ '{{SITE_NAME}}', '{{SITE_URL}}', '{{STATUS_COLOR}}', '{{STATUS_LABEL}}', '{{LABEL}}', '{{TYPE}}', '{{STARTED}}', '{{FINISHED}}', '{{DURATION}}', '{{SIZE}}', '{{STORAGE}}', '{{BACKUP_ID}}', '{{LOG_EXCERPT}}', '{{ADMIN_URL}}', '{{LOGO_URL}}' ],
            [ $site_name, $site_url, $status_color, $status_label, $label, $type, $started, $finished, $duration, $size, $storage, $backup_id, $log_excerpt, $admin_url, esc_url( $logo_url ) ],
            $tpl
        );
    }
}
