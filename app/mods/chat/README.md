# Live Chat

A first-party BitBoard chat mod.

## Features

- Live AJAX chat for signed-in members on the index page, above the forum list.
- Guests see a read-only message list with register/login prompts.
- Rank-formatted usernames, avatars, and relative timestamps.
- Theme-matched bubble layout with own-message alignment, rank badges, and a collapsible room header.
- Online count and avatar stack.
- Lightweight typing indicator and emoji picker.
- `@username` mentions create normal forum notifications.
- Members can delete their own messages; staff can delete any message.
- Configurable heading, refresh interval, message length, loaded message count, flood interval,
  and retention limit.
- Admin moderation page at `/<admin>/ext/chat/` with search, pagination, per-message deletion,
  and clear-all.
- Uses the reserved `bit_mod_chat_messages` and `bit_mod_chat_typing` tables and leaves core
  tables untouched.
- Prunes old messages automatically so the table stays bounded.

## Installation

1. Copy or install this folder as `app/mods/chat/`.
2. Open **Admin → Mods**, enable **Live Chat**, and save settings.
3. The chat appears above the forum list. Guests see a read-only list with a register prompt.

The default theme uses the `index.top` filter, so no theme changes are required. Themes can
also place `{mod:chat.widget}` directly. The widget is rendered above the forum list.

## Endpoints

- `GET /mod/chat/messages`
- `POST /mod/chat/post`
- `POST /mod/chat/typing`
- `POST /mod/chat/delete`

All endpoints require a signed-in member. Posting and deleting require a CSRF token.

## Permissions

- Members: post messages and delete their own.
- Staff with `DELETING_POSTS` or `ADMIN_PANEL_ACCESS`: delete any message.
- Staff with `MANAGING_MODS`: open the chat moderation page.
