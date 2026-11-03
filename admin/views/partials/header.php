<?php
/**
 * BackShift — Backup & Migration
 *
 * @package     BackShift
 * @author      yahakker
 * @license     GPL-2.0+
 * @link        https://wordpress.org/plugins/backshift
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 */
if ( ! defined( 'ABSPATH' ) ) exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- view/template partial, variables are local scope not global
?>
<div class="bksh-header">
  <div class="bksh-logo">
    <img src="<?php echo esc_url( BKSH_PLUGIN_URL . 'admin/images/backshift-logo-dark.png' ); ?>" alt="BackShift" class="bksh-logo-img bksh-logo-img--dark" height="28">
    <img src="<?php echo esc_url( BKSH_PLUGIN_URL . 'admin/images/backshift-logo-light.png' ); ?>" alt="BackShift" class="bksh-logo-img bksh-logo-img--light" height="28">
  </div>

  <div class="bksh-header-right">
    <div class="bksh-header-meta" style="gap:8px">
      <strong><?php echo esc_html( get_bloginfo('name') ) ?></strong>
      <span>v<?php echo esc_html(BKSH_VERSION) ?></span>
      <span class="bksh-badge bksh-badge--free">Free</span>
    </div>
    <button class="bksh-nav-hamburger" id="bksh-hamburger" type="button" title="Menu" style="display:none">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
    </button>
    <button class="bksh-theme-toggle" id="bksh-theme-btn" type="button" title="Toggle theme">
      <span class="bksh-theme-toggle-icon" id="bksh-theme-icon">
        <svg id="bksh-icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
          <circle cx="12" cy="12" r="4"/>
          <line x1="12" y1="2"  x2="12" y2="5"/><line x1="12" y1="19" x2="12" y2="22"/>
          <line x1="4.22" y1="4.22" x2="6.34" y2="6.34"/><line x1="17.66" y1="17.66" x2="19.78" y2="19.78"/>
          <line x1="2" y1="12" x2="5" y2="12"/><line x1="19" y1="12" x2="22" y2="12"/>
          <line x1="4.22" y1="19.78" x2="6.34" y2="17.66"/><line x1="17.66" y1="6.34" x2="19.78" y2="4.22"/>
        </svg>
        <svg id="bksh-icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none">
          <path d="M21 12.79A9 9 0 1 1 11.21 3a7 7 0 0 0 9.79 9.79z"/>
        </svg>
      </span>
      <span id="bksh-theme-label">Light</span>
    </button>
  </div>
</div>

<nav class="bksh-nav" id="bksh-nav">
  <?php
  $nav_items = [
    'backshift'      => [ 'label' => 'Dashboard',  'icon' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/>' ],
    'bksh-backups'   => [ 'label' => 'Backups',    'icon' => '<polyline points="21 15 21 21 15 21"/><polyline points="3 9 3 3 9 3"/><path d="M21 3l-7 7M3 21l7-7"/>' ],
    'bksh-restore'   => [ 'label' => 'Restore',    'icon' => '<polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 .49-4.72"/>' ],
    'bksh-schedule'  => [ 'label' => 'Schedule',   'icon' => '<rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>' ],
    'bksh-log'       => [ 'label' => 'Backup Log', 'icon' => '<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/>' ],
    'bksh-settings'  => [ 'label' => 'Settings',   'icon' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>' ],
  ];

  $current_page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page routing param
  $svg_attrs    = 'viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:15px;height:15px;flex-shrink:0;" aria-hidden="true"';

  foreach ( $nav_items as $slug => $item ) :
    $active  = ( $current_page === $slug || ( $slug === 'backshift' && empty($current_page) ) ) ? 'active' : '';
    $url     = admin_url( 'admin.php?page=' . $slug );
  ?>
    <a href="<?php echo esc_url($url) ?>" class="<?php echo esc_attr($active) ?>">
      <svg <?php echo $svg_attrs // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- hardcoded SVG attribute string ?>><?php echo $item['icon'] // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- hardcoded SVG ?></svg>
      <?php echo esc_html( $item['label'] ) ?>
    </a>
  <?php endforeach; ?>
</nav>
