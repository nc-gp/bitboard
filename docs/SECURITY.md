# Security Review: Login and Admin Flows

This document records the manual security review of BitBoard's login,
registration, account settings, admin pages, and admin API flows.

## Review scope

- Session cookie settings, idle/absolute timeouts, session ID rotation, logout,
  and CSRF token handling
- Password login, rate limiting, registration controls, activation links, and
  password reset tokens
- Admin panel permission checks and CSRF validation on state-changing actions
- Admin API authentication, route allowlisting, permission enforcement, CSRF
  validation, and account/ban state
- Upload and archive handling for avatars, attachments, themes, and mods
- External login state/PKCE handling and explicit account linking

## Fixes applied during the review

- **Admin section authorization** (`app/forum/pages/AdminPage.php`): `MANAGING_SETTINGS`
  is now enforced for settings, categories, forums, prefixes, and themes, and
  those navigation entries are hidden when the permission is missing. This
  closes direct POST access to category/forum/prefix management by staff with
  only `ADMIN_PANEL_ACCESS`.
- **Fresh admin API authorization** (`Api/Classes/ApiMain.php`): every API
  request reloads the account and rank flags from the database, checks for an
  active ban or missing `VIEWING_FORUM` permission, updates the session user,
  and only then enforces the route permission. Revoked admin permissions and
  bans no longer remain usable through an existing session snapshot.
- **Email validation/header injection** (`app/Classes/EmailUtils.php`,
  `app/forum/controllers/MailController.php`): addresses with whitespace,
  control characters, display names, or malformed syntax are rejected before
  use in `mail()`; display header values are stripped of control characters.
- **SMTP transport** (`app/Classes/Mail/`, `Api/POST/Mail.php`): certificates are verified,
  and STARTTLS never falls back to plain text. The password is kept in
  `app/storage/mail/smtp.json` (mode 0600), outside the database and its backups, and is
  never sent to the browser, mods, or logs. It must be entered again when the server or
  username changes or encryption is turned off.
- **Forgot-password timing** (`app/forum/pages/ForgotPage.php`): mail is sent after the
  response, so delivery time does not reveal whether an account exists.
- **Canonical base URL** (`app/Classes/UrlManager.php`, `app/BitBoard.php`,
  `Api/Classes/ApiMain.php`): optional `$config['base_url']` pins generated
  links and emailed activation/reset links to the configured canonical host
  instead of trusting the request `Host` header. The installer docs recommend
  setting it in production.
- **Page factory hardening** (`app/Classes/PageFactory.php`): page identifiers
  are restricted to lowercase alphanumeric/underscore names before class
  autoloading.
- **Response hardening** (`app/Classes/Response.php`, `index.php`, `api.php`,
  `Api/Classes/ApiResponse.php`): basic anti-sniffing, clickjacking, referrer, and
  API no-store headers are sent.
- **Account settings confirmation and session revocation**
  (`app/forum/pages/SettingsPage.php`, `app/forum/structs/AccountStruct.php`,
  `app/BitBoard.php`, `Api/Classes/ApiMain.php`): email and password changes require
  the current password. Changing a password clears activation/reset tokens and makes
  other sessions fail their next request because the stored session password
  fingerprint no longer matches; the current session stays signed in.
- **Forgot-password throttle** (`app/Classes/PasswordResetThrottle.php`,
  `app/forum/pages/ForgotPage.php`, `app/migrations/002_password_reset_attempts.php`):
  recovery requests are limited to five per IP in a 15-minute window.
- **Flood control** (`app/Classes/FloodControl.php`, `app/migrations/003_flood_control.php`):
  configurable minimum delays between new threads/replies, searches, and reports, set under
  Settings > Limits. Members are tracked by account and guests by IP address; staff are exempt.
  Rejected requests get status 429 with a `Retry-After` header. If the check itself fails, the
  request is allowed and the error is logged.
- **IP and email bans** (`app/forum/controllers/AddressBanController.php`,
  `app/migrations/006_address_bans.php`): single addresses, CIDR ranges, and exact email
  addresses, managed under Bans > IP and email. They block registration, password and provider
  login, activation links, and changing an account to a banned email. Password login reports a
  ban only after the password is verified. Staff are exempt at login, and administrators cannot
  ban their own address. Sessions that are already open stay valid; ban the account to end them.
  The address is `REMOTE_ADDR`, so behind a reverse proxy the web server must restore the real
  client address first, or a ban would match every visitor.
- **First-post approval** (`app/forum/controllers/PendingPostController.php`,
  `app/forum/pages/PendingPage.php`, `app/migrations/007_post_approval.php`): each rank can
  require approval until a member has a set number of published threads and replies; staff ranks
  are exempt. Held posts live in their own table, so pages, search, and mods never see them before
  approval. Their attachments open only for the author and for staff who can view reports.
  A member can have at most 10 held posts.
- **Link posting permission** (`app/Classes/LinkPolicy.php`): ranks without `POSTING_LINKS`
  cannot add links, images, or plain web addresses of other sites to threads, replies, titles,
  the bio, or the signature. Links within the forum stay allowed, and so do links that are already
  in the edited text or in the same thread, for quotes. Set `base_url` in `app/config.php`, so the
  forum's own address does not depend on the `Host` header.
- **Two-factor authentication** (`app/forum/controllers/TwoFactorController.php`,
  `app/Classes/SignIn.php`, `app/migrations/009_two_factor.php`): time-based codes (RFC 6238)
  with ten single-use backup codes, set up at `/twofactor/setup`. The session is opened only
  after the code, for password, provider, and activation logins alike. Every code works once, and
  failed codes count towards the login limits. Turning it on or off and renewing backup codes need
  the password and a code. A rank can require it; its members then reach only the setup page.
  Staff can reset it for members they manage under Users, never for themselves. An administrator
  locked out with no one left to help can be let in by deleting their `bit_two_factor` row.
  Backup codes are stored as hashes, but the app keys must stay readable, so protect the database
  and its backups. Sessions that are already open stay valid when it is turned on.
- **POST-only logout** (`app/forum/pages/LogoutPage.php` and bundled themes/widgets):
  logout requires a POST request with a valid CSRF token. GET requests and invalid
  tokens leave the session intact.

## Verified controls

- Login uses session ID regeneration, CSRF token rotation, generic errors for
  invalid credentials, database-backed IP/account throttling, and activation
  checks before session creation. Administrators can turn off email activation; addresses
  are then accepted without proof of ownership.
- Activation/reset tokens are random 256-bit values stored only as SHA-256
  hashes with purpose binding and expiry; password reset and password changes through
  account settings invalidate all tokens.
- Admin page mutations validate the session CSRF token; admin API routes are
  allowlisted and require both admin panel access and the route permission.
- Uploads validate size, extension, MIME/content type, and safe destination
  paths; PHP/config file types are rejected in theme archives, and mod archives
  are restricted to trusted `MANAGING_MODS` administrators.
- OAuth flows use state and PKCE, HTTPS-only endpoints, explicit account
  linking, and provider-verified email checks before sign-up.

## Residual hardening recommendations

- Set `base_url` in `app/config.php` in production. Without it, absolute links
  fall back to the request `Host` header for compatibility with arbitrary
  virtual hosts.
- Consider a Content-Security-Policy tailored to the bundled theme and CDN
  icon stylesheet before public release.

## Automated coverage

`tests/security.php` covers email and username validation and canonical base URL
handling; `tests/installer_flow.php` exercises admin API permission/ban enforcement,
API hardening headers, limited-admin route protection, account-settings current-password
checks, password-change session/token invalidation, POST logout CSRF checks, and
forgot-password rate limiting on fresh MySQL and SQLite installs.
