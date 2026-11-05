<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\Database;
use App\Classes\PageBase;
use App\Classes\PasswordUtils;
use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Forum\Controllers\MailController;
use App\Forum\Widgets\NotifyWidget;
use App\Interfaces\PageInterface;

class ResetPage extends PageBase implements PageInterface
{
    private string $token = '';
    private array $reset = [];
    private string $error = '';

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = Translator::Get('auth.reset_title');
        $this->UrlHandler();
    }

    private function UrlHandler(): void
    {
        if (SessionManager::IsLogged())
            UrlManager::Redirect($this->serverPath . 'settings');

        $parameters = $this->forumData->actionParameters;
        $this->token = isset($parameters[1]) && is_string($parameters[1]) ? $parameters[1] : '';
        $this->reset = MailController::FindToken($this->database, $this->token, MailController::PURPOSE_RESET);

        if (empty($this->reset))
        {
            SessionManager::AddInformation('forgot', Translator::Get('auth.reset_invalid_link'), true);
            UrlManager::Redirect($this->serverPath . 'forgot');
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST')
            return;

        if (!SessionManager::ValidateCsrfToken($_POST['csrf_token'] ?? ''))
        {
            $this->error = Translator::Get('auth.invalid_request');
            return;
        }

        $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
        $confirm = isset($_POST['password_confirm']) && is_string($_POST['password_confirm']) ? $_POST['password_confirm'] : '';

        if (!PasswordUtils::IsValid($password))
        {
            $this->error = Translator::Get('auth.password_policy');
            return;
        }

        if ($password !== $confirm)
        {
            $this->error = Translator::Get('auth.password_mismatch');
            return;
        }

        try
        {
            $this->database->BeginTransaction();
            $this->database->Query('UPDATE bit_accounts SET pass = ?, email_verified_at = NOW() WHERE id = ?',
                PasswordUtils::GetHash($password),
                (int) $this->reset['user_id']
            );
            MailController::InvalidateTokens($this->database, (int) $this->reset['user_id']);
            $this->database->Commit();
        }
        catch (\Throwable $e)
        {
            $this->database->RollBack();
            error_log('BitBoard password reset failed: ' . $e->getMessage());
            $this->error = Translator::Get('auth.reset_failed');
            return;
        }

        SessionManager::AddInformation('login', Translator::Get('auth.reset_success'), true, '53, 255, 53');
        UrlManager::Redirect($this->serverPath . 'login');
    }

    public function Do(): void
    {
        $error = '';

        if ($this->error !== '')
        {
            $error = (new NotifyWidget($this->error, '255, 53, 53'))->template;
        }

        $this->template = new Template('reset', 'reset');
        $this->template->AddEscapedEntry('{forum_name}', $this->forumName);
        $this->template->AddEscapedEntry('{reset_intro}', Translator::Get('auth.reset_intro', ['forum' => $this->forumName]));
        $this->template->AddEscapedEntry('{token}', $this->token);
        $this->template->AddEscapedEntry('{action_url}', $this->serverPath . 'reset/' . $this->token);
        $this->template->AddEntry('{error}', $error);

        parent::RenderPage('reset');
    }
}
