<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\Template;
use App\Classes\Translator;

/**
 * Shared HTML partial builders for admin panel sections.
 */
class AdminUi
{
    public static function Icon(string $icon): string
    {
        $template = new Template('admin/main/shared', 'icon');
        $template->AddEscapedEntry('{icon}', $icon);
        $template->Replace();

        return $template->template;
    }

    public static function Option(string $value, string $label, bool $selected): string
    {
        $template = new Template('admin/main/shared', 'option');
        $template->AddEscapedEntry('{value}', $value);
        $template->AddEscapedEntry('{label}', $label);
        $template->AddEntry('{selected}', $selected ? ' selected' : '');
        $template->Replace();

        return $template->template;
    }

    public static function Badge(string $class, string $label): string
    {
        $template = new Template('admin/main/shared', 'badge');
        $template->AddEscapedEntry('{class}', $class);
        $template->AddEscapedEntry('{label}', $label);
        $template->Replace();

        return $template->template;
    }

    public static function Button(string $form, string $label, string $class = ''): string
    {
        $template = new Template('admin/main/shared', 'button');
        $template->AddEscapedEntry('{form}', $form);
        $template->AddEscapedEntry('{label}', $label);
        $template->AddEscapedEntry('{class}', $class);
        $template->Replace();

        return $template->template;
    }

    public static function CountLabel(int $count, string $singular): string
    {
        $key = match ($singular) {
            'thread' => 'admin.counts.threads',
            'subforum' => 'admin.counts.subforums',
            'user' => 'admin.counts.users',
            'permission' => 'admin.counts.permissions',
            'post' => 'admin.counts.posts',
            'member' => 'admin.counts.members',
            'ban record' => 'admin.counts.ban_records',
            'entry' => 'admin.counts.entries',
            default => '',
        };

        if ($key !== '')
            return Translator::Choice($key, $count);

        return $count . ' ' . $singular . ($count === 1 ? '' : 's');
    }
}

?>
