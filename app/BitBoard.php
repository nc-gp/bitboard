<?php

namespace App;

use App\Classes\Database;
use App\Classes\ErrorPage;
use App\Classes\Log;
use App\Classes\PageFactory;
use App\Classes\Mods\ModManager;
use App\Classes\Request;
use App\Classes\File;
use App\Classes\UrlManager;
use App\Classes\AdminPath;
use App\Classes\Migrator;
use App\Classes\Permissions;
use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\Timezone;
use App\Classes\Translator;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\BanController;
use App\Forum\Controllers\ThemeController;
use App\Forum\Controllers\ViewingController;
use App\Forum\Pages\_500Page;

use App\Forum\Structs\ForumDataStruct;

use Throwable;

SessionManager::Start();

class BitBoard
{
    private File $lock;
    private ForumDataStruct $data;
    private Database $database;

    public function __construct()
    {
        $this->lock = new File('./app/install/lock');
    }

    public function Run(): void
    {
        if (!$this->IsInstalled())
        {
            new \App\Install\Setup();
            return;
        }

        require_once './app/config.php';

        if (isset($config['base_url']) && is_string($config['base_url']))
            UrlManager::SetBaseUrl($config['base_url']);

        define('BB_DEBUG', (bool) ($config['debug'] ?? false));

        $this->database = Database::FromConfig($config);
        Migrator::Run($this->database);
        $this->data = new ForumDataStruct($this->database->Query("SELECT * FROM bit_settings WHERE settings_key = 'core'")->FetchArray());

        define('BB_THEME', ThemeController::ResolveTheme($this->database, (string) $this->data->forum_theme));

        $this->InitLocale();
        $this->InitTimezone();
        ModManager::Boot($this->database);

        $this->Do();
        $this->database->Close();
    }

    /**
     * Resolve the request locale: member preference, switcher cookie,
     * browser language, site default.
     */
    private function InitLocale(): void
    {
        $locale = Translator::Resolve(
            SessionManager::IsLogged() ? (string) SessionManager::UserValue('locale', '') : '',
            Request::Cookie(Translator::COOKIE),
            Request::Header('Accept-Language'),
            (string) ($this->data->forum_locale ?? 'en')
        );

        Translator::Init($locale, 'en');
    }

    /**
     * Resolve the request timezone: member preference, then site default.
     */
    private function InitTimezone(): void
    {
        $timezone = (string) ($this->data->forum_timezone ?? '');

        if (SessionManager::IsLogged())
        {
            $preference = (string) SessionManager::UserValue('timezone', '');

            if (Timezone::IsValid($preference))
                $timezone = $preference;
        }

        Timezone::Initialize($timezone);
    }

    private function Do()
    {
        //SessionManager::Delete();
        $segments = Request::Segments();
        $firstParameter = Request::Segment(0);

        // Mod assets must stay reachable on the login, offline, and banned
        // pages. Route handlers themselves enforce their own access rules.
        $isModAssetRoute = $firstParameter === 'mod'
            && isset($segments[1], $segments[2])
            && is_string($segments[1])
            && ModManager::IsValidSlug($segments[1])
            && $segments[2] === 'assets';

        if(!$this->IsOnline())
        {
            $canBypassOffline = SessionManager::IsStaff()
                || SessionManager::HasPermission(Permissions::VIEWING_FORUM_LOCKED);
            $publicAuthRoute = in_array($firstParameter, ['login', 'register', 'activate', 'forgot', 'reset', 'twofactor', 'locale'], true);

            if((count($segments) > 1 || empty($segments)) && !$canBypassOffline && !$publicAuthRoute && !$isModAssetRoute)
                UrlManager::Redirect(UrlManager::GetPath() . 'offline');
        }

        if(SessionManager::IsLogged())
        {
            // Last-active only needs minute-level accuracy. Avoid a write on every request.
            $now = time();
            $lastActiveUpdate = SessionManager::Get('bb_last_active_update');
            if($lastActiveUpdate === null || ($now - (int) $lastActiveUpdate) >= 60)
            {
                AccountController::UpdateLastActive($this->database, SessionManager::UserId());
                SessionManager::Put('bb_last_active_update', $now);
            }

            $currentUser = SessionManager::User();

            if ($currentUser !== null && !$currentUser->Update($this->database))
            {
                SessionManager::Invalidate(Translator::Get('auth.session_expired'));
                UrlManager::Redirect(UrlManager::GetPath() . 'login');
            }

            // Bans are stored as records so reasons and expiry survive rank changes.
            // Legacy Banned-rank accounts are still caught by the permission check.
            $activeBan = BanController::GetActiveForUser($this->database, SessionManager::UserId());
            $isBanned = !empty($activeBan) || !SessionManager::HasPermission(Permissions::VIEWING_FORUM);

            if($isBanned && !$isModAssetRoute && $firstParameter !== 'banned' && $firstParameter !== 'logout')
                UrlManager::Redirect(UrlManager::GetPath() . 'banned');

            // Ranks can require two-factor authentication before anything else.
            if (!$isBanned && !$isModAssetRoute && SessionManager::User()?->NeedsTwoFactorSetup()
                && !in_array($firstParameter, ['twofactor', 'logout', 'locale'], true))
                UrlManager::Redirect(UrlManager::GetPath() . 'twofactor/setup');

            // Remember where the member is browsing for the "who is viewing" lists.
            $viewingType = '';
            $viewingID = 0;

            $secondParameter = Request::Segment(1);

            if ($secondParameter !== '' && ctype_digit($secondParameter)
                && in_array($firstParameter, ['forum', 'subforum', 'thread'], true))
            {
                $viewingType = $firstParameter;
                $viewingID = (int) $secondParameter;
            }

            if ($firstParameter !== 'hover')
                ViewingController::Track($this->database, SessionManager::UserId(), $viewingType, $viewingID);
        }

        if($this->data->forum_force_login && !SessionManager::IsLogged())
        {
            if(!in_array($firstParameter, ['login', 'register', 'activate', 'forgot', 'reset', 'twofactor', 'locale'], true)
                && !$isModAssetRoute
                && !ModManager::IsLoginRoute($segments))
                UrlManager::Redirect(UrlManager::GetPath() . 'login');
        }

        if (!empty($segments))
        {
            $this->data->actionParameters = $segments;

            $pageName = $firstParameter;
            $adminPath = AdminPath::FromSettings($this->data);

            if ($firstParameter === $adminPath)
                $pageName = 'admin';
            elseif (strtolower($firstParameter) === 'admin')
                $pageName = '_404';

            $this->RenderPage($pageName);

            return;
        }

        $this->RenderPage('index');
    }

    private function RenderPage(string $pageName): void
    {
        try
        {
            PageFactory::CreatePage($pageName, $this->database, $this->data);
        }
        catch (Throwable $e)
        {
            Log::Exception($e, 'BitBoard page error');

            try
            {
                Template::SetTheme('default');
                (new _500Page($this->database, $this->data))->Do();
            }
            catch (Throwable $fallback)
            {
                Log::Exception($fallback, 'BitBoard error page failed');
                ErrorPage::Render();
            }
        }
    }

    private function IsInstalled(): bool
    {
        return $this->lock->Exists();
    }

    private function IsOnline(): bool
    {
        return $this->data->forum_online;
    }
}

?>