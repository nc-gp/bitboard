<?php

declare(strict_types=1);

use App\Classes\AvatarUtils;
use App\Classes\Database;
use App\Classes\Mods\ModContext;
use App\Classes\Permissions;
use App\Classes\RelativeTime;
use App\Classes\Request;
use App\Classes\Template;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Classes\SessionManager;
use App\Classes\UsernameUtils;

use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\MentionController;
use App\Forum\Controllers\NotificationController;

return static function (ModContext $mod): void {
    $table = 'bit_mod_chat_messages';
    $typingTable = 'bit_mod_chat_typing';
    $templates = $mod->path('templates') . '/';

    $settingInt = static function (string $key, int $default, int $min, int $max) use ($mod): int {
        return max($min, min($max, (int) $mod->setting($key, $default)));
    };

    $canModerate = static function (): bool {
        return SessionManager::HasPermission(Permissions::DELETING_POSTS)
            || SessionManager::HasPermission(Permissions::ADMIN_PANEL_ACCESS);
    };

    $onlineText = static function () use ($mod): string {
        return Translator::Get('chat.online', [
            'count' => AccountController::CountOnline($mod->database()),
        ]);
    };

    $initials = static function (string $username): string {
        $username = trim($username);

        if ($username === '')
            return '?';

        $parts = preg_split('/[\s._-]+/', $username) ?: [];

        if (count($parts) >= 2 && $parts[0] !== '' && $parts[1] !== '')
            return mb_strtoupper(mb_substr($parts[0], 0, 1) . mb_substr($parts[1], 0, 1));

        return mb_strtoupper(mb_substr($username, 0, 2));
    };

    $avatarVariant = static fn (int $userId): int => abs($userId) % 5;

    $rankClass = static function (string $rank): string {
        $rank = strtolower($rank);

        if (str_contains($rank, 'admin'))
            return 'is-admin';

        if (str_contains($rank, 'mod'))
            return 'is-mod';

        return '';
    };

    $onlineUsers = static function () use ($mod, $initials, $avatarVariant): array {
        $users = [];

        foreach (AccountController::GetOnline($mod->database(), 0, 3) as $row)
        {
            $userId = (int) ($row['id'] ?? 0);
            $username = trim((string) ($row['username'] ?? ''));

            if ($username === '')
                continue;

            $users[] = [
                'username' => $username,
                'initials' => $initials($username),
                'variant' => $avatarVariant($userId),
            ];
        }

        return $users;
    };

    $typingText = static function (int $viewerId) use ($mod, $typingTable): string {
        if ($viewerId <= 0)
            return '';

        $rows = $mod->database()->Query(
            'SELECT a.username
                FROM ' . $typingTable . ' AS t
                JOIN bit_accounts AS a ON a.id = t.user_id
                WHERE t.user_id <> ?
                    AND t.updated_at >= (NOW() - INTERVAL 8 SECOND)
                ORDER BY a.username ASC
                LIMIT 5',
            $viewerId
        )->FetchAll();

        $names = [];

        foreach ($rows as $row)
        {
            $name = trim((string) ($row['username'] ?? ''));

            if ($name !== '')
                $names[] = $name;
        }

        if ($names === [])
            return '';

        if (count($names) === 1)
            return Translator::Get('chat.typing_one', ['name' => $names[0]]);

        return Translator::Get('chat.typing_many', ['names' => implode(', ', $names)]);
    };

    $fetch = static function (int $limit) use ($mod, $table): array {
        return array_reverse($mod->database()->Query(
            'SELECT m.id, m.user_id, m.message, m.created_at,
                    a.username, a.avatar, r.rank_name, r.rank_format
                FROM ' . $table . ' AS m
                JOIN bit_accounts AS a ON a.id = m.user_id
                LEFT JOIN bit_ranks AS r ON r.id = a.rank_id
                ORDER BY m.id DESC
                LIMIT ' . $limit
        )->FetchAll());
    };

    $adminCount = static function (string $search) use ($mod, $table): int {
        if ($search === '')
            $row = $mod->database()->Query('SELECT COUNT(*) AS total FROM ' . $table)->FetchArray();
        else
            $row = $mod->database()->Query(
                'SELECT COUNT(*) AS total
                    FROM ' . $table . ' AS m
                    JOIN bit_accounts AS a ON a.id = m.user_id
                    WHERE m.message LIKE ? OR a.username LIKE ?',
                '%' . $search . '%',
                '%' . $search . '%'
            )->FetchArray();

        return (int) ($row['total'] ?? 0);
    };

    $adminFetch = static function (int $limit, int $offset, string $search) use ($mod, $table): array {
        $sql = 'SELECT m.id, m.user_id, m.message, m.created_at,
                    a.username, a.avatar, r.rank_name, r.rank_format
                FROM ' . $table . ' AS m
                JOIN bit_accounts AS a ON a.id = m.user_id
                LEFT JOIN bit_ranks AS r ON r.id = a.rank_id';

        if ($search !== '')
            $sql .= ' WHERE m.message LIKE ? OR a.username LIKE ?';

        $sql .= ' ORDER BY m.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;

        if ($search === '')
            return $mod->database()->Query($sql)->FetchAll();

        return $mod->database()->Query(
            $sql,
            '%' . $search . '%',
            '%' . $search . '%'
        )->FetchAll();
    };

    $format = static function (array $row) use ($canModerate, $initials, $avatarVariant, $rankClass): array {
        $userId = (int) ($row['user_id'] ?? 0);
        $username = (string) ($row['username'] ?? '');
        $rank = (string) ($row['rank_name'] ?? '');
        $isOwn = $userId === SessionManager::UserId();

        return [
            'id' => (int) ($row['id'] ?? 0),
            'user_id' => $userId,
            'username' => $username,
            'username_html' => UsernameUtils::Format((string) ($row['rank_format'] ?? ''), $username),
            'initials' => $initials($username),
            'avatar_variant' => $avatarVariant($userId),
            'is_own' => $isOwn,
            'rank' => $rank,
            'rank_class' => $rankClass($rank),
            'avatar' => AvatarUtils::GetPath((string) ($row['avatar'] ?? '')),
            'message' => (string) ($row['message'] ?? ''),
            'time' => RelativeTime::Format((string) ($row['created_at'] ?? '')),
            'can_delete' => $isOwn || $canModerate(),
        ];
    };

    $messageHtml = static function (array $row) use ($mod, $templates, $canModerate, $initials, $avatarVariant, $rankClass): string {
        $userId = (int) ($row['user_id'] ?? 0);
        $username = (string) ($row['username'] ?? '');
        $rank = (string) ($row['rank_name'] ?? '');
        $isOwn = $userId === SessionManager::UserId();
        $canDelete = $isOwn || $canModerate();

        $item = new Template($templates, 'chat/message', true);
        $item->AddEscapedEntry('{id}', (int) ($row['id'] ?? 0));
        $item->AddEscapedEntry('{user_id}', $userId);
        $item->AddEscapedEntry('{username}', $username);
        $item->AddEntry('{display_html}', $isOwn
            ? Template::Escape(Translator::Get('chat.you'))
            : UsernameUtils::Format((string) ($row['rank_format'] ?? ''), $username));
        $item->AddEscapedEntry('{initials}', $initials($username));
        $item->AddEscapedEntry('{avatar_variant}', $avatarVariant($userId));
        $item->AddEscapedEntry('{rank}', $rank);
        $item->AddEscapedEntry('{rank_class}', $rankClass($rank));
        $item->AddEntry('{rank_hidden}', $isOwn ? ' hidden' : '');
        $item->AddEscapedEntry('{time}', RelativeTime::Format((string) ($row['created_at'] ?? '')));
        $item->AddEscapedEntry('{message}', (string) ($row['message'] ?? ''));
        $item->AddEntry('{own_class}', $isOwn ? ' is-own' : '');
        $item->AddEntry('{delete_hidden}', $canDelete ? '' : ' hidden');
        $item->Replace();

        return $item->template;
    };

    $widget = static function () use ($mod, $templates, $fetch, $settingInt, $messageHtml, $onlineText, $onlineUsers): string {
        if (!(bool) $mod->setting('enabled', true))
            return '';

        $limit = $settingInt('message_limit', 30, 5, 100);
        $rows = $fetch($limit);
        $messages = '';
        $online = $onlineText();
        $onlineAvatars = '';
        $title = trim((string) $mod->setting('title', ''));
        $hasOlderMessages = false;
        $today = date('Y-m-d');

        if ($title === '')
            $title = Translator::Get('chat.title');

        foreach ($rows as $row)
        {
            $messages .= $messageHtml($row);

            if (substr((string) ($row['created_at'] ?? ''), 0, 10) !== $today)
                $hasOlderMessages = true;
        }

        $dateLabel = $hasOlderMessages ? Translator::Get('chat.recent') : Translator::Get('chat.today');

        foreach ($onlineUsers() as $user)
        {
            $avatar = new Template($templates, 'chat/online_avatar', true);
            $avatar->AddEscapedEntry('{username}', $user['username']);
            $avatar->AddEscapedEntry('{initials}', $user['initials']);
            $avatar->AddEscapedEntry('{variant}', $user['variant']);
            $avatar->Replace();

            $onlineAvatars .= $avatar->template;
        }

        if (!SessionManager::IsLogged())
        {
            $guest = new Template($templates, 'chat/guest', true);
            $guest->AddEscapedEntry('{title}', $title);
            $guest->AddEscapedEntry('{count}', count($rows));
            $guest->AddEscapedEntry('{online}', $online);
            $guest->AddEscapedEntry('{date_label}', $dateLabel);
            $guest->AddEntry('{online_avatars}', $onlineAvatars);
            $guest->AddEscapedEntry('{empty}', Translator::Get('chat.empty'));
            $guest->AddEscapedEntry('{asset_css}', $mod->asset('chat.css'));
            $guest->AddEscapedEntry('{prompt}', Translator::Get('chat.guest_prompt'));
            $guest->AddEscapedEntry('{login_url}', UrlManager::GetPath() . 'login');
            $guest->AddEscapedEntry('{register_url}', UrlManager::GetPath() . 'register');
            $guest->AddEscapedEntry('{login}', Translator::Get('chat.guest_login'));
            $guest->AddEscapedEntry('{register}', Translator::Get('chat.guest_register'));
            $guest->AddEntry('{messages}', $messages);
            $guest->AddEntry('{empty_hidden}', $messages === '' ? '' : ' hidden');
            $guest->Replace();

            return $guest->template;
        }

        $view = new Template($templates, 'chat/widget', true);
        $view->AddEscapedEntry('{title}', $title);
        $view->AddEscapedEntry('{placeholder}', Translator::Get('chat.placeholder'));
        $view->AddEscapedEntry('{send}', Translator::Get('chat.send'));
        $view->AddEscapedEntry('{you}', Translator::Get('chat.you'));
        $view->AddEscapedEntry('{date_label}', $dateLabel);
        $view->AddEntry('{online_avatars}', $onlineAvatars);
        $view->AddEscapedEntry('{empty}', Translator::Get('chat.empty'));
        $view->AddEscapedEntry('{error}', Translator::Get('chat.error'));
        $view->AddEscapedEntry('{network_error}', Translator::Get('chat.network_error'));
        $view->AddEscapedEntry('{too_long}', Translator::Get('chat.too_long'));
        $view->AddEscapedEntry('{empty_message}', Translator::Get('chat.empty_message'));
        $view->AddEscapedEntry('{delete_confirm}', Translator::Get('chat.delete_confirm'));
        $view->AddEscapedEntry('{delete_failed}', Translator::Get('chat.delete_failed'));
        $view->AddEscapedEntry('{login_url}', UrlManager::GetPath() . 'login');
        $view->AddEscapedEntry('{messages_url}', $mod->url('messages'));
        $view->AddEscapedEntry('{post_url}', $mod->url('post'));
        $view->AddEscapedEntry('{delete_url}', $mod->url('delete'));
        $view->AddEscapedEntry('{csrf_token}', $mod->csrf());
        $view->AddEscapedEntry('{refresh_interval}', $settingInt('refresh_interval', 10, 5, 60));
        $view->AddEscapedEntry('{max_length}', $settingInt('max_length', 500, 1, 1000));
        $view->AddEscapedEntry('{asset_css}', $mod->asset('chat.css'));
        $view->AddEscapedEntry('{asset_js}', $mod->asset('chat.js'));
        $view->AddEscapedEntry('{online}', $online);
        $view->AddEscapedEntry('{typing_url}', $mod->url('typing'));
        $view->AddEscapedEntry('{count}', count($rows));
        $view->AddEntry('{messages}', $messages);
        $view->AddEntry('{empty_hidden}', $messages === '' ? '' : ' hidden');
        $view->Replace();

        return $view->template;
    };

    $mod->migration(1, static function (Database $db) use ($table): void {
        $db->Query('CREATE TABLE IF NOT EXISTS ' . $table . ' (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            message VARCHAR(1000) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY chat_created (created_at),
            KEY chat_user (user_id),
            CONSTRAINT fk_chat_user FOREIGN KEY (user_id) REFERENCES bit_accounts (id) ON DELETE CASCADE
        )');
    });

    $mod->migration(2, static function (Database $db) use ($typingTable): void {
        $db->Query('CREATE TABLE IF NOT EXISTS ' . $typingTable . ' (
            user_id INT UNSIGNED PRIMARY KEY,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_chat_typing_user FOREIGN KEY (user_id) REFERENCES bit_accounts (id) ON DELETE CASCADE
        )');
    });

    $mod->route('messages', static function (array $context) use ($mod, $fetch, $format, $settingInt, $onlineText, $onlineUsers, $typingText): ?array {
        if (!(bool) $mod->setting('enabled', true))
        {
            $mod->json(['error' => 'disabled', 'message' => Translator::Get('chat.disabled')], 403);
            return null;
        }

        $userId = SessionManager::UserId();
        $messages = array_map($format, $fetch($settingInt('message_limit', 30, 5, 100)));

        return [
            'ok' => true,
            'messages' => $messages,
            'online' => $onlineText(),
            'online_users' => $onlineUsers(),
            'typing' => $typingText($userId),
        ];
    }, ['auth' => true, 'methods' => ['GET'], 'json' => true]);

    $mod->route('typing', static function (array $context) use ($mod, $typingTable): array {
        $userId = SessionManager::UserId();

        if ($userId > 0 && (bool) $mod->setting('enabled', true))
        {
            $mod->database()->Query(
                'INSERT INTO ' . $typingTable . ' (user_id, updated_at) VALUES (?, NOW())
                    ON DUPLICATE KEY UPDATE updated_at = NOW()',
                $userId
            );

            $mod->database()->Query(
                'DELETE FROM ' . $typingTable . ' WHERE updated_at < (NOW() - INTERVAL 1 MINUTE)'
            );
        }

        return ['ok' => true];
    }, ['auth' => true, 'methods' => ['POST'], 'csrf' => true, 'json' => true]);

    $mod->route('post', static function (array $context) use ($mod, $table, $format, $settingInt): ?array {
        if (!(bool) $mod->setting('enabled', true))
        {
            $mod->json(['error' => 'disabled', 'message' => Translator::Get('chat.disabled')], 403);
            return null;
        }

        $userId = SessionManager::UserId();
        $message = trim((string) Request::Post('message'));
        $maxLength = $settingInt('max_length', 500, 1, 1000);

        if ($message === '')
        {
            $mod->json(['error' => 'empty', 'message' => Translator::Get('chat.empty_message')], 422);
            return null;
        }

        if (mb_strlen($message) > $maxLength)
        {
            $mod->json(['error' => 'too_long', 'message' => Translator::Get('chat.too_long')], 422);
            return null;
        }

        $flood = $settingInt('flood_seconds', 2, 0, 60);

        if ($flood > 0)
        {
            $last = $mod->database()->Query(
                'SELECT UNIX_TIMESTAMP(created_at) AS sent FROM ' . $table . ' WHERE user_id = ? ORDER BY id DESC LIMIT 1',
                $userId
            )->FetchArray();

            if (!empty($last) && time() - (int) $last['sent'] < $flood)
            {
                $mod->json(['error' => 'too_fast', 'message' => Translator::Get('chat.too_fast')], 429);
                return null;
            }
        }

        $mod->database()->Query(
            'INSERT INTO ' . $table . ' (user_id, message) VALUES (?, ?)',
            $userId,
            $message
        );

        $id = (int) $mod->database()->LastInsertID();
        $keep = $settingInt('keep_messages', 500, 50, 5000);

        $mod->database()->Query(
            'DELETE FROM ' . $table . ' WHERE id NOT IN (
                SELECT id FROM (
                    SELECT id FROM ' . $table . ' ORDER BY id DESC LIMIT ' . $keep . '
                ) AS keep_rows
            )'
        );

        $row = $mod->database()->Query(
            'SELECT m.id, m.user_id, m.message, m.created_at, a.username, a.avatar, r.rank_name, r.rank_format
                FROM ' . $table . ' AS m
                JOIN bit_accounts AS a ON a.id = m.user_id
                LEFT JOIN bit_ranks AS r ON r.id = a.rank_id
                WHERE m.id = ? LIMIT 1',
            $id
        )->FetchArray();

        if (empty($row))
        {
            $mod->json(['error' => 'not_found', 'message' => Translator::Get('chat.not_found')], 500);
            return null;
        }

        try
        {
            $handles = MentionController::Extract($message);

            if (count($handles) > 0)
            {
                $placeholders = implode(',', array_fill(0, count($handles), '?'));
                $accounts = $mod->database()->Query(
                    'SELECT id, username FROM bit_accounts WHERE username IN (' . $placeholders . ')',
                    $handles
                )->FetchAll();
                $actorName = (string) SessionManager::UserValue('username', '');
                $url = UrlManager::GetPath() . '#bb-chat';

                foreach ($accounts as $account)
                {
                    $targetID = (int) ($account['id'] ?? 0);

                    if ($targetID <= 0 || $targetID === $userId)
                        continue;

                    NotificationController::Create(
                        $mod->database(),
                        $targetID,
                        $userId,
                        'mention',
                        0,
                        0,
                        Translator::GetFor(NotificationController::LocaleFor($mod->database(), $targetID), 'notifications.chat_mention', [
                            'actor' => $actorName,
                        ]),
                        $url
                    );
                }
            }
        }
        catch (\Throwable $e)
        {
            error_log('BitBoard chat mention notification failed: ' . $e->getMessage());
        }

        return ['ok' => true, 'message' => $format($row)];
    }, ['auth' => true, 'methods' => ['POST'], 'csrf' => true, 'json' => true]);

    $mod->route('delete', static function (array $context) use ($mod, $table, $canModerate): ?array {
        $id = (int) Request::Post('message_id');

        if ($id <= 0)
        {
            $mod->json(['error' => 'not_found', 'message' => Translator::Get('chat.not_found')], 422);
            return null;
        }

        $row = $mod->database()->Query(
            'SELECT user_id FROM ' . $table . ' WHERE id = ? LIMIT 1',
            $id
        )->FetchArray();

        if (empty($row))
        {
            $mod->json(['error' => 'not_found', 'message' => Translator::Get('chat.not_found')], 404);
            return null;
        }

        $userId = SessionManager::UserId();

        if ((int) $row['user_id'] !== $userId && !$canModerate())
        {
            $mod->json(['error' => 'forbidden', 'message' => Translator::Get('chat.forbidden')], 403);
            return null;
        }

        $mod->database()->Query('DELETE FROM ' . $table . ' WHERE id = ?', $id);

        if ($userId !== (int) $row['user_id'])
        {
            AuditController::Log(
                $mod->database(),
                'chat.delete',
                Translator::Get('chat.audit_deleted', ['id' => $id]),
                'mod',
                0
            );
        }

        return ['ok' => true, 'message_id' => $id];
    }, ['auth' => true, 'methods' => ['POST'], 'csrf' => true, 'json' => true]);

    $mod->adminPage('', static function (array $context) use ($mod, $templates, $adminFetch, $adminCount): string {
        $page = max(1, (int) Request::Input('page', '1'));
        $search = trim(Request::Input('q', ''));
        $perPage = 50;
        $total = $adminCount($search);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $rows = $adminFetch($perPage, ($page - 1) * $perPage, $search);
        $rowsHtml = '';

        foreach ($rows as $row)
        {
            $item = new Template($templates, 'admin/row', true);
            $item->AddEscapedEntry('{id}', (int) ($row['id'] ?? 0));
            $item->AddEscapedEntry('{username}', (string) ($row['username'] ?? ''));
            $item->AddEntry('{username_html}', UsernameUtils::Format(
                (string) ($row['rank_format'] ?? ''),
                (string) ($row['username'] ?? '')
            ));
            $item->AddEscapedEntry('{time}', RelativeTime::Format((string) ($row['created_at'] ?? '')));
            $item->AddEscapedEntry('{message}', (string) ($row['message'] ?? ''));
            $item->AddEscapedEntry('{delete_url}', $mod->adminUrl('delete'));
            $item->AddEscapedEntry('{csrf_token}', $mod->csrf());
            $item->AddEscapedEntry('{page}', $page);
            $item->AddEscapedEntry('{q}', $search);
            $item->Replace();

            $rowsHtml .= $item->template;
        }

        $pagination = '';

        if ($pages > 1)
        {
            $prevParams = ['page' => $page - 1];

            if ($search !== '')
                $prevParams['q'] = $search;

            $nextParams = ['page' => $page + 1];

            if ($search !== '')
                $nextParams['q'] = $search;

            $pagination .= '<div class="bb-chat-admin-pagination">';
            $pagination .= $page > 1
                ? '<a href="' . Template::Escape($mod->adminUrl() . '?' . http_build_query($prevParams)) . '">' . Template::Escape(Translator::Get('chat.admin_prev')) . '</a>'
                : '<span></span>';
            $pagination .= '<span>' . Template::Escape(Translator::Get('chat.admin_page', [
                'page' => $page,
                'pages' => $pages,
            ])) . '</span>';
            $pagination .= $page < $pages
                ? '<a href="' . Template::Escape($mod->adminUrl() . '?' . http_build_query($nextParams)) . '">' . Template::Escape(Translator::Get('chat.admin_next')) . '</a>'
                : '<span></span>';
            $pagination .= '</div>';
        }

        $view = new Template($templates, 'admin/page', true);
        $view->AddEntry('{rows}', $rowsHtml);
        $view->AddEscapedEntry('{asset_css}', $mod->asset('chat.css'));
        $view->AddEscapedEntry('{empty}', Translator::Get('chat.admin_empty'));
        $view->AddEntry('{empty_hidden}', $rowsHtml === '' ? '' : ' hidden');
        $view->AddEscapedEntry('{search_url}', $mod->adminUrl());
        $view->AddEscapedEntry('{search_value}', $search);
        $view->AddEscapedEntry('{clear_url}', $mod->adminUrl('clear'));
        $view->AddEscapedEntry('{clear_confirm}', Translator::Get('chat.admin_clear_confirm'));
        $view->AddEscapedEntry('{csrf_token}', $mod->csrf());
        $view->AddEscapedEntry('{total}', Translator::Get('chat.admin_total', ['count' => $total]));
        $view->AddEntry('{pagination}', $pagination);
        $view->Replace();

        return $view->template;
    }, ['permission' => Permissions::MANAGING_MODS, 'methods' => ['GET']]);

    $mod->adminPage('delete', static function (array $context) use ($mod, $table): void {
        $id = (int) Request::Post('message_id');

        if ($id > 0)
        {
            $mod->database()->Query('DELETE FROM ' . $table . ' WHERE id = ?', $id);
            AuditController::Log(
                $mod->database(),
                'chat.delete',
                Translator::Get('chat.audit_deleted', ['id' => $id]),
                'mod',
                0
            );
        }

        $params = [];
        $page = (int) Request::Post('page');

        if ($page > 1)
            $params['page'] = $page;

        $search = trim(Request::Post('q'));

        if ($search !== '')
            $params['q'] = $search;

        $redirect = $mod->adminUrl();

        if ($params !== [])
            $redirect .= '?' . http_build_query($params);

        $mod->redirect($redirect);
    }, ['permission' => Permissions::MANAGING_MODS, 'methods' => ['POST'], 'csrf' => true]);

    $mod->adminPage('clear', static function (array $context) use ($mod, $table): void {
        $mod->database()->Query('DELETE FROM ' . $table);
        AuditController::Log(
            $mod->database(),
            'chat.clear',
            Translator::Get('chat.audit_cleared'),
            'mod',
            0
        );
        $mod->redirect($mod->adminUrl());
    }, ['permission' => Permissions::MANAGING_MODS, 'methods' => ['POST'], 'csrf' => true]);

    $mod->adminNav(Translator::Get('chat.admin_nav'), '', 'ti-message', [
        'permission' => Permissions::MANAGING_MODS,
        'position' => 60,
    ]);

    $mod->variable('widget', $widget);

    $mod->filter('index.top', static function (mixed $value) use ($widget): string {
        return (string) $value . $widget();
    });
};
