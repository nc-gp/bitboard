# Installing and Running BitBoard

This guide covers the detailed installation, configuration, upgrade, and
maintenance steps. For a quick overview, see the [README](../README.md).

## Requirements

| Component | Version / notes |
| --- | --- |
| PHP | 8.0+ (8.1+ recommended), with the `mysqli` extension (MySQL/MariaDB) or `pdo_sqlite` extension (SQLite) |
| Database | MySQL 5.7+ / MariaDB 10.2+, or SQLite 3.27+ |
| Web server | Apache 2.4+ with `mod_rewrite`, or Nginx with an equivalent rewrite rule |
| Filesystem | Temporary write access to `app/` during installation; persistent write access to `app/storage/attachments/` and `app/storage/mail/` (and `app/storage/` for a SQLite database file) |

BitBoard runs on Windows and Linux. Root and subdirectory installs are both supported.

## Installation

1. Download or clone the repository into your web root. Prefer keeping `app/` outside the
   document root when your host supports it.
2. Enable `.htaccess` (for Apache, `AllowOverride All`).
3. Make `app/` writable by the web server **only during installation**.
4. Open the site in your browser and complete the six installer steps.
5. After installation, remove write access again. The installer writes `app/config.php` and
   `app/install/lock` / `app/install/step`:

   ```bash
   chmod -R a-w app/install
   chmod a-w app/config.php
   ```

6. Keep `app/` out of public reach. The bundled root `.htaccess` blocks `/app/...`; use the
   Nginx rules below or move `app/` outside the document root if your server ignores it.
7. Keep `app/storage/attachments/` writable by the web server. Attachment files are served
   through `/attachment/{id}` after forum permission checks and are never linked directly.
8. Keep `app/storage/mail/` writable if you use the log or SMTP mail transport. The SMTP password
   is stored there.
9. Choose how email is sent in **Settings > Mail** and use **Send test message** to check it.
   The default log transport does not deliver anything. SMTP needs the PHP `openssl` extension
   for encrypted connections.

The admin panel route is chosen in installer step 5 (default `/admin`). Pick a non-obvious path
before exposing the forum publicly.

The installer creates the first administrator with a verified email address, so that account can
sign in immediately. Later registrations require email activation. If the
forum cannot send email, turn off **Require email activation** in **Settings > Registration**, or
activate members one by one in **Users**. Installer step 5 includes
an enabled-by-default **Include example content** option that seeds example categories, forums,
member accounts, threads, and replies; uncheck it for a minimal forum. Example member accounts
use random passwords meant for testing mentions, profiles, and hover cards, not for signing in.

Installing or deleting themes from the admin panel requires write access to `themes/`. Leave it
writable if you manage themes from the browser; otherwise remove write access after copying the
theme folder in manually.

`app/install/lock` and `app/install/step` are sensitive control files. Do not expose, edit, or
delete them except when intentionally reinstalling on a development copy.

## Database configuration

The installer supports two database drivers and writes the selected connection to `app/config.php`:

- **MySQL / MariaDB** stores `host`, `user`, `pass`, and `name`. Config files without a `driver`
  key default to MySQL, so existing installations keep working unchanged.
- **SQLite** stores `driver = 'sqlite'` and a `path` relative to the project root (or an absolute
  path) that must resolve inside `app/storage/`. The default installer path is
  `app/storage/bitboard.sqlite`. The installer creates the file when missing and refuses to use an
  existing non-empty SQLite file.

PHP needs the `mysqli` extension for MySQL/MariaDB or `pdo_sqlite` for SQLite. Keep SQLite
database files outside the public web root and make sure the web server can write to
`app/storage/` and the database file.

### Manual configuration

The installer generates `app/config.php`. To create it by hand for MySQL/MariaDB, omit the
`driver` key or set it to `mysql`:

```php
<?php

$config['host'] = 'localhost';
$config['user'] = 'bitboard';
$config['pass'] = 'change-me';
$config['name'] = 'bitboard';

// Optional: append the per-page query count as an HTML comment.
$config['debug'] = false;

// Optional: canonical URL used for emails and absolute links.
// $config['base_url'] = 'https://forum.example.com';
```

For SQLite, point `path` at a file under `app/storage/`:

```php
<?php

$config['driver'] = 'sqlite';
$config['path'] = 'app/storage/bitboard.sqlite';

// Optional: append the per-page query count as an HTML comment.
$config['debug'] = false;

// Optional: canonical URL used for emails and absolute links.
// $config['base_url'] = 'https://forum.example.com';
```

`app/config.php` is git-ignored. Never commit real credentials. Setting `base_url` is
recommended in production so password-reset and activation emails always use your canonical host
instead of the request's `Host` header.

## Reinstalling

Restore write access, delete the installer state and config, then reload the site:

```bash
chmod -R u+w app/install
chmod u+w app/config.php
rm app/install/lock app/install/step app/config.php
```

The database is **not** dropped and SQLite database files are left in place, so existing tables
and seeded rows may conflict with a fresh install. Only reinstall on a development copy.

## Upgrading

Database changes ship as numbered migrations in `app/migrations/`. After replacing the application
files, the next request applies any pending migrations automatically and records them in
`bit_migrations`; no manual SQL or reinstall is needed.

Back up the database before upgrading (`php tools/bitboard.php backup`). If a migration fails, the
request stops before rendering a page and the error is written to the PHP error log, so the forum does
not silently run against a partially upgraded schema. `App\Classes\Migrator::Status($db)` lists
applied and pending versions for diagnostics. Migrations must work on both MySQL/MariaDB and SQLite;
see [DATABASE.md](DATABASE.md) for schema and portable SQL rules.

The database user needs `CREATE`/`ALTER` privileges while an upgrade runs; you can revoke them
again afterwards if your host allows it.

Pre-release migration history is squashed into `001_initial_schema.php`, which creates the
current schema baseline. To add a post-release migration, create the next sequential
`NNN_description.php` file (starting at `002`) returning `version`, `name`, and an `up`
callable. Keep migrations idempotent so they are safe on databases that already received an
earlier in-place upgrade. Development databases created before the squash should be
reset/reinstalled.

## Nginx

Apache is the supported server. For Nginx, mirror the `.htaccess` behavior:

```nginx
location / {
    try_files $uri $uri/ @bitboard;
}

location @bitboard {
    # Apache passes the action without a leading slash; match that behavior.
    rewrite ^/(.*)$ /index.php?action=$1 last;
}

location ^~ /api/ {
    # ApiMain expects the "api/" prefix in data, e.g. data=api/settings.
    rewrite ^/api/(.*)$ /api.php?data=api/$1 last;
}

location ^~ /app/ {
    deny all;
}
```

## Operations

```bash
php tools/bitboard.php health
php tools/bitboard.php mods
php tools/bitboard.php backup
php tools/bitboard.php backup /path/to/backup.sql
php tools/bitboard.php backup /path/to/backup.sqlite
php tools/bitboard.php restore /path/to/backup.sql --force
php tools/bitboard.php restore /path/to/backup.sqlite --force
```

`health` checks PHP/extensions, configuration, the database connection, core tables, required
columns, and (for SQLite) the database directory plus foreign-key/WAL settings. `mods` lists
installed mods, their status, and manifest or boot errors without executing mod code.

Backups default to `app/storage/backups/` with a `.sql` extension for MySQL/MariaDB SQL dumps or a
`.sqlite` extension for SQLite snapshots (`VACUUM INTO`). Restoring into a non-empty database
requires `--force`; take a fresh backup first and stop writes while a restore runs. SQLite restore
validates the backup header and integrity check, replaces the configured database file, and removes
stale `-wal`/`-shm`/`-journal` sidecars. Application errors and warnings are written as JSON lines
to `app/storage/logs/bitboard.log` and rotate at 5 MB. If bootstrap fails before the normal error
page can load, a standalone 500 page is rendered.