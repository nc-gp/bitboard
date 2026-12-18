<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\Mods\ModManager;
use App\Classes\Permissions;
use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\Translator;

/**
 * Renders the admin panel navigation.
 */
class AdminNav
{
    private AdminPageContext $context;

    public function __construct(AdminPageContext $context)
    {
        $this->context = $context;
    }

    public function Render(): string
    {
        $forumData = $this->context->ForumData();

        $sections = [
            'home' => [Translator::Get('admin.nav.dashboard'), 'ti-home', ''],
            'settings' => [Translator::Get('admin.nav.settings'), 'ti-settings', 'settings'],
            'themes' => [Translator::Get('admin.nav.themes'), 'ti-palette', 'themes'],
            'mods' => [Translator::Get('admin.nav.mods'), 'ti-plug', 'mods'],
            'categories' => [Translator::Get('admin.nav.categories'), 'ti-category', 'categories'],
            'forums' => [Translator::Get('admin.nav.forums'), 'ti-messages', 'forums'],
            'prefixes' => [Translator::Get('admin.nav.prefixes'), 'ti-tag', 'prefixes'],
            'users' => [Translator::Get('admin.nav.users'), 'ti-users', 'users'],
            'bans' => [Translator::Get('admin.nav.bans'), 'ti-gavel', 'bans'],
            'ranks' => [Translator::Get('admin.nav.ranks'), 'ti-shield', 'ranks'],
            'audit' => [Translator::Get('admin.nav.audit'), 'ti-history', 'audit'],
        ];

        if (!SessionManager::HasPermission(Permissions::MANAGING_SETTINGS))
        {
            unset(
                $sections['settings'],
                $sections['themes'],
                $sections['categories'],
                $sections['forums'],
                $sections['prefixes']
            );
        }

        if (!SessionManager::HasPermission(Permissions::MANAGING_USERS))
            unset($sections['users']);

        if (!SessionManager::HasPermission(Permissions::MANAGING_USERS))
            unset($sections['bans']);

        if (!SessionManager::HasPermission(Permissions::MANAGING_ROLES))
            unset($sections['ranks']);

        if (!SessionManager::HasPermission(Permissions::VIEWING_AUDIT_LOG))
            unset($sections['audit']);

        if (!SessionManager::HasPermission(Permissions::MANAGING_MODS))
            unset($sections['mods']);

        $option = isset($forumData->actionParameters[1]) && is_string($forumData->actionParameters[1])
            ? $forumData->actionParameters[1]
            : '';
        $current = array_key_exists($option, $sections) ? $option : ($option === ModManager::ADMIN_NAMESPACE ? '' : 'home');
        $items = '';

        foreach ($sections as $key => [$label, $icon, $route])
        {
            $item = new Template('admin', 'nav_item');
            $item->AddEscapedEntry('{url}', $this->context->AdminUrl($route));
            $item->AddEscapedEntry('{label}', $label);
            $item->AddEscapedEntry('{icon}', $icon);
            $item->AddEscapedEntry('{active_class}', $key === $current ? ' is-active' : '');
            $item->AddEntry('{aria_current}', $key === $current ? ' aria-current="page"' : '');
            $item->Replace();
            $items .= $item->template;
        }

        $parameters = is_array($forumData->actionParameters) ? $forumData->actionParameters : [];
        $modSlug = $option === ModManager::ADMIN_NAMESPACE && isset($parameters[2]) && is_string($parameters[2]) ? $parameters[2] : '';
        $modPath = $option === ModManager::ADMIN_NAMESPACE
            ? implode('/', array_map(
                static fn (mixed $segment): string => is_string($segment) ? $segment : '',
                array_slice($parameters, 3)
            ))
            : '';

        $modItems = [];

        foreach (ModManager::AdminNavItems() as $modItem)
        {
            if ($modItem['permission'] > 0 && !SessionManager::HasPermission($modItem['permission']))
                continue;

            $modItems[] = $modItem;
        }

        $activeModIndex = -1;

        if ($option === ModManager::ADMIN_NAMESPACE)
        {
            foreach ($modItems as $index => $modItem)
            {
                if ($modItem['slug'] === $modSlug && $modItem['path'] === $modPath)
                {
                    $activeModIndex = $index;
                    break;
                }
            }

            if ($activeModIndex < 0)
            {
                foreach ($modItems as $index => $modItem)
                {
                    if ($modItem['slug'] !== $modSlug)
                        continue;

                    if ($modItem['path'] === '' || str_starts_with($modPath, $modItem['path'] . '/'))
                    {
                        $activeModIndex = $index;
                        break;
                    }
                }
            }
        }

        foreach ($modItems as $index => $modItem)
        {
            $isActive = $index === $activeModIndex;

            $item = new Template('admin', 'nav_item');
            $item->AddEscapedEntry('{url}', ModManager::AdminRouteUrl($modItem['slug'], $modItem['path'], $this->context->AdminPath()));
            $item->AddEscapedEntry('{label}', $modItem['label']);
            $item->AddEscapedEntry('{icon}', $modItem['icon']);
            $item->AddEscapedEntry('{active_class}', $isActive ? ' is-active' : '');
            $item->AddEntry('{aria_current}', $isActive ? ' aria-current="page"' : '');
            $item->Replace();
            $items .= $item->template;
        }

        $nav = new Template('admin', 'nav');
        $nav->AddEntry('{items}', $items);
        $nav->Replace();

        return $nav->template;
    }
}

?>
