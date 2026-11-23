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

use App\Forum\Controllers\AuditController;

return static function (ModContext $mod): void {
    $table = 'bit_mod_chat_messages';
    $templates = $mod->path('templates') . '/';

    $settingInt = static function (string $key, int $default, int $min, int $max) use ($mod): int {
        return max($min, min($max, (int) $mod->setting($key, $default)));
    };

    $canModerate = static function (): bool {
        return SessionManager::HasPermission(Permissions::DELETING_POSTS)
            || SessionManager::HasPermission(Permissions::ADMIN_PANEL_ACCESS);
    };

    $fetch = static function (int $limit) use ($mod, $table): array {
        return array_reverse($mod->database()->Query(
            'SELECT m.id, m.user_id, m.message, m.created_at,
                    a.username, a.avatar, r.rank_name
                FROM ' . $table . ' AS m
                JOIN bit_accounts AS a ON a.id = m.user_id
                LEFT JOIN bit_ranks AS r ON r.id = a.rank_id
                ORDER BY m.id DESC
                LIMIT ' . $limit
        )->FetchAll());
    };

    $format = static function (array $row) use ($canModerate): array {
        $userId = (int) ($row['user_id'] ?? 0);

        return [
            'id' => (int) ($row['id'] ?? 0),
            'user_id' => $userId,
            'username' => (string) ($row['username'] ?? ''),
            'avatar' => AvatarUtils::GetPath((string) ($row['avatar'] ?? '')),
            'rank' => (string) ($row['rank_name'] ?? ''),
            'message' => (string) ($row['message'] ?? ''),
            'time' => RelativeTime::Format((string) ($row['created_at'] ?? '')),
            'can_delete' => $userId === SessionManager::UserId() || $canModerate(),
        ];
    };

    $messageHtml = static function (array $row) use ($mod, $templates, $canModerate): string {
        $userId = (int) ($row['user_id'] ?? 0);
        $canDelete = $userId === SessionManager::UserId() || $canModerate();

        $item = new Template($templates, 'chat/message', true);
        $item->AddEscapedEntry('{id}', (int) ($row['id'] ?? 0));
        $item->AddEscapedEntry('{user_id}', $userId);
        $item->AddEscapedEntry('{username}', (string) ($row['username'] ?? ''));
        $item->AddEscapedEntry('{avatar}', AvatarUtils::GetPath((string) ($row['avatar'] ?? '')));
        $item->AddEscapedEntry('{rank}', (string) ($row['rank_name'] ?? ''));
        $item->AddEscapedEntry('{time}', RelativeTime::Format((string) ($row['created_at'] ?? '')));
        $item->AddEscapedEntry('{message}', (string) ($row['message'] ?? ''));
        $item->AddEntry('{delete_hidden}', $canDelete ? '' : ' hidden');
        $item->Replace();

        return $item->template;
    };

    $widget = static function () use ($mod, $templates, $fetch, $settingInt, $messageHtml): string {
        if (!(bool) $mod->setting('enabled', true))
            return '';

        $limit = $settingInt('message_limit', 30, 5, 100);
        $rows = $fetch($limit);
        $messages = '';
        $title = trim((string) $mod->setting('title', ''));

        if ($title === '')
            $title = Translator::Get('chat.title');

        foreach ($rows as $row)
            $messages .= $messageHtml($row);

        if (!SessionManager::IsLogged())
        {
            $guest = new Template($templates, 'chat/guest', true);
            $guest->AddEscapedEntry('{title}', $title);
            $guest->AddEscapedEntry('{count}', count($rows));
            $guest->AddEscapedEntry('{empty}', Translator::Get('chat.empty'));
            $guest->AddEscapedEntry('{asset_css}', $mod->asset('chat.css'));
            $guest->AddEscapedEntry('{register_url}', UrlManager::GetPath() . 'register');
            $guest->AddEscapedEntry('{login_url}', UrlManager::GetPath() . 'login');
            $guest->AddEscapedEntry('{register}', Translator::Get('chat.guest_register'));
            $guest->AddEscapedEntry('{suffix}', Translator::Get('chat.guest_suffix'));
            $guest->AddEscapedEntry('{login}', Translator::Get('chat.guest_login'));
            $guest->AddEntry('{messages}', $messages);
            $guest->AddEntry('{empty_hidden}', $messages === '' ? '' : ' hidden');
            $guest->Replace();

            return $guest->template;
        }

        $view = new Template($templates, 'chat/widget', true);
        $view->AddEscapedEntry('{title}', $title);
        $view->AddEscapedEntry('{placeholder}', Translator::Get('chat.placeholder'));
        $view->AddEscapedEntry('{send}', Translator::Get('chat.send'));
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

    $mod->route('messages', static function (array $context) use ($mod, $fetch, $format, $settingInt): ?array {
        if (!(bool) $mod->setting('enabled', true))
        {
            $mod->json(['error' => 'disabled', 'message' => Translator::Get('chat.disabled')], 403);
            return null;
        }

        $messages = array_map($format, $fetch($settingInt('message_limit', 30, 5, 100)));

        return ['ok' => true, 'messages' => $messages];
    }, ['auth' => true, 'methods' => ['GET'], 'json' => true]);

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
            'SELECT m.id, m.user_id, m.message, m.created_at, a.username, a.avatar, r.rank_name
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

    $mod->adminPage('', static function (array $context) use ($mod, $templates, $fetch): string {
        $rows = '';

        foreach ($fetch(100) as $row)
        {
            $item = new Template($templates, 'admin/row', true);
            $item->AddEscapedEntry('{id}', (int) ($row['id'] ?? 0));
            $item->AddEscapedEntry('{username}', (string) ($row['username'] ?? ''));
            $item->AddEscapedEntry('{time}', RelativeTime::Format((string) ($row['created_at'] ?? '')));
            $item->AddEscapedEntry('{message}', (string) ($row['message'] ?? ''));
            $item->AddEscapedEntry('{delete_url}', $mod->adminUrl('delete'));
            $item->AddEscapedEntry('{csrf_token}', $mod->csrf());
            $item->Replace();

            $rows .= $item->template;
        }

        $view = new Template($templates, 'admin/page', true);
        $view->AddEntry('{rows}', $rows);
        $view->AddEscapedEntry('{asset_css}', $mod->asset('chat.css'));
        $view->AddEscapedEntry('{empty}', Translator::Get('chat.admin_empty'));
        $view->AddEntry('{empty_hidden}', $rows === '' ? '' : ' hidden');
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
