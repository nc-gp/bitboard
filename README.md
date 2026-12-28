<h1 align="center">
  <img src="https://i.imgur.com/COz9BVy.png" alt="Bitboard logo">
  <br>
  BitBoard
</h1>

<div align="center">
  <img src="https://img.shields.io/badge/License-GPL_3.0-green" alt="License: GPL 3.0" />
  <img src="https://img.shields.io/badge/PHP-8.0%2B-blue" alt="PHP 8.0+" />
  <img src="https://img.shields.io/badge/Database-MySQL%20%2F%20MariaDB%20%2F%20SQLite-orange" alt="MySQL / MariaDB / SQLite" />
  <img src="https://img.shields.io/badge/Dependencies-none-brightgreen" alt="No dependencies" />
  <img src="https://img.shields.io/badge/Status-v0.3.0%20early%20development-red" alt="Status: v0.3.0 early development" />
  <img src="https://github.com/nc-gp/bitboard/actions/workflows/ci.yml/badge.svg" alt="CI" />
</div>

<h4 align="center">A lightweight, self-hosted forum engine in plain PHP.</h4>

<p align="center">
  <small>
    <!-- line-count:start -->
    56,075 lines of code across 612 files
    <!-- line-count:end -->
  </small>
</p>

> **BitBoard is in early development.** `v0.3.0` builds on the released v0.1.0 gate: CI covers
> PHP 8.0-8.4 with MySQL/MariaDB/SQLite, fresh install and upgrade coverage on Linux and Windows,
> and a security review, but the project is not production-ready yet. Expect unfinished features,
> breaking changes, and deferred hardening; see [TODO.md](TODO.md) and [docs/SECURITY.md](docs/SECURITY.md).

<p align="center">
  <a href="#screenshots">Screenshots</a> •
  <a href="#features">Features</a> •
  <a href="#quick-start">Quick start</a> •
  <a href="#documentation">Documentation</a> •
  <a href="#contributing">Contributing</a> •
  <a href="#license">License</a>
</p>

## Screenshots

<p align="center">
  <img src="docs/screenshots/home.webp" alt="BitBoard forum home page" width="49%">
  <img src="docs/screenshots/thread.webp" alt="BitBoard thread view" width="49%">
</p>

## Features

BitBoard is dependency-free: plain PHP, MySQLi/PDO SQLite, and vanilla JavaScript. There is no
Composer, npm, or build step. Tabler Icons is the only external front-end asset and is pinned via
CDN.

- **Forum:** categories, forums, and subforums; threads and replies; Markdown editing with preview
  and drafts; quotes, reactions, mentions, subscriptions, read tracking, and search filters.
- **Content:** private attachments with a drag-and-drop, paste, and thumbnail tray; inline placement
  in posts, upload progress, validation, and cleanup; safe Markdown rendering; SEO slugs,
  canonical URLs, OpenGraph/Twitter metadata, sitemap, and feed.
- **Accounts:** registration controls, optional email activation, password reset, two-factor
  authentication with backup codes, account settings and deletion, CSRF protection, and email
  delivery through PHP `mail()` or SMTP.
- **Abuse protection:** flood control, first-post approval, a rank permission for posting links, and
  bans for accounts, IP addresses and ranges, and email addresses.
- **Administration:** reports and approval queues, pin/lock/move moderation, edit history, prefixes,
  ranks and permissions, users, audit log with CSV export, dashboard, settings, and theme/mod
  managers.
- **Branding:** forum logo, footer logo, header banner or color, and accent color, all set in the
  admin panel.
- **Extensible:** bundled default theme with light/dark/auto modes, installable themes, and trusted
  mods with hooks, routes, assets, settings, migrations, admin pages, live chat, and social login.
- **Database:** MySQL 5.7+ / MariaDB 10.2+ or SQLite 3.27+, central schema and automatic
  migrations, with CLI health, backup, and restore for both drivers.
- **Responsive:** layouts for desktop, tablet, and phone, with English and Polish locales and automatic
  browser language detection.

## Quick start

Requirements: PHP 8.0+ with `mysqli` (MySQL/MariaDB) or `pdo_sqlite` (SQLite), and Apache with
`mod_rewrite` or Nginx. MySQL 5.7+ / MariaDB 10.2+ or SQLite 3.27+ is required.

1. Download or clone the repository into your web root. Prefer keeping `app/` outside the public
   document root when possible.
2. Make `app/` writable by the web server **only during installation**.
3. Open the site and complete the six-step installer. Choose MySQL/MariaDB or SQLite in step 3,
   and optionally include example content in step 5.
4. After installation, remove write access again:

   ```bash
   chmod -R a-w app/install
   chmod a-w app/config.php
   ```

5. Keep `app/` out of public reach and keep `app/storage/attachments/` writable.

Detailed setup, database configuration, manual `app/config.php` examples, Nginx rewrite rules,
reinstalling, and upgrading are covered in [docs/INSTALL.md](docs/INSTALL.md).

## Operations

```bash
php tools/bitboard.php health
php tools/bitboard.php mods
php tools/bitboard.php backup
php tools/bitboard.php restore path/to/backup.sql --force
```

Backups default to `app/storage/backups/` using `.sql` for MySQL/MariaDB or `.sqlite` for SQLite.
Restoring a non-empty database requires `--force`; see [docs/INSTALL.md](docs/INSTALL.md#operations)
for details.

## Documentation

- [docs/INSTALL.md](docs/INSTALL.md) — installation, database configuration, upgrades, Nginx, operations
- [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md) — project structure, localization, tests, contributing
- [docs/DATABASE.md](docs/DATABASE.md) — MySQL and SQLite architecture, schema, migrations
- [docs/THEMES.md](docs/THEMES.md) — theme structure and template reference
- [docs/MODS.md](docs/MODS.md) — mod manifest, hooks, routes, migrations, security model
- [docs/SECURITY.md](docs/SECURITY.md) — security review scope, fixes, and hardening notes
- [TODO.md](TODO.md) — backlog and release roadmap

## Contributing

1. Pick an item from [TODO.md](TODO.md) or open an issue first.
2. Keep the project dependency-free: plain PHP, no Composer or npm packages.
3. Follow the existing controller/page/widget/template structure.
4. Test on fresh MySQL/MariaDB and SQLite installations and describe manual verification steps in
   your pull request. See [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md) for test commands.

## Security

BitBoard **v0.3.0** builds on the release gate tracked in [TODO.md](TODO.md): the CI matrix covers
PHP 8.0-8.4 with MySQL/MariaDB/SQLite, fresh installs and upgrade migrations were verified on
Linux and Windows, and login/admin API paths received a manual security review. The project is
still early development and **not production-ready**; the remaining hardening recommendations are
listed in [docs/SECURITY.md](docs/SECURITY.md#residual-hardening-recommendations). Report security
issues privately through
[GitHub Security Advisories](https://github.com/nc-gp/bitboard/security/advisories/new).

## Credits

Built with PHP, MySQLi/PDO SQLite, and vanilla JavaScript. [Tabler Icons](https://tabler.io/icons)
3.49.0 is the only external front-end asset; tooltips, notifications, and editor helpers are local.

<a href="https://github.com/nc-gp/bitboard/graphs/contributors">
  <img src="https://contrib.rocks/image?repo=nc-gp/bitboard" alt="Contributors" />
</a>

## License

BitBoard is licensed under the [GNU General Public License v3.0](LICENSE).