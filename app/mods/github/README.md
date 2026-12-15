# GitHub Login

A first-party BitBoard login provider mod.

## Features

- "Sign in with GitHub" on the login and register pages.
- Sign-up with GitHub when registration is open and GitHub shares a verified email address.
- Connect and disconnect GitHub from **Account settings → Connected accounts**.
- OAuth2 authorization code flow with PKCE (S256) and a single-use, 10-minute `state`.
- Works when the forum requires login (sign-in routes use the `login` route option).
- Uses the shared core `OAuthLogin` flow.
- No extra tables: links live in the core `bit_login_links` table.

## Setup

1. In <https://github.com/settings/developers>, create a new **OAuth App**.
2. Set **Authorization callback URL** to `https://<your-forum>/mod/github/callback`.
3. Enable the mod in **Admin → Mods**, open its settings, and enter the Client ID and Client
   Secret. The buttons appear once both are set.

Requested scopes: `read:user user:email`. The account email is the verified primary address
from GitHub, even when the profile email is hidden.

## Account linking

- A GitHub account that is already connected signs in to its forum account.
- An unknown GitHub account creates a new forum account, unless sign-up is disabled in the mod
  settings, registration is closed, or GitHub did not verify the email address.
- If the GitHub email already belongs to a forum account, nothing is linked automatically: the
  member signs in with their password and connects GitHub from account settings.
