<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\PageBase;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\UrlManager;
use App\Classes\Database;
use App\Classes\Mods\ModManager;

use App\Forum\Controllers\ViewingController;

use App\Interfaces\PageInterface;

class LogoutPage extends PageBase implements PageInterface
{
    public function __construct(Database $database, object $data)
    {
        parent::__construct($database, $data);
    }

    public function Do()
    {
        if(!SessionManager::IsLogged() || SessionManager::User() === null)
            UrlManager::Redirect($this->serverPath);

        if(!Request::IsPost() || !SessionManager::ValidateCsrfToken(Request::CsrfToken()))
            UrlManager::Redirect($this->serverPath);

        ViewingController::Clear($this->database, SessionManager::UserId());

        ModManager::Dispatch('user.logout', [
            'user_id' => SessionManager::UserId(),
            'username' => (string) SessionManager::UserValue('username', ''),
        ]);

        SessionManager::Delete();
        UrlManager::Redirect($this->serverPath);
    }
}

?>