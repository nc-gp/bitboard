# BitBoard Themes

Themes live in `themes/<slug>/` and contain:

```text
theme.json                Name, description, version, author
templates/                Page, widget, and layout HTML
styles/                   CSS
images/                   Theme images (logo.webp for the default header/footer)
screenshot.webp           Admin preview image (optional)
```

## theme.json

```json
{
    "name": "My Theme",
    "desc": "A short description",
    "version": "1.0",
    "author": "Your name",
    "contact": "https://example.com"
}
```

If a template is missing from the active theme, BitBoard falls back to `themes/default/`. The admin
panel always uses the reserved `themes/_admin/` interface theme and never lists it as an installable
theme.

## Template placeholders

Global placeholders:

- `{server_url}` — application base URL
- `{theme_url}` — active theme asset URL
- `{admin_url}` — configured admin panel URL
- `{locale}` — current locale code
- `{csrf_token}` — session CSRF token
- `{t:key}` — translated string from `app/locales/`
- `{mod:<slug>.<name>}` — value exposed by an enabled mod
- `{head}` / `{header}` / `{footer}` / `{scripts}` — shared page regions

Page and widget templates use additional placeholders such as `{content}`, `{threads}`,
`{pagination}`, `{avatar}`, `{username}`, and `{error}`. Placeholders that do not apply to the
current state are usually empty. Values are escaped by default when inserted through
`AddEscapedEntry()`; HTML fragments use `AddEntry()` intentionally.

Logout actions are POST forms with a `csrf_token` field in the bundled header, footer,
admin, banned, and offline templates. Custom themes that override those templates must keep
the POST form and CSRF token; GET `logout` requests no longer end the session.

Mod variables are namespaced by the mod folder slug, for example `{mod:chat.widget}`. Their output
is trusted mod HTML, and unknown placeholders are left untouched. See
[docs/MODS.md](MODS.md) for the mod-side API.

## Logo and banner

`images/logo.webp`, `images/bg.webp`, and `images/bb.webp` (the footer logo) are the defaults of a
theme. Administrators can replace them
under Settings > Appearance; the files are stored in `assets/images/branding/`. A theme with its
own `header/header.html` must use `{logo}` (the image from `header/logo.html`, empty when the logo is
turned off) and put `{banner_style}` inside the tag of the banner element, otherwise these settings do
not work. `{logo_url}` still gives the address of the logo, but ignores that it is turned off.
`{header_class}` inside the `<header>` tag adds the class `is-bare` when both the logo and the banner
are turned off, so that the theme can remove the empty space. In `footer/footer.html`, `{logo}` is the linked image
from `footer/logo.html`.

## Accent color

The accent of a theme is a set of CSS variables, defined in `styles/global.css` of the default theme:

| Variable | Use |
| --- | --- |
| `--primary`, `--primary-hover` | Background of buttons and highlights |
| `--primary-inverse` | Text and icons on that background |
| `--primary-focus`, `--focus-ring` | Focus outlines |
| `--primary-text`, `--link-color` | Accent-colored text, icons, and links on the page background |
| `--primary-deep`, `--primary-deepest` | Dark ends of gradients |

Administrators can choose another accent under Settings > Appearance. BitBoard then works out all of
these for the light and the dark scheme and adds them after the styles of the theme. Use the variables
instead of fixed colors, and never `--primary` for text, so that a theme stays readable with any accent.

## Template variable reference

Generated from the bundled default theme. Translation placeholders (`{t:...}`), `{mod:...}`,
`{locale}` and shared URL variables are omitted here.

| Template | Variables |
| --- | --- |
| `403/403.html` | `{state}` |
| `404/404.html` | `{state}` |
| `500/500.html` | `{state}` |
| `attachment/item.html` | `{icon}`, `{name}`, `{size}`, `{url}` |
| `attachment/list.html` | `{items}` |
| `attachment/manage_item.html` | `{id}`, `{name}`, `{size}` |
| `attachment/manage_list.html` | `{items}` |
| `attachment/upload_field.html` | `{accept}`, `{id}` |
| `banned/banned.html` | `{expiry}`, `{issuer}`, `{logout_url}`, `{reason}` |
| `edit/delete_form.html` | `{cancel_url}`, `{confirm}`, `{delete_label}`, `{id}`, `{type}` |
| `edit/denied.html` | `{back_url}`, `{message}` |
| `edit/edit.html` | `{delete_form}`, `{edit_form}`, `{heading}`, `{history}`, `{subheading}` |
| `edit/form.html` | `{attachments_field}`, `{cancel_url}`, `{content}`, `{draft_key}`, `{editor_toolbar}`, `{existing_attachments}`, `{id}`, `{prefix_field}`, `{title_field}`, `{type}` |
| `edit/history.html` | `{items}` |
| `edit/history_item.html` | `{content}`, `{date}`, `{title}`, `{username}` |
| `edit/prefix_field.html` | `{options}` |
| `footer/footer.html` | `{language}`, `{logo}` |
| `footer/js_i18n.html` | `{json}` |
| `footer/logo.html` | `{forum_name}`, `{logo_url}` |
| `footer/language.html` | `{items}` |
| `footer/language_item.html` | `{active_class}`, `{aria_current}`, `{code}`, `{label}`, `{url}` |
| `forgot/forgot.html` | `{login_url}` |
| `forum/forum.html` | `{new_thread_button}`, `{pagination}`, `{subforums}`, `{threads}`, `{viewing}`, `{watch_button}` |
| `forum/new_thread_button.html` | `{new_thread_url}` |
| `forum/subforum/subforum.html` | `{id}`, `{post_count}`, `{subforum_desc}`, `{subforum_lastpost}`, `{subforum_title}`, `{thread_count}` |
| `forum/subforum/subforum_lastpost.html` | `{avatar}`, `{post_date}`, `{user_id}`, `{username}` |
| `forum/thread/thread.html` | `{closed_prefix}`, `{custom_prefix}`, `{pinned_prefix}`, `{thread_author_id}`, `{thread_author_username}`, `{thread_date}`, `{thread_lastpost}`, `{thread_replies}`, `{thread_title}`, `{thread_url}`, `{unread_link}` |
| `forum/thread/thread_lastpost.html` | `{avatar}`, `{last_post_url}`, `{post_date}`, `{user_id}`, `{username}` |
| `forum/thread/thread_unread.html` | `{url}` |
| `forum/watch_button.html` | `{action}`, `{forum_id}`, `{icon}`, `{label}`, `{page}`, `{state_class}`, `{subforum_id}` |
| `head/head.html` | `{forum_name}` |
| `header/header.html` | `{banner_style}`, `{forum_name}`, `{header_class}`, `{login_register}`, `{logo}`, `{logo_url}`, `{menu}`, `{offline_notice}`, `{preview_notice}`, `{user}` |
| `header/logo.html` | `{forum_name}`, `{logo_url}` |
| `header/nav/login_register.html` | `{register_link}` |
| `header/nav/notifications.html` | `{badge_count}`, `{badge_hidden}`, `{label}` |
| `header/nav/user.html` | `{avatar}`, `{notification_bell}`, `{user_menu}`, `{username}` |
| `header/nav/user_menu.html` | `{reports_option}`, `{user_options}` |
| `header/offline_notice.html` | `{message}` |
| `header/preview_notice.html` | `{exit_url}`, `{theme}` |
| `index/forum/category.html` | `{category_description}`, `{category_icon}`, `{category_title}`, `{forums}` |
| `index/forum/forum.html` | `{forum_description}`, `{forum_icon}`, `{forum_id}`, `{forum_lastpost}`, `{forum_posts}`, `{forum_threads}`, `{forum_title}`, `{subforums}` |
| `index/forum/forum_lastpost.html` | `{avatar}`, `{post_date}`, `{thread_title}`, `{thread_url}`, `{user_id}`, `{username}` |
| `index/forum/subforum.html` | `{subforum_id}`, `{subforum_title}` |
| `index/index.html` | `{categories}`, `{index_top}`, `{online}`, `{stats}` |
| `index/online.html` | `{online_count}`, `{online_users}` |
| `index/online_user.html` | `{avatar}`, `{id}`, `{username}` |
| `index/stats.html` | `{lastRegistered}`, `{totalPosts}`, `{totalThreads}`, `{totalUsers}` |
| `index/stats/last_registered.html` | `{avatar}`, `{id}`, `{regdate}`, `{username}` |
| `login/login.html` | `{forgot_url}`, `{login_providers}`, `{login_title}`, `{register_prompt}` |
| `login/register_prompt.html` | `{register_url}` |
| `members/member.html` | `{avatar}`, `{id}`, `{lastseen}`, `{online_class}`, `{online_label}`, `{posts}`, `{rank}`, `{regdate}`, `{reputation}`, `{threads}`, `{username}` |
| `members/members.html` | `{members}`, `{pagination}`, `{search}`, `{sort_options}` |
| `move/move.html` | `{cancel_url}`, `{destinations}`, `{heading}`, `{subheading}`, `{thread_id}` |
| `notify/main.html` | `{duration}`, `{notify_msg}`, `{rgb}` |
| `offline/action.html` | `{icon}`, `{label}`, `{url}` |
| `offline/logout.html` | `{label}`, `{url}` |
| `offline/main.html` | `{forum_name}`, `{offline_action}`, `{reason}` |
| `online/online.html` | `{pagination}`, `{summary}`, `{users}` |
| `online/user.html` | `{avatar}`, `{id}`, `{last_seen}`, `{rank}`, `{username}` |
| `pagination/end_dots.html` | `{page}`, `{pagination_query}`, `{pagination_url}` |
| `pagination/next_button.html` | `{page}`, `{pagination_query}`, `{pagination_url}` |
| `pagination/page_current.html` | `{page}` |
| `pagination/page_m1.html` | `{page}`, `{pagination_query}`, `{pagination_url}` |
| `pagination/page_m2.html` | `{page}`, `{pagination_query}`, `{pagination_url}` |
| `pagination/page_next.html` | `{page}`, `{pagination_query}`, `{pagination_url}` |
| `pagination/pagination.html` | `{current_page}`, `{end_dots}`, `{next_button}`, `{page_next_m1}`, `{page_next_m2}`, `{page_prev_m1}`, `{page_prev_m2}`, `{prev_button}`, `{start_dots}` |
| `pagination/prev_button.html` | `{page}`, `{pagination_query}`, `{pagination_url}` |
| `pagination/start_dots.html` | `{pagination_query}`, `{pagination_url}` |
| `post/denied.html` | `{back_url}`, `{message}` |
| `post/error.html` | `{message}` |
| `post/post.html` | `{attachments_field}`, `{cancel_url}`, `{content}`, `{context_fields}`, `{draft_key}`, `{editor_toolbar}`, `{heading}`, `{prefix_field}`, `{subheading}`, `{submit_label}`, `{title_field}` |
| `post/prefix_field.html` | `{options}` |
| `post/title_field.html` | `{thread_title}` |
| `prefixes/main.html` | `{prefix_class}`, `{prefix_name}` |
| `profile/bio.html` | `{bio}` |
| `profile/list.html` | `{icon}`, `{items}`, `{pagination}`, `{title}` |
| `profile/overview.html` | `{user_posts}`, `{user_threads}` |
| `profile/post.html` | `{location}`, `{post_date}`, `{post_excerpt}`, `{post_url}`, `{thread_title}` |
| `profile/profile.html` | `{activity}`, `{bio_block}`, `{joined}`, `{last_seen}`, `{layout_class}`, `{online_class}`, `{online_label}`, `{post_count}`, `{profile_url}`, `{tabs}`, `{thread_count}`, `{user_avatar}`, `{user_name}`, `{user_rank}`, `{user_reputation}` |
| `profile/thread.html` | `{location}`, `{post_count}`, `{thread_date}`, `{thread_title}`, `{thread_url}` |
| `reaction/button.html` | `{active_class}`, `{count}`, `{icon}`, `{label}`, `{pressed}`, `{reaction}` |
| `reaction/form.html` | `{id}`, `{options}`, `{page}`, `{type}` |
| `reaction/option.html` | `{active_class}`, `{count}`, `{icon}`, `{label}`, `{pressed}`, `{reaction}` |
| `reaction/picker.html` | `{count}`, `{form}`, `{trigger_class}`, `{trigger_icon}` |
| `reaction/static.html` | `{breakdown}`, `{count}` |
| `register/closed.html` | `{login_url}`, `{message}` |
| `register/register.html` | `{form_nonce}`, `{login_providers}`, `{register_title}`, `{terms_text}` |
| `report/form.html` | `{cancel_url}`, `{details}`, `{id}`, `{page}`, `{reason_options}`, `{type}` |
| `report/notice.html` | `{back_label}`, `{back_url}`, `{icon}`, `{message}`, `{title}` |
| `report/report.html` | `{content}`, `{heading}`, `{subheading}` |
| `reports/actions.html` | `{page}`, `{report_id}`, `{status_filter}` |
| `reports/report.html` | `{actions}`, `{created}`, `{details}`, `{note}`, `{reason}`, `{reporter}`, `{resolution}`, `{status_class}`, `{status_label}`, `{target_excerpt}`, `{target_title}`, `{target_type}`, `{target_url}` |
| `reports/reports.html` | `{pagination}`, `{reports}`, `{summary}`, `{tabs}` |
| `reset/reset.html` | `{action_url}`, `{reset_intro}`, `{token}` |
| `search/result.html` | `{author}`, `{date}`, `{excerpt}`, `{icon}`, `{location}`, `{title}`, `{type_label}`, `{url}` |
| `search/search.html` | `{author}`, `{date_options}`, `{forum_options}`, `{pagination}`, `{prefix_options}`, `{query}`, `{results}`, `{sort_options}`, `{summary}` |
| `settings/avatar_upload.html` | `{accept}`, `{hint}` |
| `settings/language_option.html` | `{checked}`, `{label}`, `{value}` |
| `settings/settings.html` | `{avatar}`, `{avatar_remove}`, `{avatar_upload_controls}`, `{bio}`, `{connected_accounts}`, `{email}`, `{language_options}`, `{notify_mentions_checked}`, `{notify_reactions_checked}`, `{notify_replies_checked}`, `{signature}`, `{timezone_options}`, `{username}` |
| `settings/timezone_option.html` | `{label}`, `{selected}`, `{value}` |
| `state/state.html` | `{class}`, `{icon}`, `{message}`, `{role}`, `{title}` |
| `subforum/subforum.html` | `{new_thread_button}`, `{pagination}`, `{threads}`, `{viewing}`, `{watch_button}` |
| `subforum/thread/thread.html` | `{closed_prefix}`, `{custom_prefix}`, `{pinned_prefix}`, `{thread_author_id}`, `{thread_author_username}`, `{thread_date}`, `{thread_lastpost}`, `{thread_replies}`, `{thread_title}`, `{thread_url}`, `{unread_link}` |
| `subforum/thread/thread_lastpost.html` | `{avatar}`, `{last_post_url}`, `{post_date}`, `{user_id}`, `{username}` |
| `thread/edit_link.html` | `{edit_url}`, `{icon}`, `{label}` |
| `thread/fast_reply.html` | `{attachments_field}`, `{draft_key}`, `{editor_toolbar}`, `{hint}`, `{return_page}`, `{thread_id}` |
| `thread/moderation.html` | `{actions}`, `{status}` |
| `thread/moderation_action.html` | `{action}`, `{icon}`, `{label}`, `{page}`, `{thread_id}` |
| `thread/post.html` | `{post_attachments}`, `{post_content}`, `{post_edit}`, `{post_edited}`, `{post_id}`, `{post_like}`, `{post_quote}`, `{post_report}`, `{post_signature}`, `{post_timestamp}`, `{user_avatar}`, `{user_id}`, `{user_name}`, `{user_rank}`, `{user_stats}` |
| `thread/post_signature.html` | `{signature}` |
| `thread/quote_controls.html` | `{quote_key}`, `{quote_text}`, `{quote_url}` |
| `thread/report_link.html` | `{url}` |
| `thread/subscribe.html` | `{action}`, `{icon}`, `{label}`, `{page}`, `{state_class}`, `{thread_id}` |
| `thread/thread.html` | `{pagination}`, `{posts}`, `{reply_area}`, `{thread}`, `{thread_id}`, `{viewing}` |
| `thread/thread_content.html` | `{thread_attachments}`, `{thread_content}`, `{thread_edit}`, `{thread_edited}`, `{thread_like}`, `{thread_moderation}`, `{thread_prefix}`, `{thread_quote}`, `{thread_report}`, `{thread_subscribe}`, `{thread_timestamp}`, `{thread_title}`, `{user_avatar}`, `{user_id}`, `{user_name}`, `{user_rank}`, `{user_stats}` |
| `thread/thread_user_stats.html` | `{user_postcount}`, `{user_reputation}` |
| `viewing/viewing.html` | `{viewing_label}`, `{viewing_more}`, `{viewing_users}` |
| `viewing/viewing_user.html` | `{avatar}`, `{id}`, `{username}`, `{username_plain}` |

`{login_providers}` (login and register pages) and `{connected_accounts}` (account settings) hold the
external login buttons and the "Connected accounts" card. They are empty when no login provider mod
is enabled. Themes that override these templates should keep them.
