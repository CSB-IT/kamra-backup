=== Kamra Backup ===
Contributors: charlie_hun
Tags: backup, incremental backup, database backup, restic, restore
Requires at least: 5.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Incremental off-site backups of files and database to an open, exportable restic repository, driven by the wpKamra service.

== Description ==

Kamra Backup connects your WordPress site to the wpKamra backup service, operated by CSB IT Bt. The service drives the backups in short, resumable steps, so they work on shared hosting with strict time limits, without WP-Cron and without shell access.

What makes it different:

* **Incremental by default.** Only new or changed files are uploaded; files are compared by size, modification time and a SHA-256 hash, with a rolling re-check for changes that keep both. Tables are dumped as plain SQL in stable primary-key ranges, so unchanged ranges are not uploaded again and unchanged tables are skipped.
* **An open repository with the full history.** Every backup is a snapshot in a standard [restic](https://restic.net/) repository, one per customer. It can be exported and opened with the stock restic tool: plain files and plain SQL, no proprietary format.
* **A backup before automatic updates.** Before WordPress updates its core, a plugin or a theme by itself, the site is backed up.
* **Restore from the plugin.** Pick a snapshot in **Kamra Backup → Restore** and restore everything, the files, the database, or selected tables and folders. It runs in the background; only what differs from the site is downloaded, and the database is switched in one step at the end.
* **Restore onto a fresh WordPress.** After a move or a lost server, bring the site back with a one-time restore key, and see first which plugins and themes will not run on the new server. The service can also restore to an empty hosting account.
* **Your own destinations, server side.** The service can also keep copies on destinations you own (for example your S3 bucket); their credentials stay on the service, never on the site.
* **Native WordPress admin.** Backups, Restore and Settings screens, a dashboard widget and a Site Health test in the admin's own look; in English, Hungarian, German and Slovenian.

The plugin has no paid features and no limits: storage, backup frequency and destinations are set by your wpKamra plan on the service.

The plugin installs no code from the service: no updates, add-ons or scripts; updates come only through WordPress.org. A restore writes back only the site's own backed-up files and database, PHP included: its plugins, themes and, if chosen, WordPress itself (wp-config.php is always kept). Restores can also be started from the wpKamra dashboard by the account holder or the hosting provider.

== External services ==

This plugin is the client of the **wpKamra backup service operated by CSB IT Bt.** (https://www.awh.hu; directly, or for your hosting provider as a partner). It does nothing until an administrator connects the site in **Kamra Backup → Settings** with the service address and a one-time connect key, or restores an existing site there with a one-time restore key. Until then, the plugin makes no outgoing requests at all.

When the site is connected, and only then:

* **Pairing** (once, when you click Connect): the connect key, the site's public signing key, the site address (home URL) and the address where the service reaches the site are sent to the service you entered. The service then asks the site's REST API for a one-time proof that the key belongs to this site.
* **Backups** (whenever the service starts one: on your plan's schedule, from the wpKamra dashboard, or when you click Back up now): the service sends signed requests to the site's REST API (`/kamra-backup/v1/tick`). In response the plugin uploads to the service: the list of the site's files with their sizes, dates, permissions and hashes; the contents of new and changed files; a dump of the WordPress database tables; and site information (WordPress, PHP and database versions, site address, table prefix, active theme and plugins with their versions, locale).
* **Before automatic updates** (on by default): a backup request as above, then its state every 5 seconds, up to 2 minutes.
* **The Restore screen**: when you open it, the plugin asks the service for the list of this site's snapshots (dates, sizes, WordPress and PHP versions). Nothing from the site is sent.
* **Downloads** (when you click Request the download on a snapshot's page): the snapshot's id and what to download; the service answers with a download link, shown once.
* **Disconnect** (when you click Disconnect this site, or delete the plugin): a request to disconnect the site on the service too.
* **Restore an existing site** (once, when you click Restore this site): the restore key instead of a connect key, with the same data as pairing. Depending on the key, this WordPress replaces the backed-up site in the service (the old installation is disconnected) or becomes a new site there.
* **Restore requests** (when you click Restore this snapshot): the snapshot's id and the chosen scope (everything, files, database, or the selected table names and paths).
* **Restore progress** (while a restore runs and the Restore screen is open): the plugin asks the service for the restore's state every 5 to 10 seconds.
* **Restores** (when you, the account holder or the hosting provider start one, also from the wpKamra dashboard): the plugin fetches the snapshot's file and database lists from the service and downloads the files and database chunks it needs into this site: the site's own backed-up files, including the PHP of its plugins, themes and, when chosen, WordPress itself; never code of the service's own. After restoring an existing site, the plugin requests the site's own front page and admin-ajax.php to check which restored plugins and theme keep it working; these requests stay on your server.
* **Nothing else**: no tracking, no analytics, no telemetry. Every request is signed; the site's secret key never leaves the site. Disconnecting deletes the site's key; backups already on the service are kept there.

The WP-CLI commands (`wp kamra-backup`) send the same requests as the buttons they stand for.

The service address is the one you enter when connecting (given by CSB IT Bt. or your provider). Terms of service: https://www.awh.hu/en/company/tos — Privacy policy: https://www.awh.hu/en/company/privacy-policy

== Installation ==

1. Install and activate the plugin.
2. Get a connect key from the wpKamra dashboard or your provider's client area.
3. Go to **Kamra Backup → Settings**, enter the service address and the connect key, and click **Connect**.

Requirements: 64-bit PHP 7.4 or newer with the `mysqli` extension (restoring also needs `pdo_sqlite`), sodium (the extension or WordPress's bundled sodium_compat), and a site served over HTTPS.

== Frequently Asked Questions ==

= Where are the backups stored? =

On the wpKamra service, in a restic repository per customer, and on any extra destinations configured there. The plugin keeps only a small private state (the site key and a local index of the last backup) in a randomly named directory, outside the web root when possible.

= Does it slow down my site? =

Backups run in steps of at most 20 seconds, one at a time, paced by the service. Only changes are uploaded.

= What happens before an automatic update? =

The update waits up to 2 minutes for a backup, then always goes ahead; a backup not finished by then is stopped rather than saved half-updated. **Kamra Backup → Settings** shows the last result and can switch it off. Updates you start yourself are not affected.

= Several sites share my database. Are their tables backed up too? =

No. Only the tables with this site's table prefix are backed up, unless you enable "Other database tables" in the settings.

= Does it work on a multisite network? =

Only on the main site of the main network, for super admins: from there it backs up and restores the whole network (every site's tables and all files). Subsites get no Kamra Backup screens and are not backed up separately.

= Can I use WP-CLI? =

Yes: `wp kamra-backup pair`, `backup`, `snapshots`, `restore` and `status`; see `wp help kamra-backup`.

= My server is gone. How do I get the site back? =

Install WordPress and Kamra Backup on the new host, create a restore key for the snapshot in the wpKamra dashboard, and use **Restore an existing site** in **Kamra Backup → Settings**.

== Screenshots ==

1. The Backups screen: status, Back up now and the backup and restore runs of the site.
2. The Restore screen lists the service's snapshots of the site.
3. A restore in progress, driven by the service.
4. Settings: connecting the site with the service address and a one-time connect key.
5. Restore an existing site: bring a backed-up site back onto a fresh WordPress.
6. The dashboard widget beside the Site Health status.

== Changelog ==

= 1.3.0 =
* A root .user.ini, php.ini or .htaccess that loads a missing file no longer stops a restore with a fatal error: such a line is turned off or the file left out, with a warning, and under PHP-FPM the restore waits until PHP no longer uses the old .user.ini.
* A restore that keeps the current WordPress core restores the site's own files under wp-admin/ and wp-includes/; PHP files there, and settings files that make PHP load or run other files, are left out and named in the warnings.
* On a server with a binary log, a restore says once why triggers cannot be recreated without SUPER and what to ask the host.

== Upgrade Notice ==

= 1.3.0 =
Restores no longer stop on a root settings file that loads a missing file. Like 1.2.0, it needs the wpKamra service 1.0.1 or later; snapshot downloads and disconnecting on the service need 1.1.0, views and triggers 1.2.0.
