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
<div id="bksh-restore-modal" class="bksh-modal-overlay">
  <div class="bksh-modal">
    <div class="bksh-modal-header">
      <div class="bksh-modal-title">🔄 Restore Backup</div>
      <button class="bksh-modal-close">✕</button>
    </div>
    <div class="bksh-modal-body">

      <input type="hidden" id="bksh-restore-id">
      <input type="hidden" id="bksh-restore-filepath">

      <div class="bksh-alert bksh-alert-warning">
        <span>⚠</span>
        <span>Restoring will overwrite your current site. Make a backup first if needed.</span>
      </div>

      <!-- What to restore -->
      <div class="bksh-section-title">Restore Components</div>
      <div class="bksh-toggle-row">
        <div>
          <div class="bksh-toggle-label">Database</div>
          <div class="bksh-toggle-desc">Restore all tables including posts, settings, users</div>
        </div>
        <label class="bksh-toggle"><input type="checkbox" id="bksh-restore-db" checked><span class="bksh-toggle-slider"></span></label>
      </div>
      <div class="bksh-toggle-row">
        <div>
          <div class="bksh-toggle-label">Files</div>
          <div class="bksh-toggle-desc">Restore themes, plugins, uploads and core files</div>
        </div>
        <label class="bksh-toggle"><input type="checkbox" id="bksh-restore-files" checked><span class="bksh-toggle-slider"></span></label>
      </div>



      <!-- Progress bar (hidden until restore starts) -->
      <div id="bksh-restore-progress-wrap" class="bksh-progress-wrap" style="display:none;margin-top:20px">
        <div class="bksh-progress-label">
          <span id="bksh-restore-progress-msg" style="color:var(--shift-text2)">Starting…</span>
          <span id="bksh-restore-progress-pct" style="color:var(--shift-accent);font-weight:600">0%</span>
        </div>
        <div class="bksh-progress-bar">
          <div class="bksh-progress-fill" id="bksh-restore-progress-fill" style="width:0%"></div>
        </div>
      </div>

      <!-- Log output -->
      <div id="bksh-log" class="bksh-log" style="display:none;margin-top:16px"></div>

    </div>
    <div class="bksh-modal-footer">
      <button class="bksh-btn bksh-btn-secondary bksh-modal-close" id="bksh-restore-cancel-btn">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:14px;height:14px;flex-shrink:0;transition:transform 0.22s ease" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        Close
      </button>
      <button id="bksh-do-restore" class="bksh-btn bksh-btn-danger">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 .49-4.72"/></svg> Start Restore
      </button>
    </div>
  </div>
</div>