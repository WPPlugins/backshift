<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class BKSH_Admin {

    public function __construct() {
        add_action( 'admin_menu', [ $this, 'register_menus' ], 10 );
        add_action( 'admin_menu', [ $this, 'register_settings_menu' ], 999 );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
    }

    // All BackShift free pages — so CSS/JS loads everywhere
    private function all_pages(): array {
        return [
            'backshift', 'bksh-backups', 'bksh-restore', 'bksh-schedule',
            'bksh-log', 'bksh-settings',
        ];
    }


    /**
     * Get the current theme from cookie, defaulting to dark.
     */
    public static function get_theme() {
        $allowed = [ 'dark', 'light' ];
        $theme   = isset( $_COOKIE['bksh_theme'] ) ? sanitize_key( $_COOKIE['bksh_theme'] ) : 'dark';
        return in_array( $theme, $allowed, true ) ? $theme : 'dark';
    }

    public function register_menus() {

        add_menu_page(
            __( 'BackShift', 'backshift' ),
            __( 'BackShift', 'backshift' ),
            'manage_options',
            'backshift',
            [ $this, 'render_dashboard' ],
            'dashicons-shield',
            65
        );

        $free_pages = [
            'backshift'     => __( 'Dashboard',  'backshift' ),
            'bksh-backups'  => __( 'Backups',    'backshift' ),
            'bksh-restore'  => __( 'Restore',    'backshift' ),
            'bksh-schedule' => __( 'Schedule',   'backshift' ),
            'bksh-log'      => __( 'Backup Log', 'backshift' ),
        ];

        foreach ( $free_pages as $slug => $title ) {
            if ( $slug === 'backshift' ) {
                add_submenu_page( 'backshift', $title, $title, 'manage_options', 'backshift', [ $this, 'render_dashboard' ] );
                continue;
            }
            $method = 'render_' . str_replace( 'bksh-', '', $slug );
            add_submenu_page( 'backshift', $title, $title, 'manage_options', $slug, [ $this, $method ] );
          }
        }
    public function register_settings_menu() {
        add_submenu_page( 'backshift', __( 'Settings', 'backshift' ), __( 'Settings', 'backshift' ), 'manage_options', 'bksh-settings', [ $this, 'render_settings' ] 
        );
        }
    
    public function enqueue_assets( $hook ) {
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( ! in_array( $page, $this->all_pages(), true ) ) return;

        // ── Global styles & scripts (all BackShift pages incl. pro) ──────────
        wp_enqueue_style( 'dashicons' );
        wp_enqueue_style( 'bksh-admin', BKSH_PLUGIN_URL . 'admin/css/admin.css', [ 'dashicons' ], BKSH_VERSION );

        // Inline script in <head> — set theme immediately to prevent flash of unstyled content
        wp_register_script( 'bksh-theme-init', '', [], BKSH_VERSION, false );
        wp_enqueue_script( 'bksh-theme-init' );
        wp_add_inline_script( 'bksh-theme-init', '(function(){try{var t=localStorage.getItem("bksh_theme")||"dark";var exp=new Date();exp.setFullYear(exp.getFullYear()+1);document.cookie="bksh_theme="+t+"; path=/; expires="+exp.toUTCString()+"; SameSite=Lax";document.documentElement.setAttribute("data-bktheme",t);}catch(e){}})();' );

        // Inline theme CSS registered against the admin stylesheet so it loads in <head>
        wp_add_inline_style( 'bksh-admin', 'html[data-bktheme="dark"] .bksh-wrap{background:#080D18!important}html[data-bktheme="light"] .bksh-wrap{background:#F2F1EE!important}html[data-bktheme="dark"] #wpcontent,html[data-bktheme="dark"] #wpwrap{background:#080D18!important}html[data-bktheme="light"] #wpcontent,html[data-bktheme="light"] #wpwrap{background:#F2F1EE!important}' );

        wp_register_script( 'bksh-header', BKSH_PLUGIN_URL . 'admin/js/views/header.js', [ 'jquery' ], BKSH_VERSION, true );
        wp_enqueue_script(  'bksh-admin',  BKSH_PLUGIN_URL . 'admin/js/admin.js', [ 'jquery', 'bksh-header' ], BKSH_VERSION, true );

        global $wpdb;
        $running_id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT backup_id FROM {$wpdb->prefix}bksh_backups WHERE status IN ('running','finalising') ORDER BY created_at DESC LIMIT 1"
        );

        wp_localize_script( 'bksh-admin', 'bksh', [
            'ajax_url'          => admin_url( 'admin-ajax.php' ),
            'nonce'             => wp_create_nonce( 'bksh_nonce' ),
            'running_backup_id' => $running_id ?: null,
            'strings'           => [
                'confirm_delete'  => __( 'Delete this backup permanently?', 'backshift' ),
                'confirm_restore' => __( 'Restore this backup? Your site will be overwritten!', 'backshift' ),
                'backup_running'  => __( 'Backup in progress…', 'backshift' ),
            ],
        ] );

        // ── Per-page scripts & styles ─────────────────────────────────────────
        if ( 'backshift' === $page ) {
            wp_enqueue_style(  'bksh-dashboard', BKSH_PLUGIN_URL . 'admin/css/views/dashboard-extra.css', [], BKSH_VERSION );
            wp_enqueue_script( 'bksh-dashboard',  BKSH_PLUGIN_URL . 'admin/js/views/dashboard.js', [ 'bksh-admin' ], BKSH_VERSION, true );
        }

        if ( 'bksh-backups' === $page ) {
            wp_enqueue_script( 'bksh-backups', BKSH_PLUGIN_URL . 'admin/js/views/backups.js', [ 'bksh-admin' ], BKSH_VERSION, true );
        }

        if ( 'bksh-schedule' === $page ) {
            wp_enqueue_script( 'bksh-schedule', BKSH_PLUGIN_URL . 'admin/js/views/schedule.js', [ 'bksh-admin' ], BKSH_VERSION, true );
        }

        if ( 'bksh-log' === $page ) {
            wp_enqueue_script( 'bksh-log', BKSH_PLUGIN_URL . 'admin/js/views/log.js', [ 'bksh-admin' ], BKSH_VERSION, true );
        }


    }

    /* ── Renderers ── */
    public function render_dashboard() { include BKSH_PLUGIN_DIR . 'admin/views/dashboard.php'; }
    public function render_backups()   { include BKSH_PLUGIN_DIR . 'admin/views/backups.php'; }
    public function render_restore()   { include BKSH_PLUGIN_DIR . 'admin/views/restore.php'; }
    public function render_schedule()  { include BKSH_PLUGIN_DIR . 'admin/views/schedule.php'; }
    public function render_log()       { include BKSH_PLUGIN_DIR . 'admin/views/log.php'; }
    public function render_settings()  { include BKSH_PLUGIN_DIR . 'admin/views/settings.php'; }
}
