# Google Login

A first-party BitBoard login provider mod.

## Features

- "Sign in with Google" on the login and register pages.
- Sign-up with Google when registration is open and Google shares a verified email address.
- Connect and disconnect Google from **Account settings → Connected accounts**.
- OAuth2 authorization code flow with PKCE (S256) and a single-use, 10-minute `state`.
- Works when the forum requires login (sign-in routes use the `login` route option).
- Uses the shared core `OAuthLogin` flow.
- No extra tables: links live in the core `bit_login_links` table.

## Setup

1. In <https://console.cloud.google.com/>, open **APIs & Services → OAuth consent screen** and
   configure it (scopes: `openid`, `email`, `profile`).
2. Under **Credentials**, create an **OAuth client ID** of type *Web application* and add
   `https://<your-forum>/mod/google/callback` to **Authorized redirect URIs**.
3. Enable the mod in **Admin → Mods**, open its settings, and enter the Client ID and Client
   Secret. The buttons appear once both are set.

Requested scopes: `openid email profile`. Google requires a public domain or `localhost` in
redirect URIs.

## Account linking

- A Google account that is already connected signs in to its forum account.
- An unknown Google account creates a new forum account, unless sign-up is disabled in the mod
  settings, registration is closed, or Google did not verify the email address.
- If the Google email already belongs to a forum account, nothing is linked automatically: the
  member signs in with their password and connects Google from account settings.
