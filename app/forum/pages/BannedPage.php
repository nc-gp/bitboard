<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\PageBase;
use App\Classes\Database;
use App\Classes\Template;
use App\Classes\UrlManager;
use App\Classes\Permissions;
use App\Classes\SessionManager;
use App\Classes\Translator;
use App\Forum\Controllers\BanController;
use App\Interfaces\PageInterface;

class BannedPage extends PageBase implements PageInterface
{
    private array $ban = [];

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = Translator::Get('banned.page_title');
        $this->UrlHandler();
    }

    private function UrlHandler()
    {
        if(!SessionManager::IsLogged() || !isset($_SESSION['bitboard_user']))
            UrlManager::Redirect(UrlManager::GetPath());

        $this->ban = BanController::GetActiveForUser($this->database, (int) $_SESSION['bitboard_user']->id);

        // Legacy Banned-rank accounts have no record but also no forum permission.
        if(empty($this->ban) && SessionManager::HasPermission(Permissions::VIEWING_FORUM))
            UrlManager::Redirect(UrlManager::GetPath());
    }

    public function Do()
    {
        $hasRecord = !empty($this->ban);
        $expiresAt = $hasRecord ? $this->ban['expires_at'] : null;

        $this->template = new Template('banned', 'banned');
        $this->template->AddEscapedEntry('{reason}', $hasRecord
            ? $this->ban['reason']
            : Translator::Get('banned.no_access'));
        $this->template->AddEscapedEntry('{expiry}', $hasRecord
            ? BanController::ExpiryLabel(is_string($expiresAt) ? $expiresAt : null)
            : Translator::Get('banned.contact_staff'));
        $this->template->AddEscapedEntry('{issuer}', $hasRecord
            ? ($this->ban['issuer_name'] ?: Translator::Get('banned.staff'))
            : Translator::Get('banned.staff'));
        $this->template->AddEscapedEntry('{logout_url}', $this->serverPath . 'logout');
        parent::RenderPage('banned');
    }
}

?>
