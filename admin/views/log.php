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
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin view, real-time data
global $wpdb;
$table = $wpdb->prefix . 'bksh_backups';

// ── Toolbar actions — only on explicit click ──────────────────────────────
$action = sanitize_key( $_GET['action'] ?? '' );

if ( $action === 'reset_running' && check_admin_referer( 'bksh_reset_running' ) ) {
    $wpdb->query( "UPDATE {$wpdb->prefix}bksh_backups SET status='failed', completed_at=NOW() WHERE status IN ('running','finalising')" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- no variable input, table name via $wpdb->prefix
    $wpdb->query( "DELETE FROM {$wpdb->prefix}options WHERE option_name LIKE 'bksh_state_%' OR option_name LIKE 'bksh_cancel_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- admin-only backup log queries, caching not appropriate for real-time log data
    if ( is_dir( BKSH_BACKUP_DIR ) ) {
        foreach ( glob( trailingslashit( BKSH_BACKUP_DIR ) . '*' ) as $entry ) {
            if ( ! is_dir( $entry ) ) continue;
            foreach ( glob( $entry . '/*' ) ?: [] as $f ) if ( is_file( $f ) ) wp_delete_file( $f );
            if ( is_dir( $entry ) ) { global $wp_filesystem; if ( empty( $wp_filesystem ) ) { require_once ABSPATH . 'wp-admin/includes/file.php'; WP_Filesystem(); } $wp_filesystem->rmdir( $entry ); }
        }
    }
    echo '<div class="bksh-alert bksh-alert-warning" style="margin:12px 16px"><span>⟳</span><span>All running backups reset.</span></div>';

} elseif ( $action === 'clear_cancelled' && check_admin_referer( 'bksh_clear_cancelled' ) ) {
    $wpdb->query( "DELETE FROM {$wpdb->prefix}bksh_backups WHERE status IN ('failed','cancelled')" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- no variable input, table name via $wpdb->prefix
    echo '<div class="bksh-alert bksh-alert-success" style="margin:12px 16px"><span>✓</span><span>Failed and cancelled entries cleared.</span></div>';
}

// ── Pagination ────────────────────────────────────────────────────────────
$per_page     = 20;
$current_page = max( 1, absint( wp_unslash( $_GET['paged'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- absint() sanitizes to safe integer
$offset       = ( $current_page - 1 ) * $per_page;

$total_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bksh_backups" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- no variable input, table via $wpdb->prefix
$backups    = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- admin-only backup log queries, caching not appropriate for real-time log data
    $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}bksh_backups ORDER BY created_at DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name via $wpdb->prefix
        $per_page, $offset
    )
);
$total_pages = max( 1, ceil( $total_rows / $per_page ) );

// ── Stats ─────────────────────────────────────────────────────────────────
// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- no variable input, table via $wpdb->prefix
$stats = $wpdb->get_row(
    "SELECT
        COUNT(*) as total,
        SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) as completed,
        SUM(CASE WHEN status='failed'    THEN 1 ELSE 0 END) as failed,
        SUM(CASE WHEN status='cancelled' THEN 1 ELSE 0 END) as cancelled,
        SUM(CASE WHEN status IN ('running','finalising') THEN 1 ELSE 0 END) as running,
        SUM(CASE WHEN status='completed' THEN size ELSE 0 END) as total_size,
        MAX(CASE WHEN status='completed' THEN created_at END) as last_success
    FROM {$wpdb->prefix}bksh_backups"
);

$type_icons = [
    'full'   => 'Full',
    'db'     => 'DB',
    'files'  => 'Files',
];
$storage_icons = [
    'local'        => '💾 Local',
    'nas'          => '🗄️ NAS',
    'gcs'          => '☁️ Google Drive',
    'google_drive' => '☁️ Google Drive',
    'dropbox'      => '📦 Dropbox',
    'onedrive'     => '🔷 OneDrive',
    'ftp'          => '🔗 FTP',
    's3'           => '🪣 S3',
    'azure'        => '⚡ Azure',
    'pcloud'       => '🌤️ pCloud',
];
?>
<div class="bksh-wrap" data-bktheme="<?php echo esc_attr( Bksh_Admin::get_theme() ); ?>">
  <?php include __DIR__ . '/partials/header.php'; ?>
  <div class="bksh-content">

    <!-- Stats row -->
    <div class="bksh-stats" style="margin-bottom:24px">
      <div class="bksh-stat-card">
        <div class="bksh-stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;flex-shrink:0;" aria-hidden="true"><polyline points="21 15 21 21 15 21"/><polyline points="3 9 3 3 9 3"/><path d="M21 3l-7 7M3 21l7-7"/></svg></div>
        <div class="bksh-stat-value"><?php echo (int)$stats->total ?></div>
        <div class="bksh-stat-label">Total Backups</div>
      </div>
      <div class="bksh-stat-card" style="border-top-color:var(--shift-success)">
        <div class="bksh-stat-icon" style="background:rgba(0,224,150,.1)"><svg viewBox="0 0 24 24" fill="none" stroke="var(--shift-success)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;flex-shrink:0;" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></div>
        <div class="bksh-stat-value" style="color:var(--shift-success)"><?php echo (int)$stats->completed ?></div>
        <div class="bksh-stat-label">Completed</div>
      </div>
      <div class="bksh-stat-card" style="border-top-color:var(--shift-danger)">
        <div class="bksh-stat-icon" style="background:rgba(255,77,106,.1)"><svg viewBox="0 0 24 24" fill="none" stroke="var(--shift-danger)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;flex-shrink:0;" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg></div>
        <div class="bksh-stat-value" style="color:var(--shift-danger)"><?php echo (int)$stats->failed ?></div>
        <div class="bksh-stat-label">Failed</div>
      </div>
      <div class="bksh-stat-card" style="border-top-color:var(--shift-warning)">
        <div class="bksh-stat-icon" style="background:rgba(255,181,71,.1)"><svg viewBox="0 0 24 24" fill="none" stroke="var(--shift-warning)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;flex-shrink:0;" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg></div>
        <div class="bksh-stat-value" style="color:var(--shift-warning)"><?php echo (int)$stats->cancelled ?></div>
        <div class="bksh-stat-label">Cancelled</div>
      </div>
      <div class="bksh-stat-card">
        <div class="bksh-stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;flex-shrink:0;" aria-hidden="true"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/></svg></div>
        <div class="bksh-stat-value"><?php echo esc_html(size_format((int)$stats->total_size)) ?></div>
        <div class="bksh-stat-label">Total Stored</div>
      </div>
      <div class="bksh-stat-card">
        <div class="bksh-stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;flex-shrink:0;" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></div>
        <div class="bksh-stat-value" style="font-size:14px"><?php echo $stats->last_success ? esc_html(gmdate('d M H:i', strtotime($stats->last_success))) : '—' ?></div>
        <div class="bksh-stat-label">Last Success</div>
      </div>
    </div>

    <div class="bksh-card">
      <div class="bksh-card-header">
        <div class="bksh-card-title">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;flex-shrink:0;" aria-hidden="true"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
          Backup Log
        </div>
        <div style="display:flex;gap:8px;align-items:center">
          <a href="<?php echo esc_url( wp_nonce_url( '?page=bksh-log&action=reset_running', 'bksh_reset_running' ) ) ?>"
             class="bksh-btn bksh-btn-secondary bksh-btn-sm bksh-btn-destructive"
             onclick="return confirm('Mark all stuck RUNNING backups as failed?')"
             style="border-color:rgba(180,83,9,0.35);color:var(--shift-warning)">⟳ Reset running</a>
          <button id="bksh-clear-failed-btn"
             class="bksh-btn bksh-btn-secondary bksh-btn-sm bksh-btn-destructive"
             style="border-color:rgba(190,18,60,0.30);color:var(--shift-danger)">🗑 Clear failed</button>
        </div>
      </div>

      <div class="bksh-card-body" style="padding:0">
        <?php if ( ! empty( $backups ) ) : ?>
        <table class="bksh-table bksh-table-log">
          <thead>
            <tr>
              <th>#</th><th>Label</th><th>Type</th><th>Storage</th><th>Size</th>
              <th>Site</th><th>Status</th><th>Started</th><th>Duration</th><th>Actions</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ( $backups as $i => $b ) :
            $duration = '';
            if ( $b->completed_at && $b->created_at ) {
                $secs = strtotime( $b->completed_at ) - strtotime( $b->created_at );
                $duration = $secs >= 60 ? floor( $secs / 60 ) . 'm ' . ( $secs % 60 ) . 's' : $secs . 's';
            }
          ?>
          <tr>
            <td style="color:var(--shift-muted);font-size:11px"><?php echo (int)($offset + $i + 1) ?></td>
            <td>
              <div style="font-weight:600;color:var(--shift-text)"><?php echo esc_html( $b->label ) ?></div>
              <div style="font-size:10px;color:var(--shift-muted);font-family:monospace"><?php echo esc_html( substr( $b->backup_id, 0, 8 ) ) ?>&hellip;</div>
            </td>
            <td><span class="bksh-type type-<?php echo esc_attr($b->type) ?>"><?php echo esc_html($type_icons[ $b->type ] ?? strtoupper($b->type)) ?></span></td>
            <td style="font-size:13px"><?php echo esc_html($storage_icons[ $b->storage ] ?? $b->storage) ?></td>
            <td style="white-space:nowrap"><?php echo esc_html(size_format( (int) $b->size )) ?></td>
            <td style="font-size:12px;color:var(--shift-muted)"><?php echo esc_html( $b->site_url ) ?></td>
            <td><?php $display_status = $b->status === 'finalising' ? 'running' : $b->status; ?>
                    <span class="bksh-badge badge-<?php echo esc_attr($display_status) ?>"><?php echo esc_html( $b->status === 'finalising' ? 'finalising' : $b->status ) ?></span></td>
            <td style="font-size:12px;white-space:nowrap">
              <?php echo esc_html(gmdate( 'd M Y', strtotime( $b->created_at ) )) ?><br>
              <span style="color:var(--shift-muted)"><?php echo esc_html(gmdate( 'H:i:s', strtotime( $b->created_at ) )) ?></span>
            </td>
            <td style="font-size:12px;color:var(--shift-muted);white-space:nowrap"><?php echo esc_html($duration ?: '—') ?></td>
            <td>
              <div class="bksh-actions">
                <?php if ( $b->status === 'completed' && $b->file_path ) : ?>
                <button class="bksh-btn bksh-btn-secondary bksh-btn-sm bksh-modal-open"
                  data-modal="bksh-restore-modal" data-id="<?php echo absint($b->id) ?>" data-path="<?php echo esc_attr( $b->file_path ) ?>"
                  title="Restore">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px;flex-shrink:0;" aria-hidden="true"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 .49-4.72"/></svg>
                </button>
                <?php else : ?>
                <span class="bksh-actions-placeholder"></span>
                <?php endif; ?>
                <button class="bksh-btn bksh-btn-secondary bksh-btn-sm bksh-view-log"
                  data-backup-id="<?php echo esc_attr( $b->backup_id ) ?>"
                  data-label="<?php echo esc_attr( $b->label ) ?>" title="View log">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:13px;height:13px;flex-shrink:0;" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                  Log
                </button>
                <button class="bksh-btn bksh-btn-danger bksh-btn-sm bksh-delete-backup"
                  data-id="<?php echo absint($b->id) ?>" title="Delete">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px;flex-shrink:0;" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                </button>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>

        <?php if ( $total_pages > 1 ) : ?>
        <div style="padding:16px 20px;border-top:1px solid var(--shift-border);display:flex;align-items:center;justify-content:space-between">
          <span style="font-size:12px;color:var(--shift-muted)">
            Showing <?php echo (int)($offset + 1) ?>–<?php echo (int)min( $offset + $per_page, $total_rows ) ?> of <?php echo (int)$total_rows ?> entries
          </span>
          <div style="display:flex;gap:4px">
            <?php for ( $p = 1; $p <= $total_pages; $p++ ) : ?>
            <a href="?page=bksh-log&paged=<?php echo (int)$p ?><?php echo $status_filter ? esc_attr( "&status=$status_filter" ) : '' ?>"
               class="bksh-btn bksh-btn-secondary bksh-btn-sm <?php echo esc_attr( $p === $current_page ? 'active' : '' ) ?>"
               style="<?php echo esc_attr( $p === $current_page ? 'border-color:var(--shift-accent);color:var(--shift-accent)' : '' ) ?>">
              <?php echo (int)$p ?>
            </a>
            <?php endfor; ?>
          </div>
        </div>
        <?php endif; ?>

        <?php else : ?>
        <div class="bksh-empty">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:32px;height:32px;flex-shrink:0;opacity:.4;" aria-hidden="true"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
          <p>No backup activity yet. Run your first backup from the Dashboard.</p>
        </div>
        <?php endif; ?>
      </div>
    </div>

  </div>
</div>

<?php include __DIR__ . '/partials/restore-modal.php'; ?>

<!-- Log viewer modal -->
<div id="bksh-log-viewer-modal" class="bksh-modal-overlay">
  <div class="bksh-modal" style="width:860px;max-width:96vw">
    <div class="bksh-modal-header">
      <div class="bksh-modal-title">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px;flex-shrink:0;color:var(--shift-accent)" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
        Backup Log — <span id="bksh-log-viewer-label"></span>
      </div>
      <button class="bksh-modal-close">✕</button>
    </div>
    <div class="bksh-modal-body" style="padding:0">
      <div id="bksh-log-viewer-content" class="bksh-log" style="min-height:300px;max-height:60vh;border-radius:0;border:none;padding:16px;overflow-y:auto;">
        <div style="color:var(--shift-muted)">Loading log…</div>
      </div>
    </div>
    <div class="bksh-modal-footer" style="justify-content:space-between">
      <span id="bksh-log-viewer-meta" style="font-size:12px;color:var(--shift-muted)"></span>
      <button class="bksh-btn bksh-btn-secondary bksh-modal-close">Close</button>
    </div>
  </div>
</div>