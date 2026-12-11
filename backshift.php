<?php
/**
 * Plugin Name:       BackShift — Backup & Migration
 * Plugin URI:        https://wordpress.org/plugins/backshift
 * Description:       Professional WordPress backup, restore and migration. One-click backups, scheduled automation, and easy restore — free forever.
 * Version:           2.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            yahakker
 * Author URI:        https://backshift.ilyasm.dev
 * License:           GPL-2.0+
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       backshift
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'BKSH_VERSION',    '2.1.0' );
define( 'BKSH_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'BKSH_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/* Autoloader */
spl_autoload_register( function( $class ) {
    if ( strpos( $class, 'BKSH_' ) !== 0 ) return;
    $slug = strtolower( str_replace( [ 'BKSH_', '_' ], [ '', '-' ], $class ) );
    $file = BKSH_PLUGIN_DIR . 'includes/class-bksh-' . $slug . '.php';
    if ( file_exists( $file ) ) require_once $file;
} );

require_once BKSH_PLUGIN_DIR . 'includes/class-bksh-core.php';

register_activation_hook( __FILE__,   [ 'BKSH_Core', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'BKSH_Core', 'deactivate' ] );

add_action( 'plugins_loaded', function() {
    // WordPress automatically loads translations from /languages/ folder for WordPress.org plugins
    
    // Define backup dir constant now — WordPress is fully loaded so wp_upload_dir()
    // is safe to call and WP_Filesystem() is no longer needed at this point.
    if ( ! defined( 'BKSH_BACKUP_DIR' ) ) {
        define( 'BKSH_BACKUP_DIR', BKSH_Core::backup_dir() );
    }

    BKSH_Core::get_instance();
    if ( class_exists( 'BKSH_Notifications' ) ) {
        new BKSH_Notifications();
    }
} );