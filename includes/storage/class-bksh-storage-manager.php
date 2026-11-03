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

class BKSH_Storage_Manager {

    private $providers = [];

    public function __construct() {
        $this->providers = [
            'local' => 'BKSH_Storage_Local',
        ];
    }

    public function get_provider( $name ) {
        if ( isset( $this->providers[ $name ] ) && class_exists( $this->providers[ $name ] ) ) {
            return new $this->providers[ $name ]();
        }
        return null;
    }

    public function get_all() {
        return array_keys( $this->providers );
    }
}
