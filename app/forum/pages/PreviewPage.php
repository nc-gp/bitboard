<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\Database;
use App\Classes\HtmlSanitizer;
use App\Classes\PageBase;
use App\Classes\PageNotFoundException;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\Text;
use App\Classes\Translator;
use App\Classes\UrlManager;

use App\Forum\Controllers\MentionController;

use App\Interfaces\PageInterface;

/**
 * JSON endpoint that renders a Markdown preview with the same pipeline used
 * when a post is saved.
 */
class PreviewPage extends PageBase implements PageInterface
{
    private const MAX_CONTENT_LENGTH = 4000;

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = 'Preview';
        $this->UrlHandler();
    }

    private function Json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function UrlHandler(): void
    {
        if (!Request::IsPost())
            throw new PageNotFoundException();

        if (!SessionManager::IsLogged())
        {
            if (Request::IsAjax())
                $this->Json(['error' => 'login_required'], 401);

            UrlManager::Redirect($this->serverPath . 'login');
        }

        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
            $this->Json(['error' => 'invalid_request'], 403);

        $content = Request::Post('content');

        if (mb_strlen($content) > self::MAX_CONTENT_LENGTH)
            $this->Json(['error' => 'too_long', 'message' => Translator::Get('post.message_long')], 422);

        $html = HtmlSanitizer::Sanitize(Text::ToHtml($content));
        $html = MentionController::Link($this->database, $html);

        $this->Json(['html' => $html]);
    }

    public function Do(): void
    {
        // The preview endpoint responds during construction.
    }
}
