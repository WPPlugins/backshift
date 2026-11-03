=== BackShift — Backup & Migration ===
Contributors: yahakker
Tags: backup, migration, restore, shared hosting, wordpress backup
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Recommended PHP: 8.3 or greater
Recommended MySQL: 8.0 or greater / MariaDB 10.11 or greater
Stable tag: 2.0.9
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Stop backup timeouts. A powerful, lightweight backup and migration plugin built specifically for shared hosting.

== Description ==

Is your backup plugin crashing midway? Most popular backup plugins fail on cheap or strict shared hosting because of PHP timeouts and memory execution limits. 

**BackShift changes that.** Built with a smart **Chunked Engine**, BackShift breaks large site archives into tiny, bite-sized tasks. It runs smoothly on restricted servers where other plugins fail—preventing the dreaded "504 Gateway Timeout" or "Server Memory Exhausted" errors.

Best of all? In version 2.0.9, we completely removed all feature gating and retention limits from the free version. You get professional-grade, unrestricted local backups and migrations completely free.

= Why choose BackShift over traditional plugins? =
* **Zero Timeout Engine:** Engineered specifically to bypass execution limits on budget shared hosting.
* **WordPress 7 Ready:** Fully tested and optimized for the latest major WordPress 7 releases.
* **Truly Free Forever:** No limits on the number of backups, no restriction on schedules, and no locked basic features.
* **Lightweight & Clean:** Optimized assets, direct file streaming, and zero database bloating (the legacy Activity Log is completely removed).

**Core Features (100% Free):**
* **One-Click Full Backups:** Archive your entire website—both files and database—in seconds.
* **Smart Automatic Scheduling:** Set it and forget it with automated daily, weekly, or monthly schedules.
* **Instant 1-Click Restore:** Recover your site instantly from your dashboard using local or uploaded backup files.
* **Flawless Migration:** Move your entire WordPress site to a new domain or host without data corruption.
* **Built-in Security:** Automatic `.htaccess` rules protect your backup folder from public directory browsing.

**Need Cloud Automation?**
Upgrade to BackShift Pro to unlock automated off-site storage (Google Drive, Dropbox, Amazon S3, OneDrive, FTP), 1-click staging environments, and secure AES-256 backup encryption. Learn more at https://gt.tc.

== Installation ==

1. Upload the `backshift` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Navigate to **BackShift** in your WordPress dashboard.
4. Click **Start Backup** to secure your site immediately.

== Frequently Asked Questions ==

= Is BackShift really free? =
Yes! All core backup, restore, scheduling, and migration features are 100% free with zero limits on backup size or counts. The Pro upgrade is strictly for advanced cloud destinations (S3, Drive, Dropbox), staging, and encryption.

= Does it really fix server timeout issues? =
Yes. While other plugins try to compress everything at once (triggering server blocks), BackShift processes your files in consecutive chunks. If your hosting limits scripts to 30 seconds, BackShift pauses and resumes seamlessly.

= Where can I find documentation? =
Full setup guides and a comprehensive migration manual are available at https://gt.tc.

= Is my data secure? =
Absolutely. BackShift secures your backup directory against direct web access using `.htaccess` rules. Your backups stream directly without overloading your server's memory.

== Screenshots ==

1. Dashboard — Overview of recent backups and system status.
2. Backups — Management area for your site archives.
3. Restore — One-click restore from local or uploaded backup files.
4. Schedule — Configure automatic daily, weekly, or monthly backups.
5. Backup Log — Detailed log of every backup run with status and size.
6. Settings — Configuration for paths, scheduling, notifications, and exclusions.

== Changelog ==

= 2.0.9 =
* Removed all feature gating / retention limits from the WordPress.org version.
* Removed executable file generation in backup storage.
* Migrated backup path handling to `wp_upload_dir()`.
* Moved inline scripts/styles to properly enqueued assets.
* Re-tested on a clean install with `WP_DEBUG` enabled.

= 2.0.8 =
* Fully removed Activity Log feature (files, DB table, CSS, JS, settings).
* Removed all backup count and schedule count restrictions.
* Inline scripts and styles moved to wp_enqueue API.
* Fixed broken image reference in admin rate notice.
* Fixed schedule ID returned incorrectly after save.
* Improved security: backup downloads now stream directly without loading into memory.

= 2.0.7 =
* Minor internal cleanup and stability improvements.

= 2.0.6 =
* Fixed remaining notices and warnings flagged by Plugin Check.
* Cleaned up several deprecated function calls.
* General code quality improvements for WordPress.org compliance.

= 2.0.5 =
* Removed all remaining Pro-only references and code paths from the free version.
* Fixed undefined variable warnings thrown on certain hosting configurations.
* Resolved Plugin Check errors related to output buffering and direct file access.

= 2.0.4 =
* Further cleanup of Pro code that was incorrectly bundled in the free version.
* Fixed multiple PHP warnings surfaced by Plugin Check.
* Corrected escaping and sanitization issues flagged during review.

= 2.0.3 =
* Continued stripping Pro functionality that does not belong in the free plugin.
* Fixed plugin slug references left over from the original submission under a different name.
* Resolved Plugin Check warnings around nonce verification and capability checks.

= 2.0.2 =
* Renamed plugin slug and all internal references from the original rejected name to BackShift.
* Updated text domain, file headers, and directory structure to match the new slug.
* Fixed critical Plugin Check errors that caused the initial WordPress.org submission to be rejected.

= 2.0.1 =
* First resubmission after rejection — addressed naming policy violations.
* Removed Pro module hooks and admin menu items that should not be present in the free version.
* Fixed PHP notices on fresh installations.

= 2.0.0 =
* Initial submission (under a different name — rejected by WordPress.org).
* Complete rewrite with modern UI.
* New chunked backup and restore engine — no more timeouts.

== Upgrade Notice ==

= 2.0.9 =
Recommended update for all users. Removes all feature gating, migrates backup path to uploads directory, and moves all scripts/styles to wp_enqueue.

= 2.0.8 =
Recommended update for all users. Fully removes the Activity Log feature and clarifies free version limits.

= 2.0.6 =
Recommended update for all users. Fixes remaining Plugin Check warnings and deprecated function calls.

