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
 * BKSH_Templates — pre-configured backup profiles
 *
 * Each template defines backup options that get pre-filled
 * on the dashboard quick-start form.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class BKSH_Templates {

    /**
     * Built-in templates.
     * Keys match the backup engine's $opts array.
     */
    public static function get_builtin(): array {
        return [
            'full' => [
                'id'          => 'full',
                'name'        => 'Full Backup',
                'description' => 'Database + all files. Safest option.',
                'icon'        => '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>',
                'color'       => 'var(--shift-accent)',
                'opts'        => [ 'type' => 'full', 'exclude_uploads' => false, 'label' => '' ],
            ],
            'db_only' => [
                'id'          => 'db_only',
                'name'        => 'Database Only',
                'description' => 'Just the database — fastest. Good before updates or config changes.',
                'icon'        => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/>',
                'color'       => '#6366f1',
                'opts'        => [ 'type' => 'db', 'exclude_uploads' => false, 'label' => 'DB only' ],
            ],
            'no_media' => [
                'id'          => 'no_media',
                'name'        => 'No Media',
                'description' => 'Database + all files except /uploads. Much smaller archive — use when media rarely changes.',
                'icon'        => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><line x1="21" y1="3" x2="3" y2="21"/>',
                'color'       => '#f59e0b',
                'opts'        => [ 'type' => 'full', 'exclude_uploads' => true, 'label' => 'No media' ],
            ],
            'files_only' => [
                'id'          => 'files_only',
                'name'        => 'Files Only',
                'description' => 'All files, no database. Useful after theme/plugin file edits.',
                'icon'        => '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>',
                'color'       => '#0f766e',
                'opts'        => [ 'type' => 'files', 'exclude_uploads' => false, 'label' => 'Files only' ],
            ],
        ];
    }

        /** Get saved custom templates from wp_options */
    public static function get_custom(): array {
        return (array) get_option( 'bksh_custom_templates', [] );
    }

    /** All templates (builtin + custom) */
    public static function get_all(): array {
        return array_merge( self::get_builtin(), self::get_custom() );
    }

    /** Save a custom template */
    public static function save_custom( string $id, array $tpl ): void {
        $existing = self::get_custom();
        $existing[ $id ] = $tpl;
        update_option( 'bksh_custom_templates', $existing );
    }

    /** Delete a custom template */
    public static function delete_custom( string $id ): void {
        $existing = self::get_custom();
        unset( $existing[ $id ] );
        update_option( 'bksh_custom_templates', $existing );
    }
}
