# Kamra Backup

The WordPress plugin of the **wpKamra** backup service, operated by [CSB IT Bt.](https://www.csb-it.hu/en/): incremental off-site backups of a site's files and database to an open [restic](https://restic.net/) repository, and restores from the plugin.

The service drives the backups in short, resumable steps, so they work on shared hosting with strict time limits, without WP-Cron and without shell access. **The plugin needs a wpKamra account**, directly or through a hosting provider that offers wpKamra. Until a site is connected, it makes no outgoing requests at all.

- Incremental by default: only new or changed files are uploaded, and tables are dumped as plain SQL in stable primary-key ranges.
- An open repository with the full history: every backup is a snapshot in a standard restic repository that can be exported and opened with the stock restic tool.
- A backup before WordPress updates its core, a plugin or a theme automatically.
- Restore everything, the files, the database, or selected tables and folders, from the plugin or onto a fresh WordPress with a one-time restore key.
- Native WordPress admin screens, a dashboard widget, a Site Health test and WP-CLI commands; in English, Hungarian, German and Slovenian.

What the plugin sends to the service, and when, is in [readme.txt](readme.txt), under "External services".

![The Backups screen: status, Back up now and the backup and restore runs of the site](.github/screenshots/screenshot-1.png)

![The Restore screen lists the service's snapshots of the site](.github/screenshots/screenshot-2.png)

## Installation

It needs WordPress 5.3 and 64-bit PHP 7.4 or later with `mysqli` (restoring also needs `pdo_sqlite`), and a site served over HTTPS.

1. Get the plugin's zip from your wpKamra dashboard or your hosting provider's client area, or install Kamra Backup from the WordPress.org plugin directory once it is listed there.
2. In WordPress, open **Plugins → Add New → Upload Plugin**, choose the zip, and activate the plugin.
3. Get a connect key from the wpKamra dashboard or your provider's client area, then enter the service address and the key in **Kamra Backup → Settings** and click **Connect**.

GitHub's own "Download ZIP" unpacks to a folder with another name than `kamra-backup`, so WordPress would take it for another plugin. Use the release's zip.

## Where it is developed

Kamra Backup is developed together with the wpKamra service in CSB IT's own repository, where the plugin's tests run against the service. Each release is published here as one commit and one tag (`v<version>`), with the files that go to WordPress.org: the PHP, the script and the translations are the files that run, nothing is minified or generated. The tests and the development tools are not here.

## Contributing

Pull requests are welcome: fixes, translations, documentation, ideas. Please:

- keep PHP 7.4 compatibility and the [WordPress coding standards](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/php/);
- make every text the user sees translatable, with the text domain `kamra-backup`;
- add no request to another server and no code that the plugin downloads: the plugin must stay within the [WordPress.org plugin guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/);
- say in the pull request what the change fixes or adds and how you tried it.

We review pull requests here. An accepted change is merged here and also applied in the source repository, with you as its co-author, so the next release carries it. A release's commit then brings the files here to that release exactly.

For a larger change, open an issue first, so we can agree on the way before you write it.

## Reporting a problem

- **A bug or a wish:** open an [issue](https://github.com/CSB-IT/kamra-backup/issues). Say which versions of the plugin, WordPress and PHP you use and what **Kamra Backup → Backups** shows. Leave out keys, passwords, and names or paths you do not want to be public.
- **A security problem:** please open no public issue. Use **Security → [Report a vulnerability](https://github.com/CSB-IT/kamra-backup/security/advisories/new)**, which only the maintainers can read.
- **A backup or restore that did not do what you expected:** ask your wpKamra provider first. The service's log of the run is there.

## License

Copyright (C) 2026 CSB IT Bt.

This program is free software; you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation; either version 2 of the License, or (at your option) any later version (GPL-2.0-or-later). The text of version 2 is in [LICENSE](LICENSE).

Kamra Backup is not affiliated with WordPress or the WordPress Foundation. restic is a separate program under its own license.
