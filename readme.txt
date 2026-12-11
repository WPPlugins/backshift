=== BackShift — Backup & Migration ===
Contributors: yahakker
Tags: backup, migration, restore, database backup, scheduled backups
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up, restore and move your WordPress site. Chunked engine for shared hosting, scheduled backups, one-click restore. No backup limits.

== Description ==

**BackShift** makes a full backup of your WordPress site (files and database), restores it with one click and helps you move the site to a new domain or host. It is built for ordinary shared hosting: instead of one long request that can hit a PHP time limit, the work is split into small steps that pause and resume automatically.

= Features =

* **Full, database-only or files-only backups** — start one with a single click and watch live progress.
* **Chunked engine** — large sites are processed in small steps to stay within PHP time and memory limits.
* **Scheduled backups** — automatic daily, weekly or monthly backups.
* **One-click restore** — restore from a backup on this server or from an uploaded backup file.
* **Migration** — restore on a new domain with automatic URL replacement (including serialized data) and database table prefix change.
* **Download and delete** — download any backup as a ZIP, or remove old ones.
* **Email notifications** when a backup finishes.
* **Backup log** with the result of every run.
* **Protected backup folder** — `.htaccess` rules block direct web access.
* **Light and dark admin interface.**
* **No limits** on the number of backups or schedules.

= Documentation and support =

* Guides and migration manual: [backshift.ilyasm.dev/documentation](https://backshift.ilyasm.dev/documentation)
* Questions or problems: use the support forum on this page. Every topic is read and answered.

= Honest note =

BackShift is a young plugin. If you find a bug or something is unclear, please tell us in the support forum — we fix problems quickly. If it works well for you, a review helps other people find it.

== Installation ==

1. Upload the `backshift` folder to the `/wp-content/plugins/` directory, or install it via **Plugins → Add New**.
2. Activate the plugin through the **Plugins** menu.
3. Open **BackShift** in your dashboard.
4. Click **Start Backup**.

= Moving a site to a new domain or host =

1. Create a backup on the old site and download it.
2. Install WordPress and BackShift on the new site.
3. Open the **Restore** page, upload the backup file and enter the new site URL.
4. Start the restore. URLs and the table prefix are updated automatically.

== Frequently Asked Questions ==

= Is BackShift really free? =

Yes. Backup, scheduling, restore and migration are free, with no limit on the number of backups or schedules.

= Does it work on shared hosting? =

It is designed for it. The chunked engine splits work into small steps and resumes automatically, so a single request does not have to finish the whole job within the PHP time limit. Very restrictive hosts can still block long jobs; if that happens, tell us in the forum with your hosting provider and PHP limits.

= Where are my backups stored? =

In a protected folder inside your `wp-content/uploads` directory. Direct web access is blocked with `.htaccess` rules. Download important backups and keep a copy off the server.

= Can I restore a backup on a different domain? =

Yes. Enter the new URL when restoring. BackShift replaces the old URL, including inside serialized data, and can change the database table prefix.

= Does BackShift send my data anywhere? =

No. The plugin keeps your backups on your own server. It does not upload backups or site data to any external service.

= What happens when I uninstall it? =

Deactivating the plugin keeps your backups. Download any backup you want to keep before deleting the plugin.

= Where can I find documentation? =

At [backshift.ilyasm.dev/documentation](https://backshift.ilyasm.dev/documentation).

= Where do I get support? =

Post in the support forum on this page, or see [backshift.ilyasm.dev/support](https://backshift.ilyasm.dev/support).

== Screenshots ==

1. Dashboard overview with backup stats and site health panel (dark mode)
2. Backup in progress with live log output (dark mode)
3. Restore in progress (dark mode)
4. Schedule manager with active schedules (dark mode)
5. Backup log history (dark mode)
6. Settings page (dark mode)

== Changelog ==

= 2.1.0 =
* Tested with WordPress 7.2.
* Updated website, documentation and support links.
* Clearer plugin description, FAQ and migration instructions.

= 2.0.9 =
* Removed all feature gating and retention limits from the WordPress.org version.
* Backup path now uses `wp_upload_dir()`.
* Scripts and styles loaded through `wp_enqueue`.
* Backup downloads are streamed instead of loaded into memory.

= 2.0.0 – 2.0.8 =
* Complete rewrite with a new interface and chunked backup and restore engine.
* Code quality, security and WordPress.org guideline fixes.

== Upgrade Notice ==

= 2.1.0 =
Compatibility update for WordPress 7.2 with updated links and documentation. No changes to backups or settings.
