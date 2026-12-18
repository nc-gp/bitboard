<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\Database;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Forum\Widgets\NotifyWidget;

/**
 * Shared state and request helpers for admin panel sections.
 */
class AdminPageContext
{
    private Database $database;
    private object $forumData;
    private string $serverPath;
    private string $adminPath;
    private string $error = '';

    public function __construct(Database $database, object $forumData, string $serverPath, string $adminPath)
    {
        $this->database = $database;
        $this->forumData = $forumData;
        $this->serverPath = $serverPath;
        $this->adminPath = $adminPath;
    }

    public function Database(): Database
    {
        return $this->database;
    }

    public function ForumData(): object
    {
        return $this->forumData;
    }

    public function ServerPath(): string
    {
        return $this->serverPath;
    }

    public function AdminPath(): string
    {
        return $this->adminPath;
    }

    /**
     * Build a URL under the configured admin segment.
     */
    public function AdminUrl(string $suffix = ''): string
    {
        if ($suffix === '')
            return $this->serverPath . $this->adminPath;

        if (str_starts_with($suffix, '?'))
            return $this->serverPath . $this->adminPath . $suffix;

        return $this->serverPath . $this->adminPath . '/' . ltrim($suffix, '/');
    }

    public function PostedID(string $field): int
    {
        return Request::PostInt($field, 0) ?? 0;
    }

    public function PostedString(string $field): string
    {
        return Request::Post($field);
    }

    public function CsrfValid(): bool
    {
        return SessionManager::ValidateCsrfToken(Request::CsrfToken());
    }

    public function SetError(string $message): void
    {
        $this->error = (new NotifyWidget($message, '255, 53, 53'))->template;
    }

    public function SetErrorHtml(string $html): void
    {
        $this->error = $html;
    }

    public function ErrorHtml(): string
    {
        return $this->error;
    }

    public function Flash(string $message, bool $success): void
    {
        SessionManager::AddInformation(
            'settings',
            $message,
            false,
            $success ? '53, 255, 53' : '255, 53, 53'
        );
    }
}

?>
