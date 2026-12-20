<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\Database;
use App\Classes\PageBase;
use App\Classes\Request;
use App\Classes\Response;
use App\Classes\SessionManager;
use App\Forum\Controllers\MentionController;
use App\Interfaces\PageInterface;

/**
 * JSON endpoint for the editor @mention autocomplete.
 */
class MentionsPage extends PageBase implements PageInterface
{
    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->Handle();
    }

    private function Handle(): void
    {
        header('X-Robots-Tag: noindex, nofollow');

        if (!SessionManager::IsLogged())
            Response::Json(['error' => 'login_required'], 401);

        $query = trim(Request::Query('q'));

        if (str_starts_with($query, '@'))
            $query = ltrim($query, '@');

        Response::Json(['users' => MentionController::Search($this->database, $query, 8)]);
    }

    public function Do(): void
    {
        // The mention endpoint responds during construction.
    }
}

?>
