<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\Database;
use App\Classes\PageBase;
use App\Classes\State;
use App\Classes\Template;
use App\Classes\Translator;
use App\Interfaces\PageInterface;

class _403Page extends PageBase implements PageInterface
{
    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = Translator::Get('errors.forbidden');
    }

    public function Do()
    {
        http_response_code(403);

        $this->template = new Template('403', '403');
        $this->template->AddEntry('{state}', State::Error(
            Translator::Get('errors.forbidden'),
            Translator::Get('errors.forbidden_message')
        ));

        parent::RenderPage('403');
    }
}

?>
