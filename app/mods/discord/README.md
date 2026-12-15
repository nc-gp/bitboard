# Discord Login

A first-party BitBoard login provider mod.

## Features

- "Sign in with Discord" on the login and register pages.
- Sign-up with Discord when registration is open and Discord shares a verified email address.
- Connect and disconnect Discord from **Account settings → Connected accounts**.
- OAuth2 authorization code flow with PKCE (S256) and a single-use, 10-minute `state`.
- Works when the forum requires login (sign-in routes use the `login` route option).
- No extra tables: links live in the core `bit_login_links` table.

## Setup

1. Create an application at <https://discord.com/developers/applications>.
2. Under **OAuth2 → Redirects**, add `https://<your-forum>/mod/discord/callback`
   (or the URL you set as *Redirect URL* in the mod settings).
3. Enable the mod in **Admin → Mods**, open its settings, and enter the Client ID and Client
   Secret. The buttons appear once both are set.

Requested scopes: `identify email`.

## Account linking

- A Discord account that is already connected signs in to its forum account.
- An unknown Discord account creates a new forum account, unless sign-up is disabled in the mod
  settings, registration is closed, or Discord did not verify the email address.
- If the Discord email already belongs to a forum account, nothing is linked automatically: the
  member signs in with their password and connects Discord from account settings.
