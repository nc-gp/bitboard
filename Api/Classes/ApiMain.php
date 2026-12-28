<?php

namespace Api\Classes;

use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\Permissions;
use Api\Classes\ApiResponse;
use Api\Classes\ApiCodes;

use App\Classes\Database;
use App\Classes\Log;
use App\Classes\Migrator;
use App\Classes\Mods\ModManager;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\BanController;

class ApiMain
{
    // Explicit route allowlist. Never derive a class name directly from request input.
    // Each route also declares the permission required to use it.
    private const ROUTES = [
        'POST' => [
            'api/settings' => [
                'class' => 'Settings',
                'permission' => Permissions::MANAGING_SETTINGS,
            ],
            'api/avatars' => [
                'class' => 'Avatars',
                'permission' => Permissions::MANAGING_SETTINGS,
            ],
            'api/registration' => [
                'class' => 'Registration',
                'permission' => Permissions::MANAGING_SETTINGS,
            ],
            'api/limits' => [
                'class' => 'Limits',
                'permission' => Permissions::MANAGING_SETTINGS,
            ],
            'api/attachments' => [
                'class' => 'Attachments',
                'permission' => Permissions::MANAGING_SETTINGS,
            ],
            'api/mail' => [
                'class' => 'Mail',
                'permission' => Permissions::MANAGING_SETTINGS,
            ],
            'api/mail/test' => [
                'class' => 'MailTest',
                'permission' => Permissions::MANAGING_SETTINGS,
            ],
            // Prefix create/edit/delete requests use the base route. Edit and delete
            // arrive as api/prefixes/{edit|delete}/{id}; HandleURL() maps those paths
            // to this entry and injects the route parameters.
            'api/prefixes' => [
                'class' => 'Prefixes',
                'permission' => Permissions::MANAGING_SETTINGS,
            ],
        ],
    ];

    private $data;
    private $methods = array('POST');

    private $req_method;
    private $for;

    private int $requiredPermission = 0;
    private array $routeParameters = [];

    public function __construct()
    {
        $this->req_method = Request::Method();
        if(!in_array($this->req_method, $this->methods))
            ApiResponse::Generate(ApiCodes::METHOD_NOT_ALLOWED, ['message' => 'Method not allowed']);

        if(!$this->IsAuthenticated())
            ApiResponse::Generate(ApiCodes::UNAUTHORIZED, ['message' => Translator::Get('api.unauthorized')]);

        $this->HandleURL();

        try
        {
            require_once './app/config.php';

            if (isset($config['base_url']) && is_string($config['base_url']))
                UrlManager::SetBaseUrl($config['base_url']);

            $db = Database::FromConfig($config);
            Migrator::Run($db);

            // Re-read the account, permissions, and ban state on every API request
            // instead of trusting a session snapshot from an earlier page view.
            $account = $this->FreshAccount($db);

            if ($account === null)
                ApiResponse::Generate(ApiCodes::UNAUTHORIZED, ['message' => Translator::Get('api.unauthorized')]);

            if (!empty(BanController::GetActiveForUser($db, (int) $account['id']))
                || ((int) ($account['permissions'] ?? 0) & Permissions::VIEWING_FORUM) === 0)
                ApiResponse::Generate(ApiCodes::FORBIDDEN, ['message' => Translator::Get('api.forbidden')]);

            SessionManager::Set($account);
            $this->InitTranslator($db);

            if (SessionManager::User()?->NeedsTwoFactorSetup())
                ApiResponse::Generate(ApiCodes::FORBIDDEN, ['message' => Translator::Get('two_factor.intro_required')]);

            if(!$this->HasRequiredPermission())
                ApiResponse::Generate(ApiCodes::FORBIDDEN, ['message' => Translator::Get('api.forbidden')]);

            $this->HandleData();

            // Route parameters are authoritative over values repeated in the JSON body.
            if(!empty($this->routeParameters))
                $this->data = array_merge($this->data, $this->routeParameters);

            if($this->req_method === 'POST' && !$this->IsCsrfTokenValid())
                ApiResponse::Generate(ApiCodes::FORBIDDEN, ['message' => Translator::Get('api.invalid_csrf')]);

            $className = '\Api\\' . $this->req_method . '\\' . $this->for;

            if(!class_exists($className))
                ApiResponse::Generate(ApiCodes::BAD_REQUEST, ['message' => Translator::Get('api.bad_request')]);

            // Keep mod hooks usable for API-originated actions such as settings updates.
            ModManager::Boot($db);

            $api = new $className($db, $this->data);
            $api->Response();
            $db->Close();
        }
        catch (\Throwable $e)
        {
            Log::Exception($e, 'BitBoard API error');
            ApiResponse::Generate(ApiCodes::INTERNAL_SERVER_ERROR, ['message' => Translator::Get('api.internal_error')]);
        }
    }

    private function FreshAccount(Database $db): ?array
    {
        $userId = SessionManager::UserId();

        if ($userId <= 0)
            return null;

        $account = AccountController::GetForSession($db, $userId);

        if (empty($account) || (int) ($account['is_system'] ?? 0) === 1)
        {
            SessionManager::Invalidate();
            return null;
        }

        $sessionUser = SessionManager::User();

        if ($sessionUser === null || !hash_equals((string) ($account['pass'] ?? ''), (string) $sessionUser->pass))
        {
            SessionManager::Invalidate();
            return null;
        }

        return $account;
    }

    private function InitTranslator(Database $db): void
    {
        $settings = $db->Query("SELECT forum_locale FROM bit_settings WHERE settings_key = 'core'")->FetchArray();
        $locale = Translator::Resolve(
            SessionManager::IsLogged() ? (string) SessionManager::UserValue('locale', '') : '',
            Request::Cookie(Translator::COOKIE),
            Request::Header('Accept-Language'),
            (string) ($settings['forum_locale'] ?? 'en')
        );

        Translator::Init($locale, 'en');
    }

    private function IsCsrfTokenValid(): bool
    {
        $headerToken = Request::Header('X-CSRF-Token');
        if(SessionManager::ValidateCsrfToken($headerToken))
            return true;

        $bodyToken = is_array($this->data) ? ($this->data['csrf_token'] ?? '') : '';
        return SessionManager::ValidateCsrfToken($bodyToken);
    }

    private function IsAuthenticated(): bool
    {
        return SessionManager::IsLogged() && SessionManager::User() !== null;
    }

    private function HasRequiredPermission(): bool
    {
        $user = SessionManager::User();

        if ($user === null || !$user->HasPermission(Permissions::ADMIN_PANEL_ACCESS))
            return false;

        return $this->requiredPermission === 0 || $user->HasPermission($this->requiredPermission);
    }

    private function HandleData()
    {
        if($this->req_method === 'POST')
        {
            $data = json_decode(file_get_contents('php://input'), true);

            if (json_last_error() !== JSON_ERROR_NONE || !is_array($data))
                ApiResponse::Generate(ApiCodes::BAD_REQUEST, ['message' => 'Invalid JSON body']);

            $this->data = $data;
        }
    }

    private function HandleURL()
    {
        // Apache on Windows can normalize "api" to the on-disk "Api" directory,
        // so compare routes case-insensitively.
        $api = strtolower(trim(Request::Query('data'), '/'));
        $route = self::ROUTES[$this->req_method][$api] ?? null;

        if($route === null)
        {
            // Prefix edits/deletes carry their action and ID in the path.
            $segments = explode('/', $api);

            if(
                count($segments) === 4 &&
                $segments[0] === 'api' &&
                $segments[1] === 'prefixes' &&
                in_array($segments[2], array('edit', 'delete'), true) &&
                ctype_digit($segments[3]) &&
                (int) $segments[3] > 0
            )
            {
                $route = self::ROUTES[$this->req_method]['api/prefixes'] ?? null;
                $this->routeParameters = [
                    'type' => $segments[2],
                    'prefixid' => (int) $segments[3],
                ];
            }
        }

        if($route === null)
            ApiResponse::Generate(ApiCodes::BAD_REQUEST, ['message' => 'Bad request']);

        $this->for = $route['class'];
        $this->requiredPermission = (int) $route['permission'];
    }
}

?>
