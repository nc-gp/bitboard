<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use Exception;

use App\Classes\Database;
use App\Classes\EmailUtils;
use App\Classes\PageBase;
use App\Classes\PasswordUtils;
use App\Classes\Mods\ModManager;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\LoginProviders;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Classes\UsernameUtils;

use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\AddressBanController;
use App\Forum\Controllers\MailController;
use App\Forum\Controllers\RegistrationController;
use App\Forum\Widgets\NotifyWidget;

use App\Interfaces\PageInterface;

class RegisterPage extends PageBase implements PageInterface
{
    private string $error = '';
    private bool $closed = false;
    private string $closedMessage = '';

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);

        if (!($this->forumData->registration_enabled ?? true))
        {
            $this->closed = true;
            $this->forumDesc = Translator::Get('auth.register_closed_title');
            $this->closedMessage = trim((string) ($this->forumData->registration_closed_message ?? ''));
            return;
        }

        $this->forumDesc = Translator::Get('auth.register_page');
        $this->UrlHandler();
    }

    private function UrlHandler(): void
    {
        if (SessionManager::IsLogged())
            UrlManager::Redirect($this->serverPath);

        if (!empty($this->forumData->actionParameters[1]))
            UrlManager::Redirect($this->serverPath . 'register');

        if (!Request::HasPost('username'))
            return;

        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
            $this->Fail(Translator::Get('auth.invalid_request'));

        $honeypot = Request::Post('bb_website');
        $nonce = Request::RawPost('form_nonce');
        $expectedNonce = SessionManager::Get('bb_register_nonce', '');
        $startedAt = (int) SessionManager::Get('bb_register_started', 0);

        SessionManager::Forget('bb_register_nonce', 'bb_register_started');

        if ($honeypot !== '')
            $this->Fail(Translator::Get('auth.registration_failed'));

        if (!is_string($expectedNonce) || $expectedNonce === '' || !hash_equals($expectedNonce, $nonce))
            $this->Fail(Translator::Get('auth.registration_expired'));

        $minimumDelay = max(0, min(60, (int) ($this->forumData->registration_min_delay ?? 3)));

        if ($minimumDelay > 0 && (time() - $startedAt) < $minimumDelay)
            $this->Fail(Translator::Get('auth.registration_too_fast'));

        $ipAddress = Request::Ip();
        $blocked = AddressBanController::IpBlock($this->database, $ipAddress);

        if ($blocked !== null)
            $this->Fail($blocked);

        $ipLimit = max(1, min(100, (int) ($this->forumData->registration_ip_limit ?? 5)));

        if (RegistrationController::IsIpBlocked($this->database, $ipAddress, $ipLimit))
            $this->Fail(Translator::Get('auth.registration_ip_limit'));

        RegistrationController::RecordAttempt($this->database, $ipAddress);

        $username = Request::Post('username');
        $email = Request::Post('email');
        $password = Request::RawPost('password');
        $passwordConfirm = Request::RawPost('password_confirm');

        if (!UsernameUtils::Validate($username))
            $this->Fail(Translator::Get('auth.username_invalid'));

        if (!EmailUtils::Validate($email) || mb_strlen($email) > 64)
            $this->Fail(Translator::Get('auth.invalid_email'));

        $blocked = AddressBanController::EmailBlock($this->database, $email);

        if ($blocked !== null)
            $this->Fail($blocked);

        if (!PasswordUtils::IsValid($password))
            $this->Fail(Translator::Get('auth.password_policy'));

        if ($password !== $passwordConfirm)
            $this->Fail(Translator::Get('auth.password_mismatch'));

        if (!Request::HasPost('terms'))
            $this->Fail(Translator::Get('auth.terms_required'));

        $emailMode = (string) ($this->forumData->registration_email_mode ?? 'off');

        if (!array_key_exists($emailMode, RegistrationController::EMAIL_MODES))
            $emailMode = 'off';

        if (!RegistrationController::EmailAllowed(
            $email,
            $emailMode,
            (string) ($this->forumData->registration_email_domains ?? '')
        ))
            $this->Fail(Translator::Get('auth.email_domain_not_allowed'));

        $existing = $this->database->Query('SELECT id FROM bit_accounts WHERE username = ? OR email = ? LIMIT 1', $username, $email)->FetchArray();
        if (!empty($existing))
            $this->Fail(Translator::Get('auth.email_exists'));

        $rank = $this->database->Query('SELECT id, rank_flags FROM bit_ranks WHERE rank_name = ? LIMIT 1', 'User')->FetchArray();
        if (empty($rank))
            $this->Fail(Translator::Get('auth.registration_unavailable'));

        try
        {
            AccountController::Create(
                $this->database,
                $username,
                PasswordUtils::GetHash($password),
                $email,
                (int) $rank['id']
            );

            $account = AccountController::GetAccountByLogin($this->database, $username);
            if (empty($account))
                throw new Exception('The new account could not be loaded.');

            ModManager::Dispatch('user.registered', [
                'user_id' => (int) $account['id'],
                'username' => (string) $account['username'],
                'email' => (string) $account['email'],
            ]);

            if (!($this->forumData->registration_email_activation ?? true))
            {
                AccountController::Activate($this->database, (int) $account['id']);
                SessionManager::AddInformation('login', Translator::Get('auth.registration_complete'), true, '53, 255, 53');
                UrlManager::Redirect($this->serverPath . 'login');
            }

            $sent = MailController::SendActivation($this->database, $this->forumData, $account);

            SessionManager::AddInformation(
                'login',
                $sent
                    ? Translator::Get('auth.activation_sent')
                    : Translator::Get('auth.activation_failed'),
                true,
                $sent ? '53, 255, 53' : null
            );
        }
        catch (Exception $e)
        {
            error_log('BitBoard registration failed: ' . $e->getMessage());
            $this->Fail(Translator::Get('auth.register_failed'));
        }

        UrlManager::Redirect($this->serverPath . 'login');
    }

    private function Fail(string $message): void
    {
        SessionManager::AddInformation('register', $message, true);
        UrlManager::Redirect($this->serverPath . 'register');
    }

    private function CheckError(): void
    {
        $info = SessionManager::GetInformation('register');

        if ($info === null || !isset($info['msg']))
            return;

        $message = $info['msg'];
        $rgb = $info['rgb'] ?? '255, 53, 53';
        $notify = new NotifyWidget($message, $rgb);
        $this->error = $notify->template;
        SessionManager::RemoveInformation('register');
    }

    public function Do(): void
    {
        if ($this->closed)
        {
            $this->template = new Template('register', 'closed');
            $this->template->AddEscapedEntry('{forum_name}', $this->forumName);
            $this->template->AddEscapedEntry('{message}', $this->closedMessage !== ''
                ? $this->closedMessage
                : Translator::Get('auth.registration_closed_message'));
            $this->template->AddEscapedEntry('{login_url}', $this->serverPath . 'login');
            parent::RenderPage('register');
            return;
        }

        if (!Request::IsPost())
        {
            SessionManager::Put('bb_register_nonce', bin2hex(random_bytes(16)));
            SessionManager::Put('bb_register_started', time());
        }

        $this->CheckError();

        $terms = trim((string) ($this->forumData->registration_terms ?? ''));

        if ($terms === '')
            $terms = 'By registering, you agree to follow the forum rules and keep your account secure.';

        $this->template = new Template('register', 'register');
        $this->template->AddEscapedEntry('{forum_name}', $this->forumName);
        $this->template->AddEscapedEntry('{register_title}', Translator::Get('auth.register_title', ['forum' => $this->forumName]));
        $this->template->AddEscapedEntry('{form_nonce}', SessionManager::Get('bb_register_nonce', ''));
        $this->template->AddEscapedEntry('{terms_text}', $terms);
        $this->template->AddEntry('{login_providers}', LoginProviders::RenderButtons('register'));
        $this->template->AddEntry('{error}', $this->error);

        parent::RenderPage('register');
    }
}

?>
