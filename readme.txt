=== Kamra Backup ===
Contributors: charlie_hun
Tags: backup, incremental backup, database backup, restic, restore
Requires at least: 5.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Incremental off-site backups of files and database to an open, exportable restic repository, driven by the wpKamra service.

== Description ==

Kamra Backup connects your WordPress site to the wpKamra backup service, operated by CSB IT Bt. The service drives the backups in short, resumable steps, so they work on shared hosting without shell access. A site that the service cannot reach asks for the steps itself.

What makes it different:

* **Incremental by default.** Only new or changed files are uploaded, found by size, modification time and SHA-256 hash. Of the database, only changed ranges of rows are uploaded, as plain SQL.
* **An open repository with the full history.** Every backup is a snapshot in a standard [restic](https://restic.net/) repository, one per customer. The stock restic tool opens it: plain files and plain SQL.
* **A backup before automatic updates.** The site is backed up before WordPress updates its core, a plugin or a theme by itself.
* **Restore from the plugin.** Restore everything, the files, the database, or selected tables and folders. Only what differs from the site is downloaded, and the database is switched in one step at the end.
* **Restore onto a fresh WordPress.** A one-time restore key brings the site back; you see first which plugins and themes will not run there. The service can also restore to an empty hosting account.
* **Your own destinations, server side.** The service can also keep copies on destinations you own, such as your S3 bucket; the site never sees their keys.
* **Native WordPress admin.** Backups, Restore and Settings screens, a dashboard widget and Site Health tests, in English, Hungarian, German and Slovenian.

The plugin has no paid features and no limits: storage, backup frequency and destinations are set by your wpKamra plan on the service.

The plugin installs no code from the service: no updates, add-ons or scripts; updates come only through WordPress.org. A restore writes back only the site's own backed-up files and database, PHP included: its plugins, themes and, if chosen, WordPress itself (wp-config.php is always kept). Meanwhile its own `.maintenance` and, while WordPress is replaced, `wp-settings.php` stand in; lines of `.htaccess`, `.user.ini` or `php.ini` that load a removed file are switched off. Restores can also be started from the wpKamra dashboard by the account holder or the hosting provider.

== External services ==

This plugin is the client of the **wpKamra backup service operated by CSB IT Bt.** (https://www.awh.hu; directly, or for your hosting provider as a partner). It does nothing until an administrator connects the site in **Kamra Backup → Settings** with the service address and a one-time connect key, or restores an existing site there with a one-time restore key. Until then, the plugin makes no outgoing requests at all.

When the site is connected, and only then:

* **Pairing** (once, when you click Connect): the connect key, the site's public signing key, the site address (home URL) and the address where the service reaches the site are sent to the service you entered. The service then asks the site's REST API for a one-time proof that the key belongs to this site; if it cannot reach the site, you can connect without it.
* **Asking for work**: the plugin asks the service whether a backup or restore is due. If the service cannot reach the site, or this was chosen in the dashboard, it asks every few minutes and for each step of a running job; otherwise once a day after 26 hours without a request from the service. WP-Cron, a request of the site to itself, WP-CLI or an open Kamra Backup screen starts it. It sends what started it, a hash that tells copies of the site apart and the state of the last step, no site content. **Never ask the service for work** in Settings turns this off.
* **Backups** (whenever the service starts one: on your plan's schedule, from the wpKamra dashboard, or when you click Back up now): the service sends signed requests to the site's REST API (`/kamra-backup/v1/tick`), or answers the site's questions. The plugin then uploads: the list of the site's files with their sizes, dates, permissions and hashes; the contents of new and changed files, `wp-config.php` included; a dump of the WordPress database tables; and site information (WordPress, PHP and database versions, site address, table prefix, character set, locale, excluded paths, the active theme, the plugins with their versions, a network's address and number of sites).
* **Before automatic updates** (on by default): a backup request as above, then its state every 5 seconds, up to 2 minutes.
* **The Restore screen**: when you open it, the plugin asks for the list of this site's snapshots; while a restore runs, for its state every 5 to 10 seconds.
* **Downloads** (when you click Request the download on a snapshot's page): the snapshot's id and what to download.
* **Disconnect** (when you click Disconnect this site, or delete the plugin): a request to disconnect the site on the service too.
* **Restore an existing site** (once, when you click Restore this site): the restore key instead of a connect key, with the same data as pairing. The key decides whether this WordPress replaces the backed-up site or becomes a new one.
* **Restore requests** (when you click Restore this snapshot): the snapshot's id and what to restore, with the names of selected tables and paths.
* **Restores** (when you, the account holder or the hosting provider start one, also from the wpKamra dashboard): the plugin downloads what it needs of the snapshot: only the site's own backed-up data, PHP included. After restoring an existing site, it requests the site's own front page and admin-ajax.php to check that they work.
* **Nothing else**: no tracking, no analytics, no telemetry. Requests name the plugin's version and, after pairing, are signed; the site's secret key never leaves the site. Disconnecting deletes the site's key; backups already on the service are kept there.

The WP-CLI commands (`wp kamra-backup`) send the same requests as the buttons they stand for.

The service address is the one you enter when connecting (given by CSB IT Bt. or your provider). Terms of service: https://www.awh.hu/en/company/tos — Privacy policy: https://www.awh.hu/en/company/privacy-policy

== Installation ==

1. Install and activate the plugin.
2. Get a connect key from the wpKamra dashboard or your provider's client area.
3. Go to **Kamra Backup → Settings**, enter the service address and the connect key, and click **Connect**.

Requirements: 64-bit PHP 7.4+ with the `mysqli` extension (restoring also needs `pdo_sqlite`), sodium (the extension or WordPress's bundled sodium_compat), and a site served over HTTPS.

== Frequently Asked Questions ==

= Where are the backups stored? =

On the wpKamra service, in a restic repository per customer, and on any extra destinations configured there. The plugin keeps only the site key and a local index of the last backup, in a randomly named directory: beside the web root when that is safe, else in uploads.

= Does it slow down my site? =

Backups run in steps of at most 20 seconds, one at a time.

= What if the service cannot reach my site? =

Behind a firewall or a password, the site asks the service for its backups and restores itself. WordPress does this only when it has visitors: with few, run `wp kamra-backup work` from a system cron job every five minutes. If the site cannot reach itself, keep the **Restore** screen open during a restore. Restore keys need a site that the service reaches.

= What happens before an automatic update? =

The update waits up to 2 minutes for a backup, then goes ahead; a backup not finished by then is stopped. **Kamra Backup → Settings** can switch it off.

= Several sites share my database. Are their tables backed up? =

No, only the tables with this site's prefix, unless you enable "Other database tables" in Settings.

= Does it work on a multisite network? =

Yes, for the whole network: all files and every site's tables. A restore is of all its sites, or of one. The screens are in the Network Admin, for super admins.

= Can I use WP-CLI? =

Yes: `wp kamra-backup pair`, `backup`, `snapshots`, `restore`, `work` and `status`; see `wp help kamra-backup`.

= My server is gone. How do I get the site back? =

Install WordPress and Kamra Backup on the new host, create a restore key in the wpKamra dashboard, and use **Restore an existing site** in **Kamra Backup → Settings**.

== Screenshots ==

1. The Backups screen: status, Back up now and the site's backup and restore runs.
2. The Restore screen lists the service's snapshots of the site.
3. A restore in progress, driven by the service.
4. Settings: connecting the site with a one-time connect key.
5. Restore an existing site onto a fresh WordPress.
6. The dashboard widget beside the Site Health status.

== Changelog ==

= 1.4.1 =
* The plugin's private folder is never created in a web root; when in doubt it goes into the uploads folder.
* A restore could empty a moved or renamed `wp-content` folder. It now refuses when the folder's path differs in the snapshot.
* Caches are left out also with such a `wp-content`.

= 1.4.0 =
* Backups and restores of sites that the service cannot reach.
* Multisite: restore a network onto an empty one, or one site of it.
* Restores keep what the backup could not read.

== Upgrade Notice ==

= 1.4.1 =
Safer restores with a moved or renamed wp-content folder. Sites that the service cannot reach, and keeping all files a backup could not read, need the wpKamra service 1.4.0; the rest 1.0.1, snapshot downloads and disconnecting 1.1.0, views and triggers 1.2.0.
