<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\Database;
use App\Classes\Template;
use App\Classes\Timezone;
use App\Classes\Translator;
use App\Classes\PageBase;
use App\Classes\SessionManager;
use App\Classes\PasswordUtils;
use App\Classes\LoginThrottle;
use App\Classes\LoginProviders;
use App\Classes\Mods\ModManager;
use App\Classes\Request;
use App\Classes\UrlManager;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\AddressBanController;
use App\Forum\Controllers\MailController;
use App\Interfaces\PageInterface;

class LoginPage extends PageBase implements PageInterface
{
    private string $error = '';

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = Translator::Get('auth.login_page');
        $this->UrlHandler();
    }

    private function UrlHandler()
    {
        if(SessionManager::IsLogged())
            UrlManager::Redirect($this->serverPath);

        if(!empty($this->forumData->actionParameters[1]) && $this->forumData->actionParameters[1] !== 'process')
            UrlManager::Redirect($this->serverPath . 'login');

        if(!Request::HasPost('username'))
            return;

        if(!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            SessionManager::AddInformation('login', Translator::Get('auth.invalid_request'), true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        $login = Request::Post('username');
        $password = Request::RawPost('password');

        $throttle = new LoginThrottle($this->database, $login, Request::Ip());

        if($throttle->IsIpBlocked())
        {
            SessionManager::AddInformation('login', Translator::Get('auth.throttle'), true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        if($login === '' || $password === '' || mb_strlen($login) > 64)
        {
            $throttle->RecordFailure();
            SessionManager::AddInformation('login', Translator::Get('auth.login_invalid'), true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        $account = AccountController::GetAccountByLogin($this->database, $login);
        $accountId = empty($account) ? 0 : (int) $account['id'];

        if($throttle->IsAccountBlocked($accountId))
        {
            SessionManager::AddInformation('login', Translator::Get('auth.throttle'), true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        if(empty($account) || !PasswordUtils::Verify($password, $account['pass']))
        {
            $throttle->RecordFailure($accountId);
            SessionManager::AddInformation('login', Translator::Get('auth.login_invalid'), true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        $permissions = $this->database->Query('SELECT rank_flags FROM bit_ranks WHERE id = ?', $account['rank_id'])->FetchArray();
        $account['permissions'] = $permissions['rank_flags'];
        $blocked = AddressBanController::LoginBlock($this->database, $account, Request::Ip());

        if ($blocked !== null)
        {
            SessionManager::AddInformation('login', $blocked, true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        // Accounts still waiting for a link can sign in once activation is turned off.
        if (empty($account['email_verified_at']) && !($this->forumData->registration_email_activation ?? true))
        {
            AccountController::Activate($this->database, $accountId);
            $account['email_verified_at'] = Timezone::StorageNow();
        }

        if (empty($account['email_verified_at']))
        {
            MailController::SendActivation($this->database, $this->forumData, $account);
            SessionManager::AddInformation(
                'login',
                Translator::Get('auth.activation_required'),
                true
            );
            UrlManager::Redirect($this->serverPath . 'login');
        }

        SessionManager::Login($account);
        $throttle->ClearFailures($accountId);
        AccountController::RecordLogin($this->database, $accountId);

        ModManager::Dispatch('user.login', [
            'user_id' => (int) $account['id'],
            'username' => (string) $account['username'],
            'email' => (string) $account['email'],
        ]);

        UrlManager::Redirect($this->serverPath);
    }

    private function CheckError()
    {
        $info = SessionManager::GetInformation('login');

        if ($info === null || !isset($info['msg']))
            return;

        $errorTemplate = new Template('login', 'error');
        $errorTemplate->AddJsEntry('{error}', $info['msg']);
        $errorTemplate->Replace();

        $this->error = $errorTemplate->template;

        SessionManager::RemoveInformation('login');
    }

    public function Do()
    {
        $this->CheckError();

        $this->template = new Template('login', 'login');

        $registerPrompt = '';

        if ($this->forumData->registration_enabled ?? true)
        {
            $prompt = new Template('login', 'register_prompt');
            $prompt->AddEntry('{register_url}', $this->serverPath . 'register');
            $prompt->Replace();
            $registerPrompt = $prompt->template;
        }

        $this->template->AddEscapedEntry('{forum_name}', $this->forumName);
        $this->template->AddEscapedEntry('{login_title}', Translator::Get('auth.login_title', ['forum' => $this->forumName]));
        $this->template->AddEntry('{register_prompt}', $registerPrompt);
        $this->template->AddEntry('{register_url}', $this->serverPath . 'register');
        $this->template->AddEntry('{forgot_url}', $this->serverPath . 'forgot');
        $this->template->AddEntry('{login_providers}', LoginProviders::RenderButtons('login'));
        $this->template->AddEntry('{error}', $this->error);
        
        parent::RenderPage('login');
    }
}

?>