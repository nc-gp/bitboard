<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\Database;
use App\Classes\Timezone;
use App\Classes\PageBase;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\SignIn;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Forum\Controllers\AddressBanController;
use App\Forum\Controllers\MailController;
use App\Interfaces\PageInterface;

/**
 * Activates an account from an emailed token and signs the member in.
 */
class ActivatePage extends PageBase implements PageInterface
{
    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = Translator::Get('auth.activate_page');
        $this->UrlHandler();
    }

    private function UrlHandler(): void
    {
        $parameters = $this->forumData->actionParameters;
        $token = isset($parameters[1]) && is_string($parameters[1]) ? $parameters[1] : '';
        $reset = MailController::FindToken($this->database, $token, MailController::PURPOSE_ACTIVATION);

        if (empty($reset))
        {
            SessionManager::AddInformation('login', Translator::Get('auth.activation_invalid'), true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        $userID = (int) $reset['user_id'];

        try
        {
            $this->database->BeginTransaction();
            $this->database->Query('UPDATE bit_accounts SET email_verified_at = ? WHERE id = ?', Timezone::StorageNow(), $userID);
            MailController::UseToken($this->database, (int) $reset['id']);
            $this->database->Commit();
        }
        catch (\Throwable $e)
        {
            $this->database->RollBack();
            error_log('BitBoard account activation failed: ' . $e->getMessage());
            SessionManager::AddInformation('login', Translator::Get('auth.activation_failed_generic'), true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        $account = $this->database->Query('SELECT * FROM bit_accounts WHERE id = ? LIMIT 1', $userID)->FetchArray();

        if (empty($account))
        {
            SessionManager::AddInformation('login', Translator::Get('auth.account_not_found'), true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        $rank = $this->database->Query('SELECT rank_flags FROM bit_ranks WHERE id = ?', (int) $account['rank_id'])->FetchArray();
        $account['permissions'] = $rank['rank_flags'] ?? 0;
        $blocked = AddressBanController::LoginBlock($this->database, $account, Request::Ip());

        if ($blocked !== null)
        {
            SessionManager::AddInformation('login', $blocked, true);
            UrlManager::Redirect($this->serverPath . 'login');
        }

        SignIn::RequireSecondStep($this->database, $account);
        SessionManager::Login($account);
        SessionManager::AddInformation('account', Translator::Get('auth.activation_success'), true, '53, 255, 53');
        UrlManager::Redirect($this->serverPath);
    }

    public function Do(): void
    {
        // Activation responds during construction.
    }
}
