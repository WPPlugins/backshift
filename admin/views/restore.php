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
?>
<div class="bksh-wrap" data-bktheme="<?php echo esc_attr( Bksh_Admin::get_theme() ); ?>">
  <?php include __DIR__ . '/partials/header.php'; ?>
  <div class="bksh-content">

    <div class="bksh-grid">

      <!-- ══ Drag & Drop Import ════════════════════════════════ -->
      <div class="bksh-card">
        <div class="bksh-card-header">
          <div class="bksh-card-title">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
            Import Backup File
          </div>
          <span style="font-size:11px;color:var(--shift-muted)">Any size — chunked upload</span>
        </div>
        <div class="bksh-card-body">

          <!-- Drop zone -->
          <div id="bksh-dropzone" class="bksh-dropzone bksh-import-zone">
            <div class="bksh-import-icon">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
            </div>
            <div class="bksh-import-title">Drop your <code>.zip</code> file here</div>
            <div class="bksh-import-hint">Or <span class="bksh-import-browse">click to browse</span> — no size limit, chunked upload</div>
          </div>
          <input type="file" id="bksh-file-input" accept=".zip,.zip" style="display:none">

          <!-- Upload progress (hidden until upload starts) -->
          <div id="bksh-upload-progress" style="display:none;margin-top:18px">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;font-size:13px">
              <span id="bksh-up-filename" style="color:var(--shift-text2);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:70%"></span>
              <span id="bksh-up-pct" style="color:var(--shift-accent);font-weight:600;flex-shrink:0;margin-left:8px">0%</span>
            </div>
            <div class="bksh-progress-bar">
              <div class="bksh-progress-fill" id="bksh-up-fill" style="width:0%"></div>
            </div>
            <div style="display:flex;justify-content:space-between;margin-top:6px;font-size:11px;color:var(--shift-muted)">
              <span id="bksh-up-speed"></span>
              <span id="bksh-up-eta"></span>
            </div>
          </div>

          <!-- File ready state -->
          <div id="bksh-upload-ready" style="display:none;margin-top:14px">
            <div class="bksh-alert bksh-alert-success" style="margin-bottom:0;display:flex;align-items:center;justify-content:space-between">
              <div style="display:flex;align-items:center;gap:10px">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px;flex-shrink:0" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                <span id="bksh-upload-ready-name" style="font-weight:600"></span>
                <span id="bksh-upload-ready-size" style="opacity:.7;font-size:12px"></span>
              </div>
              <button id="bksh-upload-change" class="bksh-btn bksh-btn-secondary bksh-btn-sm">Change</button>
            </div>
          </div>

          <!-- Error state -->
          <div id="bksh-upload-error" style="display:none;margin-top:14px">
            <div class="bksh-alert bksh-alert-danger">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:14px;height:14px;flex-shrink:0" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
              <span id="bksh-upload-error-msg"></span>
            </div>
          </div>

        </div>
      </div>

      <!-- ══ Select from existing backups ═════════════════════ -->
      <div class="bksh-card">
        <div class="bksh-card-header">
          <div class="bksh-card-title">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0" aria-hidden="true"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
            Existing Backups
          </div>
        </div>
        <div class="bksh-card-body" style="padding:0">
          <?php
          global $wpdb;
          $backups = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}bksh_backups WHERE status='completed' ORDER BY created_at DESC LIMIT 20"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- admin restore queries
          if ( $backups ) : ?>
          <table class="bksh-table bksh-table-restore">
            <thead><tr><th>Label</th><th>Type</th><th>Size</th><th>Date</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($backups as $b) : ?>
            <tr>
              <td><?php echo esc_html($b->label) ?></td>
              <td><span class="bksh-type type-<?php echo esc_attr($b->type) ?>"><?php echo esc_html(strtoupper($b->type)) ?></span></td>
              <td><?php echo esc_html( size_format( $b->size ) ) ?></td>
              <td style="font-size:12px"><?php echo esc_html(gmdate('d M Y H:i', strtotime($b->created_at))) ?></td>
              <td>
                <div class="bksh-actions">
                <button class="bksh-btn bksh-btn-secondary bksh-btn-sm bksh-modal-open bksh-restore-btn"
                  data-modal="bksh-restore-modal"
                  data-id="<?php echo absint($b->id) ?>"
                  data-path="<?php echo esc_attr($b->file_path) ?>"
                  title="Restore this backup">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:14px;height:14px;flex-shrink:0" aria-hidden="true"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 .49-4.72"/></svg>
                  Restore
                </button>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
          <?php else : ?>
          <div class="bksh-empty">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="21 15 21 21 15 21"/><polyline points="3 9 3 3 9 3"/><path d="M21 3l-7 7M3 21l7-7"/></svg>
            <p>No completed backups yet.</p>
          </div>
          <?php endif; ?>
        </div>
      </div>

    </div><!-- /grid -->

    <!-- ══ Restore options (shown after file is ready) ════════ -->
    <div class="bksh-card" id="bksh-restore-options-card" style="display:none">
      <div class="bksh-card-header">
        <div class="bksh-card-title">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0" aria-hidden="true"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 .49-4.72"/></svg>
          Restore Options
        </div>
        <span id="bksh-restore-options-file" style="font-size:12px;color:var(--shift-muted)"></span>
      </div>
      <div class="bksh-card-body">
        <input type="hidden" id="bksh-restore-id" value="">
        <input type="hidden" id="bksh-restore-filepath" value="">

        <div class="bksh-alert bksh-alert-warning">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:14px;height:14px;flex-shrink:0" aria-hidden="true"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
          <span>Restoring will overwrite your current site. Make a fresh backup first if needed.</span>
        </div>

        <div class="bksh-grid">
          <div>
            <div class="bksh-section-title">Restore Components</div>
            <div class="bksh-toggle-row">
              <div><div class="bksh-toggle-label">Database</div><div class="bksh-toggle-desc">Restore all tables from backup</div></div>
              <label class="bksh-toggle"><input type="checkbox" id="bksh-restore-db" checked><span class="bksh-toggle-slider"></span></label>
            </div>
            <div class="bksh-toggle-row">
              <div><div class="bksh-toggle-label">Files</div><div class="bksh-toggle-desc">Restore WordPress files</div></div>
              <label class="bksh-toggle"><input type="checkbox" id="bksh-restore-files" checked><span class="bksh-toggle-slider"></span></label>
            </div>
          </div>
        </div>

        <div id="bksh-log" class="bksh-log" style="display:none;margin-top:16px"></div>

        <div style="margin-top:20px;display:flex;gap:12px;align-items:center">
          <button id="bksh-do-restore" class="bksh-btn bksh-btn-danger">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:14px;height:14px;flex-shrink:0" aria-hidden="true"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 .49-4.72"/></svg>
            Start Restore
          </button>
          <span style="font-size:12px;color:var(--shift-muted)">This cannot be undone — ensure you have a recent backup</span>
        </div>

      </div>
    </div>

  </div>
</div>

<?php include __DIR__ . '/partials/restore-modal.php'; ?>
