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
$general      = get_option( 'bksh_settings_general', [] );
$default_type = $general['default_type'] ?? 'full';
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
global $wpdb;
$backups = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}bksh_backups ORDER BY created_at DESC LIMIT 100"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- admin backup list queries
?>
<div class="bksh-wrap" data-bktheme="<?php echo esc_attr( Bksh_Admin::get_theme() ); ?>">
  <?php include __DIR__ . '/partials/header.php'; ?>
  <div class="bksh-content">
   
    <?php global $wpdb; ?>

    <div class="bksh-card-header" style="padding:0 0 24px 0;background:none;border:none">
      <div class="bksh-card-title" style="font-size:20px"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><polyline points="21 15 21 21 15 21"/><polyline points="3 9 3 3 9 3"/><path d="M21 3l-7 7M3 21l7-7"/></svg> All Backups</div>
      <div style="display:flex;gap:10px">
        <select id="bksh-backup-type" class="bksh-select" style="width:auto">
          <option value="full"  <?php selected( $default_type, 'full' ); ?>>Full Backup</option>
          <option value="db"    <?php selected( $default_type, 'db' ); ?>>Database Only</option>
          <option value="files" <?php selected( $default_type, 'files' ); ?>>Files Only</option>
        </select>
        <select id="bksh-backup-storage" class="bksh-select" style="width:auto">
          <option value="local">Local (Server)</option>
        </select>
        <input id="bksh-backup-label" class="bksh-input" style="width:200px" placeholder="Label (optional)">
        <button id="bksh-start-backup" class="bksh-btn bksh-btn-primary">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><polyline points="21 15 21 21 15 21"/><polyline points="3 9 3 3 9 3"/><path d="M21 3l-7 7M3 21l7-7"/></svg>
          <span class="bksh-btn-text">New Backup</span>
        </button>
      </div>
    </div>

    <!-- Progress -->
    <div id="bksh-progress-wrap" style="display:none;margin-bottom:24px">
      <div class="bksh-progress-wrap">
        <div class="bksh-progress-label">
            <span id="bksh-progress-msg">Backup in progress…</span>
            <span style="display:flex;align-items:center;gap:8px">
              <span id="bksh-progress-pct">0%</span>
              <button id="bksh-cancel-backup" class="bksh-btn bksh-btn-danger bksh-btn-sm" style="padding:4px 10px;font-size:11px">✕ Cancel</button>
            </span>
          </div>
        <div class="bksh-progress-bar"><div class="bksh-progress-fill" id="bksh-progress-fill" style="width:0%"></div></div>
      </div>
      <div id="bksh-log" class="bksh-log" style="margin-top:12px"></div>
    </div>

    <div class="bksh-card">
      <div class="bksh-card-body" style="padding:0">
        <?php if ( $backups ) : ?>
        <table class="bksh-table bksh-table-backups">
          <thead><tr>
            <th>#</th>
            <th>Label</th>
            <th>Type</th>
            <th>Storage</th>
            <th>Size</th>
            <th>Site URL</th>
            <th>Status</th>
            <th>Created</th>
            <th>Actions</th>
          </tr></thead>
          <tbody>
          <?php foreach ( $backups as $i => $b ) : ?>
            <tr data-backup-id="<?php echo esc_attr($b->backup_id) ?>" data-status="<?php echo esc_attr($b->status) ?>">
              <td style="color:var(--shift-muted);font-size:12px"><?php echo (int)($i + 1) ?></td>
              <td>
                <div style="font-weight:600;color:var(--shift-text)"><?php echo esc_html($b->label) ?></div>
                <div style="font-size:11px;color:var(--shift-muted);font-family:monospace"><?php echo esc_html(substr($b->backup_id,0,12)) ?>…</div>
              </td>
              <td><span class="bksh-type type-<?php echo esc_attr($b->type) ?>"><?php echo esc_html(strtoupper($b->type)) ?></span></td>
              <td>
                <?php
                echo esc_html($storage_icons[$b->storage] ?? $b->storage);
                ?>
              </td>
              <td><?php echo $b->size ? esc_html(size_format($b->size)) : '—' ?></td>
              <td style="font-size:12px;color:var(--shift-muted)"><?php echo esc_html($b->site_url) ?></td>
              <td><span class="bksh-badge badge-<?php echo esc_attr($b->status) ?>"><?php echo esc_html($b->status) ?></span></td>
              <td style="font-size:12px;white-space:nowrap"><?php echo esc_html(gmdate('d M Y H:i', strtotime($b->created_at))) ?></td>
              <td>
                <div class="bksh-actions" style="justify-content:flex-end">
                  <?php if ( $b->status === 'completed' && $b->file_path ) : ?>
                    <?php
                      $has_archive    = file_exists($b->file_path);
                    ?>
                    <button class="bksh-btn bksh-btn-secondary bksh-btn-sm bksh-modal-open"
                      data-modal="bksh-restore-modal" data-id="<?php echo absint($b->id) ?>" data-path="<?php echo esc_attr($b->file_path) ?>"
                      title="Restore this backup">
                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 .49-4.72"/></svg>
                    </button>
                      <?php if ( $has_archive ) : ?>
                      <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin-ajax.php?action=bksh_download_archive&id='.absint($b->id)), 'bksh_nonce', 'nonce')) ?>"
                         class="bksh-btn bksh-btn-secondary bksh-btn-sm" title="Download .zip backup archive">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg> .zip
                      </a>

                      <?php endif; ?>
                    <?php endif; ?>
                  <button class="bksh-btn bksh-btn-danger bksh-btn-sm bksh-delete-backup"
                    data-id="<?php echo absint($b->id) ?>" title="Delete">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                  </button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php else : ?>
        <div class="bksh-empty">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><polyline points="21 15 21 21 15 21"/><polyline points="3 9 3 3 9 3"/><path d="M21 3l-7 7M3 21l7-7"/></svg>
          <p>No backups found. Create your first backup above.</p>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<!-- Restore Modal -->
<?php include __DIR__ . '/partials/restore-modal.php'; ?>



