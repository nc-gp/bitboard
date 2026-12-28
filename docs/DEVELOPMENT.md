# Development Guide

This guide covers the project layout, localization, migrations, and tests.
For adding themes or mods, see [THEMES.md](THEMES.md) and [MODS.md](MODS.md).
For database internals, see [DATABASE.md](DATABASE.md).

## Project structure

```text
index.php                 Front controller (forum pages)
api.php                   JSON API front controller
auto_loader.php           Dependency-free PSR-4-style class loader
app/
  BitBoard.php            Bootstrap: install check, config, DB, routing
  Classes/                Database, Template, permissions, sessions, utilities
  forum/                  Controllers, pages (including Admin/ section classes), structs, widgets
  install/                Web installer and access guard
  interfaces/             Page and installer step contracts
  migrations/             Numbered database upgrades, applied automatically
Api/                      API bootstrap and POST endpoints
assets/                   Global CSS/JS and installer assets
app/storage/              Private attachments, mail logs, backups, and application logs
themes/default/           Templates, styles, and images for the default theme
themes/_admin/            Reserved admin-panel shell, templates, and styles
tools/bitboard.php        CLI health check, backup, restore, and mod list
tests/                    Dependency-free API checks
docs/                     Mod, theme, template, database, and setup documentation
```

## Localization

Interface strings live in `app/locales/en.php` and `app/locales/pl.php`. English is the fallback.
The runtime loads the signed-in member's locale, then the `bb_locale` cookie set by the footer
switcher, then the best supported language from the browser's `Accept-Language` header, then the
site default from Admin → Settings, then English. A manual choice always wins over detection.

Templates use `{t:key}` placeholders and `{locale}` on the document element. Pages and widgets
use `Translator::Get()` or `Translator::Choice()` for dynamic strings and plurals.
Emails use the recipient's locale when set, otherwise the site default.

Members choose a language in account settings; guests use the footer language switcher at
`locale/<code>`. Adding a locale means adding a file to `app/locales/` and registering its label
in `app/Classes/Translator.php`.

English and Polish currently cover the public forum, authentication, account settings, search,
posting/editing, reports, notifications, emails, relative and timezone-aware dates, JavaScript messages, and the admin
shell, dashboard, settings, categories, forums, prefixes, users, bans, themes, mods, and audit
controls. Still English only: the installer, setting labels declared in `mod.json`, manifest
validation errors meant for mod authors, and historical audit-log entries written before
localization was added. Custom/test themes are intentionally left to theme authors.

JavaScript reads a generated `window.BB_I18N` object emitted with the footer scripts. Add keys to
`Translator::Js()` when a script needs a new translated string.

HTTP and session input goes through `App\Classes\Request` and `App\Classes\SessionManager`
(`Request::Query()`, `Request::Post()`, `Request::File()`, `Request::Ip()`, `SessionManager::Get()`,
`SessionManager::GetInformation()`, etc.) instead of reading superglobals directly. Only those
adapter classes, `UrlManager`, and `Log` read the PHP superglobals themselves.

## Line count

`cntlines.py` counts non-empty code lines in PHP, CSS, JavaScript, and HTML files:

```bash
python cntlines.py          # print the summary
python cntlines.py -v       # list every file
python cntlines.py -f       # write a report to dumps/
python cntlines.py -m       # refresh the line count block in README.md
```

## Tests

Dependency-free test scripts live in `tests/`:

```bash
php tests/database_driver.php
php tests/database_schema.php
php tests/timezone.php
php tests/portable_flows.php
php tests/install_config.php
php tests/pagination.php
php tests/accent_color.php
php tests/security.php
php tests/mods_api.php
php tests/social_login.php
php tests/smtp.php
php tests/migration_upgrade.php
php tests/installer_flow.php [sqlite|mysql|all] [examples|noexamples]
```

CI runs `.github/workflows/ci.yml` across PHP 8.0-8.4 with MySQL, MariaDB, and SQLite on
Linux, plus a Windows SQLite installer-flow job.

The database tests use the local `app/config.php` MySQL connection and temporary SQLite files
under `app/storage/`. `tests/installer_flow.php` copies the project to a temporary directory,
starts PHP's built-in server, and exercises fresh MySQL/SQLite installs, query-count debug
output, CLI health/backup/restore, bundled mods, admin panel sections (rendering, category
create/delete, and audit CSV export), and attachment HTTP edge cases (AJAX replies, fast-reply
uploads, inline edit replacement, invalid types, and oversized files). It requires the `curl`
extension and MySQL;
set `BB_TEST_MYSQL_HOST`, `BB_TEST_MYSQL_USER`, and `BB_TEST_MYSQL_PASS` to override the default
`localhost` / `root` / empty credentials.

Test on fresh MySQL/MariaDB and SQLite installations where relevant and describe manual
verification steps in your pull request. Other areas still rely on manual verification.

## Contributing

1. Pick an item from [TODO.md](../TODO.md) or open an issue first.
2. Keep the project dependency-free: plain PHP, MySQLi/PDO SQLite, and vanilla JavaScript. Do not
   add Composer or npm packages.
3. Follow the existing controller/page/widget/template structure.
4. Update docs when behavior or configuration changes.