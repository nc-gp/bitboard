<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\Database;
use App\Classes\Template;
use App\Classes\PageBase;
use App\Classes\SessionManager;
use App\Classes\Translator;
use App\Classes\UrlManager;

use App\Interfaces\PageInterface;

class OfflinePage extends PageBase implements PageInterface
{
    private string $message;

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->message = trim((string) $data->forum_online_msg);
        $this->forumDesc = $this->message !== '' ? $this->message : Translator::Get('offline.page_title');
        $this->ogTitle = Translator::Get('offline.og_title', ['forum' => $this->forumName]);
        $this->ogDescription = $this->forumDesc;
        $this->UrlHandler();
    }

    private function UrlHandler()
    {
        if ($this->forumData->forum_online)
            UrlManager::Redirect($this->serverPath);

        if ($this->forumData->actionParameters[0] !== 'offline' || !empty($this->forumData->actionParameters[1]))
            UrlManager::Redirect($this->serverPath . 'offline');
    }

    private function BuildActionLink(string $url, string $icon, string $label): string
    {
        $template = new Template('offline', 'action');
        $template->AddEscapedEntry('{url}', $url);
        $template->AddEscapedEntry('{icon}', $icon);
        $template->AddEscapedEntry('{label}', $label);
        $template->Replace();

        return $template->template;
    }

    private function BuildLogoutAction(): string
    {
        $template = new Template('offline', 'logout');
        $template->AddEscapedEntry('{url}', $this->serverPath . 'logout');
        $template->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $template->AddEscapedEntry('{label}', Translator::Get('offline.log_out'));
        $template->Replace();

        return $template->template;
    }

    private function BuildAction(): string
    {
        if (!SessionManager::IsLogged())
            return $this->BuildActionLink($this->serverPath . 'login', 'login', Translator::Get('offline.staff_login'));

        if (SessionManager::IsStaff())
            return $this->BuildActionLink($this->serverPath, 'home', Translator::Get('offline.view_forum'));

        return $this->BuildLogoutAction();
    }

    public function Do()
    {
        $this->template = new Template('offline', 'main');
        $this->template->AddEscapedEntry('{forum_name}', $this->forumName);
        $this->template->AddEscapedEntry('{reason}', $this->message !== '' ? $this->message : Translator::Get('offline.default_message'));
        $this->template->AddEntry('{offline_action}', $this->BuildAction());

        parent::RenderPage('offline');
    }
}

?>