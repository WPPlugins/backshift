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

class BKSH_Storage_Local {

    private $settings;

    public function __construct() {
        $this->settings = get_option( 'bksh_storage_local', [] );
    }

    public function upload( $file_path ) {
        // Already local, nothing to do
        return $file_path;
    }

    public function download( $remote_path, $local_dest ) {
        if ( file_exists( $remote_path ) ) {
            copy( $remote_path, $local_dest );
            return $local_dest;
        }
        return new WP_Error( 'file_not_found', 'Local backup file not found.' );
    }

    public function delete( $path ) {
        if ( file_exists( $path ) ) {
            return wp_delete_file( $path );
        }
        return false;
    }

    public function list_files() {
        $files = glob( BKSH_BACKUP_DIR . '*.zip' );
        return $files ?: [];
    }

    public function test_connection() {
        global $wp_filesystem;
        if ( empty( $wp_filesystem ) ) { require_once ABSPATH . 'wp-admin/includes/file.php'; WP_Filesystem(); }
        return $wp_filesystem->is_writable( BKSH_BACKUP_DIR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- pre-flight path check before WP_Filesystem init
    }
}
