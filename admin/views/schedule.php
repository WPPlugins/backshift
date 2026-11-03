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
$schedules = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}bksh_schedules ORDER BY created_at DESC"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- admin schedule queries
?>
<div class="bksh-wrap" data-bktheme="<?php echo esc_attr( Bksh_Admin::get_theme() ); ?>">
  <?php include __DIR__ . '/partials/header.php'; ?>
  <div class="bksh-content">

    <div class="bksh-grid">

      <!-- Create Schedule -->
      <div class="bksh-card">
        <div class="bksh-card-header">
          <div class="bksh-card-title"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/></svg> New Schedule</div>
        </div>
        <div class="bksh-card-body">
          <form class="bksh-settings-form" data-group="new_schedule" id="bksh-schedule-form">
            <div class="bksh-form-row">
              <label class="bksh-label">Schedule Name</label>
              <input name="name" class="bksh-input" placeholder="e.g. Daily Full Backup" required>
            </div>
            <div class="bksh-grid">
              <div class="bksh-form-row">
                <label class="bksh-label">Backup Type</label>
                <select name="type" class="bksh-select">
                  <option value="full">Full</option>
                  <option value="db">Database Only</option>
                  <option value="files">Files Only</option>
                </select>
              </div>
              <div class="bksh-form-row">
                <label class="bksh-label">Frequency</label>
                <select name="frequency" class="bksh-select">
                  <option value="hourly">Hourly</option>
                  <option value="daily" selected>Daily</option>
                  <option value="weekly">Weekly</option>
                  <option value="monthly">Monthly</option>
                </select>
              </div>
            </div>
            <div class="bksh-grid">
              <div class="bksh-form-row">
                <label class="bksh-label">Time of Day</label>
                <input name="time_of_day" type="time" class="bksh-input" value="02:00">
              </div>
              <div class="bksh-form-row">
                <label class="bksh-label">Storage Destination</label>
                <select name="storage" class="bksh-select">
                  <option value="local">Local (Server)</option>
                </select>
              </div>
            </div>
            <div class="bksh-form-row">
              <label class="bksh-label">Keep Last <span id="bksh-retention-val">7</span> Backups</label>
              <input name="retention" type="range" min="1" max="30" value="7" style="width:100%;accent-color:var(--shift-accent)"
                oninput="document.getElementById('bksh-retention-val').textContent=this.value">
              <div class="bksh-input-hint">Older backups beyond this limit will be deleted automatically.</div>
            </div>
            <button type="submit" class="bksh-btn bksh-btn-primary">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg> Create Schedule
            </button>
          </form>
        </div>
      </div>
      <div class="bksh-card">
        <div class="bksh-card-header">
          <div class="bksh-card-title"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg> Active Schedules</div>
        </div>
        <div class="bksh-card-body">
          <?php if ( $schedules ) : ?>
          <div class="bksh-schedule-list">
            <?php foreach ( $schedules as $s ) :
              $freq_labels = ['hourly'=>'Every hour','daily'=>'Daily','weekly'=>'Weekly','monthly'=>'Monthly'];
              $storage_icons = [
    'local'        => '💾 Local',
];
            ?>
            <div class="bksh-schedule-item">
              <div style="display:flex;align-items:center;gap:12px">
                <label class="bksh-toggle">
                  <input type="checkbox" <?php echo esc_attr( $s->active ? 'checked' : '' ) ?> onchange="bkshToggleSchedule(<?php echo absint($s->id) ?>, this.checked)">
                  <span class="bksh-toggle-slider"></span>
                </label>
                <div class="bksh-schedule-info">
                  <div class="bksh-schedule-name"><?php echo esc_html($s->name) ?></div>
                  <div class="bksh-schedule-meta">
                    <span>🕐 <?php echo esc_html($freq_labels[$s->frequency] ?? $s->frequency) ?> at <?php echo esc_html(gmdate('H:i', strtotime($s->time_of_day))) ?></span>
                    <span><span class="bksh-type type-<?php echo esc_attr($s->type) ?>"><?php echo esc_html(strtoupper($s->type)) ?></span></span>
                    <span><?php echo esc_html($storage_icons[$s->storage] ?? '') ?> <?php echo esc_html($s->storage) ?></span>
                    <span>🗄 Keep <?php echo esc_html($s->retention) ?></span>
                  </div>
                </div>
              </div>
              <div class="bksh-schedule-meta" style="flex-direction:column;text-align:right;gap:4px">
                <?php if ($s->last_run) : ?>
                <span>Last: <?php echo esc_html(gmdate('d M H:i', strtotime($s->last_run))) ?></span>
                <?php endif; ?>
                <?php if ($s->next_run) : ?>
                <span>Next: <?php echo esc_html(gmdate('d M H:i', strtotime($s->next_run))) ?></span>
                <?php endif; ?>
                <button class="bksh-btn bksh-btn-danger bksh-btn-sm" onclick="bkshDeleteSchedule(<?php echo absint($s->id) ?>, this)">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                </button>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
          <?php else : ?>
          <div class="bksh-empty"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg><p>No schedules configured yet.</p></div>
          <?php endif; ?>
        </div>
      </div>

    </div>
  </div>
</div>

