<?php

namespace App\Forum\Pages;

use App\Classes\PageBase;
use App\Classes\Database;
use App\Classes\Template;
use App\Classes\Translator;
use App\Interfaces\PageInterface;

class _404Page extends PageBase implements PageInterface
{
    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = Translator::Get('errors.not_found');
    }

    public function Do()
    {
        http_response_code(404);
        $this->template = new Template('404', '404');
        parent::RenderPage('404');
    }
}

?>