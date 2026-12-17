<?php
/**
 * BackShift — Backup & Migration
 *
 * @package     BackShift
 * @author      Yahakker
 * @license     GPL-2.0+
 * @link        https://wordpress.org/plugins/backshift/
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 */
if ( ! defined( 'ABSPATH' ) ) exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- view/template partial, variables are local scope not global
$general = get_option('bksh_settings_general', []);
$notif   = get_option('bksh_settings_notifications', []);
$excl    = get_option('bksh_settings_exclusions', []);
?>
<div class="bksh-wrap" data-bktheme="<?php echo esc_attr( Bksh_Admin::get_theme() ); ?>">
  <?php include __DIR__ . '/partials/header.php'; ?>
  <div class="bksh-content">

    <!-- Local Storage Path — full width above the grid -->
    <div class="bksh-card" style="margin-bottom:24px">
      <div class="bksh-card-header">
        <div class="bksh-card-title"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/><line x1="12" y1="12" x2="12" y2="16"/><line x1="10" y1="14" x2="14" y2="14"/></svg> Local Storage Location</div>
      </div>
      <div class="bksh-card-body">
        <?php
          $saved_path    = get_option( 'bksh_local_backup_path', '' );
          // wp_upload_dir()['basedir'] handles relocated uploads and multisite correctly.
          $upload_dir    = wp_upload_dir();
          $default_path  = trailingslashit( $upload_dir['basedir'] ) . 'backshift-backups';
          $current_path  = BKSH_BACKUP_DIR;
          global $wp_filesystem;
          if ( empty( $wp_filesystem ) ) {
              require_once ABSPATH . 'wp-admin/includes/file.php';
              WP_Filesystem();
          }
          $is_writable   = $wp_filesystem->is_writable( $current_path ) || ( ! is_dir( $current_path ) && $wp_filesystem->is_writable( dirname( $current_path ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- pre-flight path check
          $is_default    = empty( $saved_path );
        ?>

        <div class="bksh-alert bksh-alert-info" style="margin-bottom:24px">
          <span>💡</span>
          <span>Backups are stored in <code>uploads/backshift-backups/</code>, protected by <code>.htaccess</code> (Apache, LiteSpeed) and given long random file names. <strong>Running Nginx?</strong> It ignores <code>.htaccess</code>, so add a rule that denies access to <code>/wp-content/uploads/backshift-backups/</code>. A custom location must be a folder inside the uploads directory.</span>
        </div>

        <form id="bksh-local-storage-form" method="post" onsubmit="return false;">
          <div class="bksh-form-row">
            <label class="bksh-label">Backup Directory (absolute server path)</label>
            <div style="display:flex;gap:10px;align-items:center;margin-top:8px">
              <input id="bksh-backup-path" name="backup_path" class="bksh-input" style="flex:1;font-family:monospace"
                value="<?php echo esc_attr( $saved_path ) ?>"
                placeholder="<?php echo esc_attr( $default_path ) ?>">
              <button type="button" id="bksh-test-path" class="bksh-btn bksh-btn-secondary">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg> Test
              </button>
              <button type="submit" class="bksh-btn bksh-btn-primary">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><path d="M19 21l-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/></svg> Save
              </button>
            </div>
          </div>

          <!-- Status -->
          <div id="bksh-path-status" style="margin-top:20px">
            <div class="bksh-sysinfo">
              <div class="bksh-sysinfo-item">
                <div class="bksh-sysinfo-key">Active path</div>
                <div class="bksh-sysinfo-val" style="font-family:monospace;font-size:12px"><?php echo esc_html( rtrim( $current_path, '/' ) ) ?></div>
              </div>
              <div class="bksh-sysinfo-item">
                <div class="bksh-sysinfo-key">Inside web root</div>
                <?php
                  // get_home_path() = public web root; ABSPATH differs in subdirectory installs.
                  $web_root    = wp_normalize_path( get_home_path() );
                  $norm_path   = wp_normalize_path( $current_path );
                  $in_web_root = ( strpos( $norm_path, $web_root ) === 0 );
                ?>
                <div class="bksh-sysinfo-val <?php echo esc_attr( $in_web_root ? 'bad' : 'ok' ) ?>">
                  <?php echo esc_html( $in_web_root ? '⚠ Yes — consider moving outside web root' : '✓ No — good!' ) ?>
                </div>
              </div>
              <div class="bksh-sysinfo-item">
                <div class="bksh-sysinfo-key">Writable</div>
                <?php // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- pre-flight path check before WP_Filesystem init ?>
                <div class="bksh-sysinfo-val <?php echo esc_attr( $is_writable ? 'ok' : 'bad' ) ?>"><?php echo esc_html( $is_writable ? '✓ Yes' : '✗ No — check permissions' ) ?></div>
              </div>
              <div class="bksh-sysinfo-item">
                <div class="bksh-sysinfo-key">Disk free</div>
                <div class="bksh-sysinfo-val"><?php echo is_dir( $current_path ) ? esc_html( size_format( disk_free_space( $current_path ) ) ) : '—' ?></div>
              </div>
              <div class="bksh-sysinfo-item">
                <div class="bksh-sysinfo-key">Using</div>
                <div class="bksh-sysinfo-val <?php echo esc_attr( $is_default ? '' : 'ok' ) ?>"><?php echo esc_html( $is_default ? 'Default location' : '✓ Custom location' ) ?></div>
              </div>
            </div>
          </div>

          <div id="bksh-path-test-result" style="margin-top:12px;display:none"></div>
        </form>
      </div>
    </div>

    <div class="bksh-grid">

      <!-- General Settings -->
      <div class="bksh-card">
        <div class="bksh-card-header">
          <div class="bksh-card-title"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg> General Settings</div>
        </div>
        <div class="bksh-card-body">
          <form class="bksh-settings-form" data-group="settings_general">
            <div class="bksh-form-row">
              <label class="bksh-label">Default Backup Type</label>
              <select id="bksh-default-type" name="default_type" class="bksh-select">
                <option value="full"  <?php echo ($general['default_type']??'full')==='full'?'selected':'' ?>>Full Backup</option>
                <option value="db"    <?php echo ($general['default_type']??'')==='db'?'selected':'' ?>>Database Only</option>
                <option value="files" <?php echo ($general['default_type']??'')==='files'?'selected':'' ?>>Files Only</option>
              </select>
            </div>
            <div class="bksh-form-row">
              <label class="bksh-label">Backup Filename Prefix</label>
              <input name="filename_prefix" class="bksh-input" value="<?php echo esc_attr($general['filename_prefix']??'backshift') ?>" placeholder="backshift">
            </div>
            <hr class="bksh-divider">
            <button type="submit" class="bksh-btn bksh-btn-primary">Save General Settings</button>
          </form>
        </div>
      </div>

      <!-- Notifications -->
      <div class="bksh-card">
        <div class="bksh-card-header">
          <div class="bksh-card-title"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg> Email Notifications</div>
        </div>
        <div class="bksh-card-body">
          <form class="bksh-settings-form" data-group="settings_notifications">
            <div class="bksh-toggle-row">
              <div>
                <div class="bksh-toggle-label">Notify on Backup Success</div>
              </div>
              <label class="bksh-toggle">
                <input type="checkbox" name="on_success" value="1" <?php echo !empty($notif['on_success'])?'checked':'' ?>>
                <span class="bksh-toggle-slider"></span>
              </label>
            </div>
            <div class="bksh-toggle-row">
              <div>
                <div class="bksh-toggle-label">Notify on Backup Failure</div>
              </div>
              <label class="bksh-toggle">
                <input type="checkbox" name="on_failure" value="1" <?php echo !empty($notif['on_failure'])?'checked':'' ?>>
                <span class="bksh-toggle-slider"></span>
              </label>
            </div>
            <div class="bksh-form-row" style="margin-top:16px">
              <label class="bksh-label">Notification Email</label>
              <input name="email" class="bksh-input" type="email" value="<?php echo esc_attr($notif['email']??get_bloginfo('admin_email')) ?>" placeholder="admin@example.com">
            </div>
            <div class="bksh-form-row">
              <label class="bksh-label">Webhook URL (Slack / Discord / custom)</label>
              <input name="webhook_url" class="bksh-input" value="<?php echo esc_attr($notif['webhook_url']??'') ?>" placeholder="https://hooks.slack.com/…">
              <div class="bksh-input-hint">A JSON POST will be sent to this URL after every backup.</div>
            </div>
            <button type="submit" class="bksh-btn bksh-btn-primary">Save Notification Settings</button>
          </form>
        </div>
      </div>

      <!-- Exclusions -->
      <div class="bksh-card">
        <div class="bksh-card-header">
          <div class="bksh-card-title"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg> Exclusions</div>
        </div>
        <div class="bksh-card-body">
          <form class="bksh-settings-form" data-group="settings_exclusions">
            <div class="bksh-form-row">
              <label class="bksh-label">Exclude Directories (one per line)</label>
              <textarea name="exclude_paths" class="bksh-textarea" rows="5" placeholder="/wp-content/cache/&#10;/wp-content/upgrade/"><?php echo esc_textarea($excl['exclude_paths']??'') ?></textarea>
              <div class="bksh-input-hint">Absolute paths or paths relative to ABSPATH.</div>
            </div>
            <div class="bksh-form-row">
              <label class="bksh-label">Exclude Database Tables (one per line)</label>
              <textarea name="exclude_tables" class="bksh-textarea" rows="4" placeholder="wp_wc_sessions&#10;wp_actionscheduler_logs"><?php echo esc_textarea($excl['exclude_tables']??'') ?></textarea>
              <div class="bksh-input-hint">Exact table names including prefix.</div>
            </div>
            <button type="submit" class="bksh-btn bksh-btn-primary">Save Exclusions</button>
          </form>
        </div>
      </div>

      <!-- Danger Zone -->
      <div class="bksh-card bksh-card-danger">
        <div class="bksh-card-header">
          <div class="bksh-card-title"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;width:16px;height:16px;min-width:16px;min-height:16px;flex-shrink:0;" aria-hidden="true"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg> Danger Zone</div>
        </div>
        <div class="bksh-card-body">
          <div class="bksh-alert bksh-alert-danger"><span>⚠</span><span>These actions are irreversible. Proceed with caution.</span></div>
          <div>
            <div class="bksh-danger-row">
              <div class="bksh-danger-row-info">
                <div class="bksh-danger-row-title">Delete All Backups</div>
                <div class="bksh-danger-row-desc">Remove all backup files and database records</div>
              </div>
              <button class="bksh-btn bksh-btn-danger bksh-btn-sm" style="min-width:100px;justify-content:center" onclick="bkshDeleteAllBackups()">Delete All</button>
            </div>
            <div class="bksh-danger-row">
              <div class="bksh-danger-row-info">
                <div class="bksh-danger-row-title">Reset Plugin Settings</div>
                <div class="bksh-danger-row-desc">Clear all configurations and reset to defaults</div>
              </div>
              <button class="bksh-btn bksh-btn-danger bksh-btn-sm" style="min-width:100px;justify-content:center" onclick="bkshResetSettings()">Reset</button>
            </div>
          </div>
        </div>
      </div>

    </div>


    <div class="bksh-card" style="display:flex;align-items:center;justify-content:center;flex-wrap:wrap;gap:12px;padding:14px 16px;font-size:12px;color:var(--shift-muted)">
      <span>
        <a href="https://backshift.ilyasm.dev" target="_blank" rel="noopener" style="color:inherit;text-decoration:none">backshift.ilyasm.dev</a>
        &nbsp;&middot;&nbsp; WordPress Backup &amp; Migration Plugin
      </span>
    </div>

    <div class="bksh-card bksh-footer-card">
      <div class="bksh-plugin-footer">
        <div class="bksh-plugin-footer-brand">
          <div class="bksh-logo">
            <img src="<?php echo esc_url( BKSH_PLUGIN_URL . 'admin/images/backshift-logo-dark.png' ); ?>" alt="BackShift" class="bksh-logo-img bksh-logo-img--dark" height="28">
            <img src="<?php echo esc_url( BKSH_PLUGIN_URL . 'admin/images/backshift-logo-light.png' ); ?>" alt="BackShift" class="bksh-logo-img bksh-logo-img--light" height="28">
          </div>
          <div class="bksh-plugin-footer-meta">
               Version <?php echo esc_html(BKSH_VERSION); ?> &middot; WordPress Backup &amp; Migration
          </div>
        </div>
        <div class="bksh-plugin-footer-actions">
          <a href="https://backshift.ilyasm.dev/documentation" class="bksh-btn bksh-btn-secondary bksh-btn-sm" target="_blank">📚 Documentation</a>
          <a href="https://backshift.ilyasm.dev/support" class="bksh-btn bksh-btn-secondary bksh-btn-sm" target="_blank">🛟 Support</a>
          <a href="https://wordpress.org/support/plugin/backshift/reviews/" class="bksh-btn bksh-btn-rate bksh-btn-sm" target="_blank">⭐ Rate Plugin</a>
        </div>
      </div>
    </div>

  </div>
</div>