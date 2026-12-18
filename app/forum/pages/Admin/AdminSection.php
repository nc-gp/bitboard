<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\Database;

/**
 * Base class for admin panel sections.
 */
abstract class AdminSection
{
    protected AdminPageContext $context;
    protected Database $database;
    protected object $forumData;
    protected string $serverPath;
    protected string $adminPath;

    public function __construct(AdminPageContext $context)
    {
        $this->context = $context;
        $this->database = $context->Database();
        $this->forumData = $context->ForumData();
        $this->serverPath = $context->ServerPath();
        $this->adminPath = $context->AdminPath();
    }

    /**
     * Handle path-triggered actions (for example previews, exports, or mod actions).
     */
    public function HandleRoute(): void
    {
    }

    /**
     * Handle POST submissions and render the section content.
     */
    abstract public function Handle(): string;

    protected function AdminUrl(string $suffix = ''): string
    {
        return $this->context->AdminUrl($suffix);
    }

    protected function PostedID(string $field): int
    {
        return $this->context->PostedID($field);
    }

    protected function PostedString(string $field): string
    {
        return $this->context->PostedString($field);
    }

    protected function AdminError(string $message): void
    {
        $this->context->SetError($message);
    }

    protected function CsrfValid(): bool
    {
        return $this->context->CsrfValid();
    }

    protected function Flash(string $message, bool $success): void
    {
        $this->context->Flash($message, $success);
    }
}

?>
