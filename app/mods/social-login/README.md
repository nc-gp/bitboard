# Social Login

A first-party BitBoard mod: sign in with Discord, Google, and GitHub.

## Features

- "Sign in with …" buttons on the login and register pages for every configured provider.
- Sign-up when registration is open and the provider shares a verified email address.
- Imports the provider's avatar during sign-up when the forum allows avatar uploads.
- Connect and disconnect providers from **Account settings → Connected accounts**.
- OAuth2 authorization code flow with PKCE (S256) and a single-use, 10-minute `state`.
- Works when the forum requires login (sign-in routes use the `login` route option).
- No extra tables: links live in the core `bit_login_links` table.

## Setup

Enable the mod in **Admin → Mods** and open its settings. Each provider has its own Client ID,
Client secret, optional Redirect URL, and sign-up switch. A provider appears only once its Client
ID and secret are both set, so you can configure one, two, or all three.

### Discord

1. Create an application at <https://discord.com/developers/applications>.
2. Under **OAuth2 → Redirects**, add `https://<your-forum>/mod/social-login/discord/callback`.
3. Copy the Client ID and Client Secret from the **OAuth2** page into the mod settings.

Requested scopes: `identify email`.

### Google

1. In <https://console.cloud.google.com/>, open **APIs & Services → OAuth consent screen** and
   configure it (scopes: `openid`, `email`, `profile`).
2. Under **Credentials**, create an **OAuth client ID** of type *Web application* and add
   `https://<your-forum>/mod/social-login/google/callback` to **Authorized redirect URIs**.
3. Copy the Client ID and Client secret into the mod settings.

Requested scopes: `openid email profile`. Google requires a public domain or `localhost` in
redirect URIs.

### GitHub

1. In <https://github.com/settings/developers>, create a new **OAuth App**.
2. Set **Authorization callback URL** to `https://<your-forum>/mod/social-login/github/callback`.
3. Copy the Client ID and a generated Client secret into the mod settings.

Requested scopes: `read:user user:email`. The account email is the verified primary address from
GitHub, even when the profile email is hidden.

## Account linking

- An external account that is already connected signs in to its forum account.
- An unknown external account creates a new forum account, unless sign-up is disabled for that
  provider, registration is closed, or the provider did not verify the email address.
- If the provider's email already belongs to a forum account, nothing is linked automatically: the
  member signs in with their password and connects the provider from account settings.

## Adding a provider

Add a file to `providers/` that returns an `OAuthLogin` definition (see `docs/MODS.md`), add its
ID to the list in `Mod.php`, and add its four settings (`<id>_client_id`, `<id>_client_secret`,
`<id>_redirect_uri`, `<id>_allow_signup`) to `mod.json`.
