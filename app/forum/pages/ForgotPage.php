<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\Database;
use App\Classes\EmailUtils;
use App\Classes\PageBase;
use App\Classes\PasswordResetThrottle;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Forum\Controllers\MailController;
use App\Forum\Widgets\NotifyWidget;
use App\Interfaces\PageInterface;

class ForgotPage extends PageBase implements PageInterface
{
    private string $error = '';

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = Translator::Get('auth.forgot_title');
        $this->UrlHandler();
    }

    private function UrlHandler(): void
    {
        if (SessionManager::IsLogged())
            UrlManager::Redirect($this->serverPath . 'settings');

        if (!empty($this->forumData->actionParameters[1]))
            UrlManager::Redirect($this->serverPath . 'forgot');

        if (!Request::HasPost('email'))
            return;

        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
            $this->Fail(Translator::Get('auth.invalid_request'));

        $ip = Request::Ip();

        if (PasswordResetThrottle::IsIpBlocked($this->database, $ip))
            $this->Fail(Translator::Get('auth.forgot_throttled'));

        PasswordResetThrottle::RecordAttempt($this->database, $ip);

        $email = Request::Post('email');

        if (!EmailUtils::Validate($email) || mb_strlen($email) > 64)
            $this->Fail(Translator::Get('auth.invalid_email'));

        $account = $this->database->Query('SELECT * FROM bit_accounts WHERE email = ? LIMIT 1', $email)->FetchArray();

        if (!empty($account))
        {
            MailController::AfterResponse(function () use ($account): void {
                if (empty($account['email_verified_at']) && ($this->forumData->registration_email_activation ?? true))
                    MailController::SendActivation($this->database, $this->forumData, $account);
                else
                    MailController::SendPasswordReset($this->database, $this->forumData, $account);
            });
        }

        SessionManager::AddInformation(
            'forgot',
            Translator::Get('auth.forgot_success'),
            true,
            '53, 255, 53'
        );
        UrlManager::Redirect($this->serverPath . 'forgot');
    }

    private function Fail(string $message): void
    {
        SessionManager::AddInformation('forgot', $message, true);
        UrlManager::Redirect($this->serverPath . 'forgot');
    }

    private function CheckError(): void
    {
        $info = SessionManager::GetInformation('forgot');

        if ($info === null || !isset($info['msg']))
            return;

        $message = $info['msg'];
        $rgb = $info['rgb'] ?? '255, 53, 53';
        $this->error = (new NotifyWidget($message, $rgb))->template;
        SessionManager::RemoveInformation('forgot');
    }

    public function Do(): void
    {
        $this->CheckError();

        $this->template = new Template('forgot', 'forgot');
        $this->template->AddEscapedEntry('{forum_name}', $this->forumName);
        $this->template->AddEscapedEntry('{login_url}', $this->serverPath . 'login');
        $this->template->AddEntry('{error}', $this->error);

        parent::RenderPage('forgot');
    }
}
