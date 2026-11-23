# Live Chat

A first-party BitBoard chat mod.

## Features

- Live AJAX chat for signed-in members on the index page, above the forum list.
- Guests see a register/login prompt instead of the chat form.
- Recent messages with avatars, ranks, and relative timestamps.
- Members can delete their own messages; staff can delete any message.
- Configurable refresh interval, message length, loaded message count, flood interval, and
  retention limit.
- Admin moderation page at `/<admin>/ext/chat/` with per-message deletion.
- Uses the reserved `bit_mod_chat_messages` table and leaves core tables untouched.
- Prunes old messages automatically so the table stays bounded.

## Installation

1. Copy or install this folder as `app/mods/chat/`.
2. Open **Admin → Mods**, enable **Live Chat**, and save settings.
3. The chat appears on the index page for signed-in members.

The default theme uses the `index.top` filter, so no theme changes are required. Themes can
also place `{mod:chat.widget}` directly. The widget is rendered above the forum list.

## Endpoints

- `GET /mod/chat/messages`
- `POST /mod/chat/post`
- `POST /mod/chat/delete`

All endpoints require a signed-in member. Posting and deleting require a CSRF token.

## Permissions

- Members: post messages and delete their own.
- Staff with `DELETING_POSTS` or `ADMIN_PANEL_ACCESS`: delete any message.
- Staff with `MANAGING_MODS`: open the chat moderation page.
