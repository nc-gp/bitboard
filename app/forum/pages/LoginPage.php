<?php

namespace App\Forum\Pages;

use App\Classes\Database;
use App\Classes\Template;
use App\Classes\PageBase;
use App\Classes\SessionManager;
use App\Classes\PasswordUtils;
use App\Classes\LoginThrottle;
use App\Classes\UrlManager;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\MailController;
use App\Interfaces\PageInterface;

class LoginPage extends PageBase implements PageInterface
{
    private const THROTTLE_MESSAGE = 'Too many failed login attempts. Please try again later.';

    private string $error = '';

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = 'Login';
        $this->UrlHandler();
    }

    private function UrlHandler()
    {
        if(SessionManager::IsLogged())
            UrlManager::Redirect($this->serverPath);

        if(!empty($this->forumData->actionParameters[1]) && $this->forumData->actionParameters[1] !== 'process')
            UrlManager::Redirect($this->serverPath . 'login');

        if(!isset($_POST['username']))
            return;

        if(!SessionManager::ValidateCsrfToken($_POST['csrf_token'] ?? ''))
        {
            SessionManager::AddInformation('login', 'Invalid request. Please try again.', true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        $login = isset($_POST['username']) && is_string($_POST['username']) ? trim($_POST['username']) : '';
        $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';

        $throttle = new LoginThrottle($this->database, $login, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));

        if($throttle->IsIpBlocked())
        {
            SessionManager::AddInformation('login', self::THROTTLE_MESSAGE, true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        if($login === '' || $password === '' || mb_strlen($login) > 64)
        {
            $throttle->RecordFailure();
            SessionManager::AddInformation('login', 'Invalid username/email or password.', true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        $account = AccountController::GetAccountByLogin($this->database, $login);
        $accountId = empty($account) ? 0 : (int) $account['id'];

        if($throttle->IsAccountBlocked($accountId))
        {
            SessionManager::AddInformation('login', self::THROTTLE_MESSAGE, true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        if(empty($account) || !PasswordUtils::Verify($password, $account['pass']))
        {
            $throttle->RecordFailure($accountId);
            SessionManager::AddInformation('login', 'Invalid username/email or password.', true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        if (empty($account['email_verified_at']))
        {
            MailController::SendActivation($this->database, $this->forumData, $account);
            SessionManager::AddInformation(
                'login',
                'Your account is not activated. Check your email for an activation link. If none arrives, wait a minute and try again.',
                true
            );
            UrlManager::Redirect($this->serverPath . 'login');
        }

        $permissions = $this->database->Query('SELECT rank_flags FROM bit_ranks WHERE id = ?', $account['rank_id'])->FetchArray();
        $account['permissions'] = $permissions['rank_flags'];

        SessionManager::Login($account);
        $throttle->ClearFailures($accountId);
        UrlManager::Redirect($this->serverPath);
    }

    private function CheckError()
    {
        if(!isset($_SESSION['bb-info-login']['msg']))
            return;
        
        $errorTemplate = new Template('login', 'error');
        $errorTemplate->AddJsEntry('{error}', $_SESSION['bb-info-login']['msg']);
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
        $this->template->AddEntry('{register_prompt}', $registerPrompt);
        $this->template->AddEntry('{register_url}', $this->serverPath . 'register');
        $this->template->AddEntry('{forgot_url}', $this->serverPath . 'forgot');
        $this->template->AddEntry('{error}', $this->error);
        
        parent::RenderPage('login');
    }
}

?>