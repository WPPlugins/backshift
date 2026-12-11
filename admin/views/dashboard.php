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
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- view/template partial, variables are local scope not global
global $wpdb;
$general      = get_option( 'bksh_settings_general', [] );
$default_type = $general['default_type'] ?? 'full';
$type_labels  = [ 'full' => 'Full Backup', 'db' => 'Database Only', 'files' => 'Files Only' ];
$type_label   = $type_labels[ $default_type ] ?? 'Full Backup';
$totals    = $wpdb->get_row("SELECT COUNT(*) as total, SUM(size) as total_size, MAX(created_at) as last_backup FROM {$wpdb->prefix}bksh_backups WHERE status='completed'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- admin dashboard queries
$recent    = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}bksh_backups ORDER BY created_at DESC LIMIT 5"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- admin dashboard queries
$schedules = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}bksh_schedules WHERE active=1"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- admin dashboard queries
$disk_free  = function_exists( 'disk_free_space' )  ? @disk_free_space( BKSH_BACKUP_DIR )  : false;
// ── Site Health Score ────────────────────────────────────────────────────────
$disk_total = function_exists( 'disk_total_space' ) ? @disk_total_space( BKSH_BACKUP_DIR ) : false;
$disk_pct   = ( $disk_total && $disk_free ) ? round( ( $disk_total - $disk_free ) / $disk_total * 100 ) : 0;

$health_checks = [
  [ 'label' => 'WordPress version',  'status' => version_compare( get_bloginfo('version'), '6.4', '>=' ) ? 'ok' : 'warn', 'text' => get_bloginfo('version') ],
  [ 'label' => 'PHP version',        'status' => version_compare( PHP_VERSION, '8.1', '>=' ) ? 'ok' : ( version_compare( PHP_VERSION, '7.4', '>=' ) ? 'warn' : 'bad' ), 'text' => PHP_VERSION ],
  [ 'label' => 'MySQL version',      'status' => version_compare( $wpdb->db_version(), '8.0', '>=' ) ? 'ok' : 'warn', 'text' => $wpdb->db_version() ],
  [ 'label' => 'SSL / HTTPS',        'status' => is_ssl() ? 'ok' : 'bad',  'text' => is_ssl() ? 'Active' : 'Not active' ],
  [ 'label' => 'Backup directory',   'status' => ( function() {
    global $wp_filesystem;
    if ( empty( $wp_filesystem ) ) { require_once ABSPATH . 'wp-admin/includes/file.php'; WP_Filesystem(); }
    return $wp_filesystem->is_writable( BKSH_BACKUP_DIR ) ? 'ok' : 'bad'; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- pre-flight path check
  })(), 'text' => ( function() {
    global $wp_filesystem;
    if ( empty( $wp_filesystem ) ) { require_once ABSPATH . 'wp-admin/includes/file.php'; WP_Filesystem(); }
    return $wp_filesystem->is_writable( BKSH_BACKUP_DIR ) ? 'Writable' : 'Not writable'; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- pre-flight path check
  })() ],
  [ 'label' => 'ZipArchive',         'status' => class_exists('ZipArchive') ? 'ok' : 'bad', 'text' => class_exists('ZipArchive') ? 'Available' : 'Missing' ],
  [ 'label' => 'Disk usage',         'status' => ( $disk_total === false ) ? 'warn' : ( $disk_pct > 85 ? 'bad' : ( $disk_pct > 70 ? 'warn' : 'ok' ) ), 'text' => ( $disk_total === false ) ? 'Unavailable on this host' : $disk_pct . '% used' ],
  [ 'label' => 'Memory limit',       'status' => ( (int) ini_get('memory_limit') >= 256 ) ? 'ok' : 'warn', 'text' => ini_get('memory_limit') ],
  [ 'label' => 'Active schedules',   'status' => $schedules ? 'ok' : 'warn', 'text' => $schedules ? $schedules . ' active' : 'None set' ],
];

$score_weights  = [ 'ok' => 1, 'warn' => 0.5, 'bad' => 0 ];
$score_raw      = array_sum( array_map( fn($c) => $score_weights[ $c['status'] ], $health_checks ) );
$health_score   = round( $score_raw / count( $health_checks ) * 100 );
$health_grade   = $health_score >= 90 ? 'A' : ( $health_score >= 75 ? 'B' : ( $health_score >= 60 ? 'C' : 'D' ) );
$health_label   = $health_score >= 90 ? 'Excellent' : ( $health_score >= 75 ? 'Good' : ( $health_score >= 60 ? 'Fair' : 'Poor' ) );
$health_issues  = count( array_filter( $health_checks, fn($c) => $c['status'] !== 'ok' ) );
$health_checks_json = wp_json_encode( $health_checks );

$circumference  = 364.4;
$dash_offset    = round( $circumference - ( $circumference * $health_score / 100 ), 2 );
$ring_color     = $health_score >= 75 ? '#1D9E75' : ( $health_score >= 60 ? '#EF9F27' : '#E24B4A' );
$ring_track     = $health_score >= 75 ? '#E1F5EE' : ( $health_score >= 60 ? '#FAEEDA' : '#FCEBEB' );
$grade_bg       = $health_score >= 75 ? '#EAF3DE' : ( $health_score >= 60 ? '#FAEEDA' : '#FCEBEB' );
$grade_fg       = $health_score >= 75 ? '#27500A' : ( $health_score >= 60 ? '#854F0B' : '#A32D2D' );

// Pass PHP-computed values to the dashboard JS file via wp_add_inline_script.
wp_add_inline_script(
    'bksh-dashboard',
    'var bkshDashboard = ' . wp_json_encode( [
        'healthChecks' => $health_checks,
        'circ'         => (float) $circumference,
        'targetOffset' => (float) $dash_offset,
    ] ) . ';',
    'before'
);
?>
<div class="bksh-wrap" data-bktheme="<?php echo esc_attr( Bksh_Admin::get_theme() ); ?>">
  <?php include __DIR__ . '/partials/header.php'; ?>
  <div class="bksh-content">

    <div style="position:fixed;width:400px;height:400px;bottom:-80px;right:-80px;background:#10c080;opacity:.09;border-radius:50%;filter:blur(100px);pointer-events:none;z-index:0" aria-hidden="true"></div>

    <!-- ── 1. Stat Cards ─────────────────────────────────────────────────── -->
    <div class="bksh-stats">
      <div class="bksh-stat-card">
        <div class="bksh-stat-icon"><svg style="display:block;width:18px;height:18px;flex-shrink:0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="21 15 21 21 15 21"/><polyline points="3 9 3 3 9 3"/><path d="M21 3l-7 7M3 21l7-7"/></svg></div>
        <div class="bksh-stat-value"><?php echo (int)($totals->total ?? 0) ?></div>
        <div class="bksh-stat-label">Total Backups</div>
      </div>
      <div class="bksh-stat-card">
        <div class="bksh-stat-icon"><svg style="display:block;width:18px;height:18px;flex-shrink:0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/></svg></div>
        <div class="bksh-stat-value"><?php
          $sv = $totals->total_size ?? 0;
          if ( $sv ) { $p = explode(' ', size_format((int)$sv), 2); echo esc_html($p[0]); if (isset($p[1])) echo '<span class="stat-unit">'.esc_html($p[1]).'</span>'; } else echo '—';
        ?></div>
        <div class="bksh-stat-label">Total Backup Size</div>
      </div>
      <div class="bksh-stat-card">
        <div class="bksh-stat-icon"><svg style="display:block;width:18px;height:18px;flex-shrink:0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg></div>
        <div class="bksh-stat-value"><?php echo ( (int)$schedules ) ? (int)$schedules : '—' ?></div>
        <div class="bksh-stat-label">Active Schedules</div>
      </div>
      <div class="bksh-stat-card">
        <div class="bksh-stat-icon"><svg style="display:block;width:18px;height:18px;flex-shrink:0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></div>
        <div class="bksh-stat-value"><?php
          if ($totals->last_backup ?? null) { $ts = strtotime($totals->last_backup); echo '<span class="stat-date-day">'.esc_html(gmdate('d',$ts)).'</span><span class="stat-date-month">'.esc_html(gmdate('M Y',$ts)).'</span>'; } else echo '—';
        ?></div>
        <div class="bksh-stat-label">Last Backup</div>
      </div>
      <div class="bksh-stat-card">
        <div class="bksh-stat-icon"><svg style="display:block;width:18px;height:18px;flex-shrink:0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg></div>
        <div class="bksh-stat-value"><?php
          if ($disk_free) { $p = explode(' ', size_format($disk_free), 2); echo esc_html($p[0]); if (isset($p[1])) echo '<span class="stat-unit">'.esc_html($p[1]).'</span>'; } else echo '—';
        ?></div>
        <div class="bksh-stat-label">Disk Free</div>
      </div>
    </div>

    <!-- ── 2. Quick Start (full width) ──────────────────────────────────── -->
    <div class="bksh-quick-start" style="margin-top:20px">
      <div class="bksh-quick-title">Welcome to Back<span class="bksh-grad-text">Shift</span></div>
      <p class="bksh-quick-desc">Your complete WordPress backup and restore solution. Configure your backup below.</p>
      <div class="bksh-quick-controls">
        <?php $arrow_svg = '<svg class="bksh-csel__arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>'; ?>
        <div class="bksh-csel bksh-csel--auto" data-bksh-csel-prerender="backup-type">
          <div class="bksh-csel__trigger" tabindex="0" role="combobox" aria-haspopup="listbox" aria-expanded="false">
            <span class="bksh-csel__label"><?php echo esc_html( $type_label ); ?></span>
            <?php echo $arrow_svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- hardcoded SVG ?>
          </div>
        </div>
        <select id="bksh-backup-type" class="bksh-select" style="width:auto">
          <option value="full"  <?php selected( $default_type, 'full' ); ?>>Full Backup</option>
          <option value="db"    <?php selected( $default_type, 'db' ); ?>>Database Only</option>
          <option value="files" <?php selected( $default_type, 'files' ); ?>>Files Only</option>
        </select>
        <div class="bksh-csel bksh-csel--auto" data-bksh-csel-prerender="backup-storage">
          <div class="bksh-csel__trigger" tabindex="0" role="combobox" aria-haspopup="listbox" aria-expanded="false">
            <span class="bksh-csel__label">Local (Server)</span>
            <?php echo $arrow_svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- hardcoded SVG ?>
          </div>
        </div>
        <select id="bksh-backup-storage" class="bksh-select" style="width:auto">
          <option value="local">Local (Server)</option>
        </select>
        <input id="bksh-backup-label" class="bksh-input" style="width:180px" placeholder="Label (optional)">
        <label class="bksh-toggle" title="Exclude uploads folder">
          <input type="checkbox" id="bksh-exclude-uploads">
          <span class="bksh-toggle-slider"></span>
        </label>
        <span style="font-size:12px;color:var(--shift-muted);white-space:nowrap">Skip uploads</span>
        <button id="bksh-start-backup" class="bksh-btn bksh-btn-success">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0" aria-hidden="true"><polyline points="21 15 21 21 15 21"/><polyline points="3 9 3 3 9 3"/><path d="M21 3l-7 7M3 21l7-7"/></svg>
          <span class="bksh-btn-text">Run Backup Now</span>
        </button>
      </div>
      <div id="bksh-progress-wrap" style="display:none;margin-top:20px">
        <div class="bksh-progress-wrap">
          <div class="bksh-progress-label">
            <span id="bksh-progress-msg">Starting…</span>
            <div style="display:flex;align-items:center;gap:10px">
              <span id="bksh-progress-pct">0%</span>
              <button id="bksh-cancel-backup" class="bksh-btn bksh-btn-danger bksh-btn-sm" style="padding:4px 10px;font-size:11px">✕ Cancel</button>
            </div>
          </div>
          <div class="bksh-progress-bar"><div class="bksh-progress-fill" id="bksh-progress-fill" style="width:2%"></div></div>
        </div>
        <div id="bksh-log" class="bksh-log" style="margin-top:12px;max-height:260px;font-size:11px;line-height:1.7"></div>
      </div>
    </div>

    <!-- ── 3. Recent Backups (left) + Health Score (right) ───────────────── -->
    <div class="bksh-grid" style="margin-top:20px">

      <!-- Recent Backups -->
      <div class="bksh-card">
        <div class="bksh-card-header">
          <div class="bksh-card-title">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0" aria-hidden="true"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
            Recent Backups
          </div>
          <a href="?page=bksh-backups" class="bksh-btn bksh-btn-secondary bksh-btn-sm">View All</a>
        </div>
        <div class="bksh-card-body" style="padding:0">
          <?php if ( $recent ) : ?>
          <table class="bksh-table bksh-table-backups bksh-table-dashboard">
            <thead><tr><th>Label</th><th>Type</th><th>Size</th><th>Status</th><th>Date</th></tr></thead>
            <tbody>
            <?php foreach ( $recent as $b ) : ?>
            <tr>
              <td><?php echo esc_html($b->label) ?></td>
              <td><span class="bksh-type type-<?php echo esc_attr($b->type) ?>"><?php echo esc_html(strtoupper($b->type)) ?></span></td>
              <td><?php echo $b->size ? esc_html(size_format($b->size)) : '—' ?></td>
              <td><?php $ds = $b->status === 'finalising' ? 'running' : $b->status; ?><span class="bksh-badge badge-<?php echo esc_attr($ds) ?>"><?php echo esc_html( $b->status === 'finalising' ? 'finalising' : $b->status ) ?></span></td>
              <td><?php echo esc_html(gmdate('d M H:i', strtotime($b->created_at))) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
          <?php else : ?>
          <div class="bksh-empty">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0" aria-hidden="true"><polyline points="21 15 21 21 15 21"/><polyline points="3 9 3 3 9 3"/><path d="M21 3l-7 7M3 21l7-7"/></svg>
            <p>No backups yet.</p>
          </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Site Health & Performance Score -->
      <div class="bksh-card">
        <div class="bksh-card-header">
          <div class="bksh-card-title">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0" aria-hidden="true"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
            Site Health &amp; Performance
          </div>
          <button id="bksh-health-recheck" class="bksh-btn bksh-btn-secondary bksh-btn-sm">↻ Re-check</button>
        </div>
        <div class="bksh-card-body">
          <div class="bksh-health-score-row">
            <div class="bksh-health-ring-wrap">
              <svg viewBox="0 0 140 140" xmlns="http://www.w3.org/2000/svg" width="140" height="140" aria-label="<?php echo esc_attr( "Health score: " . (int)$health_score . " / 100" ) ?>">
                <circle cx="70" cy="70" r="58" fill="none" stroke="<?php echo esc_attr($ring_track) ?>" stroke-width="12"/>
                <circle id="bksh-health-ring" cx="70" cy="70" r="58" fill="none"
                  stroke="<?php echo esc_attr($ring_color) ?>" stroke-width="12" stroke-linecap="round"
                  stroke-dasharray="<?php echo (float)$circumference; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- float ?>"
                  stroke-dashoffset="<?php echo (float)$circumference; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- float ?>"
                  transform="rotate(-90 70 70)"
                  style="transition:stroke-dashoffset 1.1s cubic-bezier(.4,0,.2,1),stroke .4s"/>
              </svg>
              <div class="bksh-health-ring-label">
                <span class="bksh-health-score-num" id="bksh-health-score-num"><?php echo absint( $health_score ) ?></span>
                <span class="bksh-health-score-denom">/ 100</span>
              </div>
            </div>
            <div class="bksh-health-grade-col">
              <div class="bksh-health-grade-pill" id="bksh-health-grade"
                style="background:<?php echo esc_attr($grade_bg) ?>;color:<?php echo esc_attr($grade_fg) ?>">
                <?php echo esc_html($health_grade) ?>
              </div>
              <div class="bksh-health-grade-meta">
                <strong id="bksh-health-label"><?php echo esc_html($health_label) ?></strong>
                <span id="bksh-health-issues"><?php
                  echo $health_issues
                    ? esc_html($health_issues) . ' item' . ($health_issues > 1 ? 's' : '') . ' need attention'
                    : 'Everything looks great';
                ?></span>
              </div>
              <div class="bksh-health-legend">
                <span class="bksh-health-legend-dot" style="background:#1D9E75"></span><span>Good</span>
                <span class="bksh-health-legend-dot" style="background:#EF9F27"></span><span>Warning</span>
                <span class="bksh-health-legend-dot" style="background:#E24B4A"></span><span>Critical</span>
              </div>
            </div>
          </div>
          <div class="bksh-health-checks" id="bksh-health-checks">
            <?php foreach ( $health_checks as $check ) : ?>
            <div class="bksh-health-check-item">
              <div class="bksh-hc-left">
                <span class="bksh-hc-dot bksh-hc-dot-<?php echo esc_attr($check['status']) ?>"></span>
                <span class="bksh-hc-label"><?php echo esc_html($check['label']) ?></span>
              </div>
              <span class="bksh-hc-badge bksh-hc-badge-<?php echo esc_attr($check['status']) ?>"><?php echo esc_html($check['text']) ?></span>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

    </div><!-- /.bksh-grid row 3 -->

  </div><!-- /.bksh-content -->
</div><!-- /.bksh-wrap -->

<!-- ── CSS ───────────────────────────────────────────────────────────────── -->
<!-- ── JAVASCRIPT ─────────────────────────────────────────────────────────── -->