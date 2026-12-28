<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\Database;
use App\Classes\LoginProviders;
use App\Classes\LoginThrottle;
use App\Classes\PageBase;
use App\Classes\PasswordUtils;
use App\Classes\QrCode;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\SignIn;
use App\Classes\Template;
use App\Classes\Totp;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Forum\Controllers\AddressBanController;
use App\Forum\Controllers\TwoFactorController;
use App\Forum\Widgets\NotifyWidget;
use App\Interfaces\PageInterface;

/**
 * Two-factor authentication: `/twofactor` is the second step of signing in,
 * `/twofactor/setup` turns it on, renews the backup codes, or turns it off.
 */
class TwofactorPage extends PageBase implements PageInterface
{
    /** Setup key that is not confirmed yet. */
    private const SETUP_SECRET = 'bb_two_factor_setup';

    /** New backup codes, kept until the next page view shows them. */
    private const NEW_CODES = 'bb_two_factor_codes';

    private bool $isSetup;

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->isSetup = ($this->forumData->actionParameters[1] ?? '') === 'setup';
        $this->forumDesc = Translator::Get('two_factor.title');
        $this->UrlHandler();
    }

    private function UrlHandler(): void
    {
        if ($this->isSetup !== SessionManager::IsLogged())
            UrlManager::Redirect($this->serverPath . ($this->isSetup ? 'login' : ''));

        $pending = $this->isSetup ? null : SignIn::Pending($this->database);

        if (!$this->isSetup && $pending === null)
        {
            SessionManager::AddInformation('login', Translator::Get('two_factor.expired'), true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        if (!Request::IsPost())
            return;

        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
            $this->Fail(Translator::Get('auth.invalid_request'));

        if ($this->isSetup)
            $this->HandleSetup();
        else
            $this->HandleLogin($pending['account'], $pending['provider']);
    }

    private function HandleLogin(array $account, string $provider): void
    {
        $userID = (int) $account['id'];
        $throttle = $this->Throttle($userID, (string) $account['username']);

        if (!TwoFactorController::Verify($this->database, $userID, Request::Post('code')))
        {
            $throttle->RecordFailure($userID);
            $this->Fail(Translator::Get('two_factor.code_invalid'));
        }

        // The account may have changed since the first step.
        $blocked = AddressBanController::LoginBlock($this->database, $account, Request::Ip());

        if ($blocked === null && empty($account['email_verified_at']))
            $blocked = Translator::Get('auth.activation_required');

        if ($blocked !== null)
        {
            SignIn::ForgetPending();
            SessionManager::AddInformation('login', $blocked, true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        SignIn::Complete($this->database, $account, $provider);
        $throttle->ClearFailures($userID);
        UrlManager::Redirect($this->serverPath);
    }

    private function HandleSetup(): void
    {
        $userID = SessionManager::UserId();
        $throttle = $this->Throttle($userID, (string) SessionManager::UserValue('username', ''));

        if (!PasswordUtils::Verify(Request::RawPost('password'), (string) SessionManager::UserValue('pass', '')))
        {
            $throttle->RecordFailure($userID);
            $this->Fail(Translator::Get('two_factor.password_invalid'));
        }

        $code = Request::Post('code');
        $enabled = TwoFactorController::IsEnabled($this->database, $userID);
        $action = Request::Post('action');

        // The page was opened before the state changed in another tab.
        if (!in_array($action, $enabled ? ['codes', 'disable'] : ['enable'], true))
            $this->Fail(Translator::Get('auth.invalid_request'));

        if ($action === 'enable')
        {
            $secret = (string) SessionManager::Get(self::SETUP_SECRET, '');
            $step = $secret === '' ? null : Totp::Match($secret, TwoFactorController::Normalize($code));

            if ($step === null)
                $this->Fail(Translator::Get('two_factor.code_invalid'));

            $codes = TwoFactorController::Enable($this->database, $userID, $secret, $step);
            SessionManager::Forget(self::SETUP_SECRET);
        }
        else
        {
            if (!TwoFactorController::Verify($this->database, $userID, $code))
            {
                $throttle->RecordFailure($userID);
                $this->Fail(Translator::Get('two_factor.code_invalid'));
            }

            $codes = [];

            if ($action === 'codes')
                $codes = TwoFactorController::RegenerateCodes($this->database, $userID);
            else
                TwoFactorController::Disable($this->database, $userID);
        }

        $throttle->ClearFailures($userID);

        if ($codes !== [])
            SessionManager::Put(self::NEW_CODES, $codes);

        $message = match ($action) {
            'enable' => 'two_factor.enabled_notice',
            'codes' => 'two_factor.codes_notice',
            'disable' => 'two_factor.disabled_notice',
        };
        SessionManager::AddInformation('twofactor', Translator::Get($message), true, '53, 255, 53');
        UrlManager::Redirect($this->serverPath . 'twofactor/setup');
    }

    /**
     * Failed codes and passwords count towards the login limits.
     */
    private function Throttle(int $userID, string $username): LoginThrottle
    {
        $throttle = new LoginThrottle($this->database, $username, Request::Ip());

        if ($throttle->IsIpBlocked() || $throttle->IsAccountBlocked($userID))
            $this->Fail(Translator::Get('auth.throttle'));

        return $throttle;
    }

    private function Fail(string $message): never
    {
        SessionManager::AddInformation('twofactor', $message, true);
        UrlManager::Redirect($this->serverPath . 'twofactor' . ($this->isSetup ? '/setup' : ''));
        exit;
    }

    private function TakeNotice(): string
    {
        $info = SessionManager::GetInformation('twofactor');

        if ($info === null || !isset($info['msg']))
            return '';

        SessionManager::RemoveInformation('twofactor');

        return (new NotifyWidget($info['msg'], $info['rgb'] ?? '255, 53, 53'))->template;
    }

    private function BuildSetup(): string
    {
        $secret = (string) SessionManager::Get(self::SETUP_SECRET, '');

        if ($secret === '')
        {
            $secret = Totp::GenerateSecret();
            SessionManager::Put(self::SETUP_SECRET, $secret);
        }

        $uri = Totp::Uri($secret, $this->forumName, (string) SessionManager::UserValue('username', ''));
        $hasLinks = LoginProviders::LinksForUser($this->database, SessionManager::UserId()) !== [];

        $content = new Template('twofactor', 'enable');
        $content->AddEntry('{password_hint}', $hasLinks ? (new Template('twofactor', 'password_hint'))->template : '');
        $content->AddEntry('{qr_code}', QrCode::Svg($uri, Translator::Get('two_factor.qr_label')));
        $content->AddEscapedEntry('{secret}', implode(' ', str_split($secret, 4)));
        $content->AddEscapedEntry('{setup_uri}', $uri);
        $content->Replace();

        return $content->template;
    }

    private function BuildManage(bool $required): string
    {
        $codes = SessionManager::Get(self::NEW_CODES, []);
        SessionManager::Forget(self::NEW_CODES);

        if (is_array($codes) && $codes !== [])
        {
            $content = new Template('twofactor', 'codes');
            $content->AddEscapedEntry('{codes}', implode("\n", $codes));
            $content->Replace();

            return $content->template;
        }

        $content = new Template('twofactor', 'manage');
        $content->AddEscapedEntry('{remaining}', Translator::Get('two_factor.codes_left', [
            'count' => TwoFactorController::RemainingCodes($this->database, SessionManager::UserId()),
            'total' => TwoFactorController::BACKUP_CODES,
        ]));
        $content->AddEscapedEntry('{disable_label}', Translator::Get($required ? 'two_factor.replace' : 'two_factor.disable'));
        $content->AddEscapedEntry('{disable_hint}', Translator::Get($required ? 'two_factor.replace_hint' : 'two_factor.disable_hint'));
        $content->Replace();

        return $content->template;
    }

    public function Do(): void
    {
        $notice = $this->TakeNotice();

        if (!$this->isSetup)
        {
            $this->template = new Template('twofactor', 'login');
            $this->template->AddEntry('{error}', $notice);
            parent::RenderPage('twofactor');
            return;
        }

        $enabled = TwoFactorController::IsEnabled($this->database, SessionManager::UserId());
        $required = (int) SessionManager::UserValue('two_factor_required', 0) === 1;

        $this->template = new Template('twofactor', 'setup');
        $this->template->AddEscapedEntry('{intro}', Translator::Get(match (true) {
            $enabled => 'two_factor.intro_on',
            $required => 'two_factor.intro_required',
            default => 'two_factor.intro_off',
        }));
        $this->template->AddEntry('{footer}', (new Template('twofactor', $required && !$enabled ? 'logout' : 'back'))->template);
        $this->template->AddEntry('{content}', $enabled ? $this->BuildManage($required) : $this->BuildSetup());
        $this->template->AddEntry('{error}', $notice);

        parent::RenderPage('twofactor');
    }
}
