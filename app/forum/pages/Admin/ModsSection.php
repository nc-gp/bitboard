<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\Mods\ModManager;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\UrlManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\ModController;

class ModsSection extends AdminSection
{
    /** @var array<string, mixed>|null */
    private ?array $settingsMod = null;

    public function HandleRoute(): void
    {
        $this->HandleModRequest();
    }

    public function Handle(): string
    {
        if ($this->settingsMod !== null)
            return $this->BuildModSettingsPage($this->settingsMod);

        return $this->BuildMods();
    }

    private function HandleModRequest(): void
    {
        $parameters = $this->forumData->actionParameters;
        $action = isset($parameters[2]) && is_string($parameters[2]) ? $parameters[2] : '';

        if ($action === '')
            return;

        $slug = isset($parameters[3]) && is_string($parameters[3]) ? $parameters[3] : '';
        $modName = $slug;

        if ($slug !== '')
        {
            $inspection = ModManager::Inspect($slug);

            if (!empty($inspection['name']))
                $modName = (string) $inspection['name'];
        }

        if (!in_array($action, ['install', 'create', 'upgrade', 'enable', 'disable', 'delete', 'settings'], true))
        {
            $this->Flash(Translator::Get('admin.errors.unknown_mod_action'), false);
            UrlManager::Redirect($this->AdminUrl('mods'));
        }

        if ($action === 'settings' && !Request::IsPost())
        {
            $inspection = ModManager::Inspect($slug);

            if (!$inspection['valid'] || empty($inspection['settings']))
            {
                $this->Flash(Translator::Get('admin.errors.mod_settings_unavailable'), false);
                UrlManager::Redirect($this->AdminUrl('mods'));
            }

            $this->settingsMod = $inspection;
            return;
        }

        if (!Request::IsPost())
            UrlManager::Redirect($this->AdminUrl('mods'));

        if (!$this->CsrfValid())
        {
            $this->Flash(Translator::Get('admin.errors.invalid_request'), false);
            UrlManager::Redirect($this->AdminUrl('mods'));
        }

        if ($action === 'install')
        {
            $file = Request::File('mod_zip') ?? [];
            $result = ModController::Install($file);
        }
        elseif ($action === 'create')
        {
            $result = ModController::Create(
                Request::Post('mod_name'),
                Request::Post('mod_slug'),
                Request::Post('mod_desc'),
                Request::Post('mod_author')
            );
        }
        elseif ($action === 'upgrade')
        {
            $file = Request::File('mod_zip') ?? [];
            $result = ModController::Upgrade($slug, $file);
        }
        elseif ($action === 'settings')
            $result = ModController::SaveSettings($slug, Request::PostArray('settings'));
        elseif ($action === 'enable')
            $result = ModController::Enable($slug);
        elseif ($action === 'disable')
            $result = ModController::Disable($slug);
        else
            $result = ModController::Delete($slug);

        if ($result['ok'])
        {
            $auditName = $modName;

            if (in_array($action, ['install', 'create', 'upgrade'], true))
                $auditName = (string) ($result['name'] ?? $result['slug'] ?? Request::Post('mod_name'));

            $audit = [
                'install' => ['mod.install', 'audit_log.mod_installed'],
                'create' => ['mod.create', 'audit_log.mod_created'],
                'upgrade' => ['mod.upgrade', 'audit_log.mod_upgraded'],
                'enable' => ['mod.enable', 'audit_log.mod_enabled'],
                'disable' => ['mod.disable', 'audit_log.mod_disabled'],
                'delete' => ['mod.delete', 'audit_log.mod_deleted'],
                'settings' => ['mod.settings', 'audit_log.mod_settings_updated'],
            ];

            if (isset($audit[$action]))
                AuditController::Log(
                    $this->database,
                    $audit[$action][0],
                    Translator::Get($audit[$action][1], ['name' => $auditName !== '' ? $auditName : $slug]),
                    'mod',
                    0
                );
        }

        $this->Flash($result['message'], $result['ok']);

        if ($action === 'settings')
        {
            $inspection = ModManager::Inspect($slug);

            if ($inspection['valid'] && !empty($inspection['settings']))
                UrlManager::Redirect($this->AdminUrl('mods/settings/' . $slug));
        }

        UrlManager::Redirect($this->AdminUrl('mods'));
    }

    private function BuildMods(): string
    {
        $cards = '';

        foreach (ModManager::ListMods() as $mod)
            $cards .= $this->BuildModCard($mod);

        if ($cards === '')
            $cards = '<p class="admin-category-empty">' . htmlspecialchars(Translator::Get('admin.pages.no_mods'), ENT_QUOTES, 'UTF-8') . '</p>';

        $content = new Template('admin/main', 'mods');
        $content->AddEntry('{mods}', $cards);
        $content->AddEntry('{install_form}', $this->BuildModInstallForm());
        $content->AddEntry('{create_form}', $this->BuildModCreateForm());
        $content->Replace();

        return $content->template;
    }

    private function BuildModInstallForm(): string
    {
        $form = new Template('admin/main/mods', 'install');
        $form->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $form->Replace();

        return $form->template;
    }

    private function BuildModCreateForm(): string
    {
        $form = new Template('admin/main/mods', 'create');
        $form->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $form->Replace();

        return $form->template;
    }

    private function BuildModCard(array $mod): string
    {
        $actions = '';

        if ($mod['valid'])
        {
            $form = new Template('admin/main/mods', $mod['enabled'] ? 'disable_form' : 'enable_form');
            $form->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
            $form->AddEscapedEntry('{url}', $this->AdminUrl('mods/' . ($mod['enabled'] ? 'disable' : 'enable') . '/' . $mod['slug']));
            $form->Replace();
            $actions .= $form->template;
        }

        if ($mod['valid'] && !empty($mod['settings']))
        {
            $button = new Template('admin/main/mods', 'settings_button');
            $button->AddEscapedEntry('{url}', $this->AdminUrl('mods/settings/' . $mod['slug']));
            $button->Replace();
            $actions .= $button->template;
        }

        if (!$mod['enabled'])
        {
            $upgrade = new Template('admin/main/mods', 'upgrade');
            $upgrade->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
            $upgrade->AddEscapedEntry('{url}', $this->AdminUrl('mods/upgrade/' . $mod['slug']));
            $upgrade->Replace();
            $actions .= $upgrade->template;

            $delete = new Template('admin/main/mods', 'delete_form');
            $delete->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
            $delete->AddEscapedEntry('{url}', $this->AdminUrl('mods/delete/' . $mod['slug']));
            $delete->AddEscapedEntry('{confirm}', Translator::Get('admin.mods.delete_confirm', ['name' => $mod['name']]));
            $delete->Replace();
            $actions .= $delete->template;
        }

        $badges = '';

        if ($mod['enabled'])
            $badges .= AdminUi::Badge('admin-theme-badge is-active', Translator::Get('admin.mods.enabled'));

        if (!$mod['valid'])
            $badges .= AdminUi::Badge('admin-theme-badge is-invalid', Translator::Get('admin.themes.invalid'));

        $meta = array_filter([$mod['version'], $mod['author']]);

        $card = new Template('admin/main/mods', 'mod');
        $card->AddEscapedEntry('{name}', $mod['name']);
        $card->AddEscapedEntry('{desc}', $mod['desc'] !== '' ? $mod['desc'] : Translator::Get('admin.mods.no_description'));
        $card->AddEscapedEntry('{meta}', count($meta) > 0 ? implode(' · ', $meta) : Translator::Get('admin.mods.mod'));
        $card->AddEscapedEntry('{enabled_class}', $mod['enabled'] ? ' is-active' : '');
        $card->AddEntry('{badges}', $badges);
        $card->AddEntry('{error}', $mod['error'] !== ''
            ? '<p class="admin-theme-error">' . Template::Escape($mod['error']) . '</p>'
            : ($mod['last_error'] !== '' ? '<p class="admin-theme-error">' . Template::Escape($mod['last_error']) . '</p>' : ''));
        $card->AddEntry('{actions}', $actions);
        $card->Replace();

        return $card->template;
    }

    private function BuildModSettingsPage(array $mod): string
    {
        $values = ModController::Settings($mod['slug']);
        [$groupsHtml, $groupNav] = $this->BuildModSettingGroups($mod, $values);

        $badges = '';

        if ($mod['enabled'])
            $badges .= AdminUi::Badge('admin-theme-badge is-active', Translator::Get('admin.mods.enabled'));

        if (!$mod['valid'])
            $badges .= AdminUi::Badge('admin-theme-badge is-invalid', Translator::Get('admin.themes.invalid'));

        $meta = array_filter([$mod['version'], $mod['author']]);
        $disabledNotice = '';

        if (!$mod['enabled'])
        {
            $disabledNotice = '<p class="admin-mod-settings-notice"><i class="ti ti-info-circle" aria-hidden="true"></i> '
                . Template::Escape(Translator::Get('admin.mods.mod_disabled'))
                . '</p>';
        }

        $template = new Template('admin/main', 'mod_settings');
        $template->AddEscapedEntry('{back_url}', $this->AdminUrl('mods'));
        $template->AddEscapedEntry('{title}', Translator::Get('admin.mods.settings_title', ['name' => $mod['name']]));
        $template->AddEscapedEntry('{desc}', $mod['desc'] !== '' ? $mod['desc'] : Translator::Get('admin.mods.no_description'));
        $template->AddEscapedEntry('{meta}', count($meta) > 0 ? implode(' · ', $meta) : Translator::Get('admin.mods.mod'));
        $template->AddEntry('{badges}', $badges);
        $template->AddEntry('{error}', $mod['error'] !== ''
            ? '<p class="admin-theme-error">' . Template::Escape($mod['error']) . '</p>'
            : ($mod['last_error'] !== '' ? '<p class="admin-theme-error">' . Template::Escape($mod['last_error']) . '</p>' : ''));
        $template->AddEntry('{disabled_notice}', $disabledNotice);
        $template->AddEntry('{group_nav}', $groupNav);
        $template->AddEntry('{groups}', $groupsHtml);
        $template->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $template->AddEscapedEntry('{url}', $this->AdminUrl('mods/settings/' . $mod['slug']));
        $template->Replace();

        return $template->template;
    }

    /**
     * @param array<string, mixed> $values
     * @return array{0: string, 1: string}
     */
    private function BuildModSettingGroups(array $mod, array $values): array
    {
        $groups = isset($mod['setting_groups']) && is_array($mod['setting_groups']) ? $mod['setting_groups'] : [];
        $grouped = [];

        foreach ($groups as $group)
        {
            if (!is_array($group) || !isset($group['id'], $group['label']))
                continue;

            $grouped[(string) $group['id']] = ['group' => $group, 'fields' => []];
        }

        $ungrouped = [];

        foreach ($mod['settings'] as $field)
        {
            $groupId = isset($field['group']) && is_string($field['group']) ? $field['group'] : '';

            if ($groupId !== '' && isset($grouped[$groupId]))
                $grouped[$groupId]['fields'][] = $field;
            else
                $ungrouped[] = $field;
        }

        $sections = [];

        if ($ungrouped !== [])
        {
            $sections[] = [
                'id' => '_ungrouped',
                'label' => Translator::Get('admin.mods.general_settings'),
                'description' => '',
                'icon' => 'ti-adjustments',
                'fields' => $ungrouped,
                'plain' => $groups === [],
            ];
        }

        foreach ($grouped as $entry)
        {
            if ($entry['fields'] === [])
                continue;

            $group = $entry['group'];
            $icon = isset($group['icon']) && is_string($group['icon']) && $group['icon'] !== ''
                ? $group['icon']
                : 'ti-adjustments';

            $sections[] = [
                'id' => (string) $group['id'],
                'label' => (string) $group['label'],
                'description' => isset($group['description']) && is_string($group['description']) ? $group['description'] : '',
                'icon' => $icon,
                'fields' => $entry['fields'],
                'plain' => false,
            ];
        }

        $groupsHtml = '';
        $navItems = '';
        $showNav = count($sections) > 1;

        foreach ($sections as $section)
        {
            $fieldsHtml = '';

            foreach ($section['fields'] as $field)
            {
                $key = (string) $field['key'];
                $type = (string) $field['type'];
                $value = $values[$key] ?? $field['default'];

                $fieldsHtml .= $this->BuildModSettingField(
                    $mod['slug'],
                    $field,
                    $value,
                    $type === 'password' && (string) $value !== ''
                );
            }

            $header = '';

            if (!$section['plain'])
            {
                $headerTemplate = new Template('admin/main/mods', 'settings_group_header');
                $headerTemplate->AddEscapedEntry('{icon}', $section['icon']);
                $headerTemplate->AddEscapedEntry('{label}', $section['label']);
                $headerTemplate->AddEscapedEntry('{description}', $section['description']);
                $headerTemplate->Replace();
                $header = $headerTemplate->template;
            }

            $groupTemplate = new Template('admin/main/mods', 'settings_group');
            $groupTemplate->AddEscapedEntry('{group_id}', 'mod-settings-group-' . $section['id']);
            $groupTemplate->AddEntry('{header}', $header);
            $groupTemplate->AddEntry('{fields}', $fieldsHtml);
            $groupTemplate->Replace();
            $groupsHtml .= $groupTemplate->template;

            if ($showNav)
            {
                $navItem = new Template('admin/main/mods', 'settings_group_nav_item');
                $navItem->AddEscapedEntry('{target}', 'mod-settings-group-' . $section['id']);
                $navItem->AddEscapedEntry('{icon}', $section['icon']);
                $navItem->AddEscapedEntry('{label}', $section['label']);
                $navItem->Replace();
                $navItems .= $navItem->template;
            }
        }

        $navHtml = '';

        if ($navItems !== '')
        {
            $navTemplate = new Template('admin/main/mods', 'settings_group_nav');
            $navTemplate->AddEntry('{items}', $navItems);
            $navTemplate->Replace();
            $navHtml = $navTemplate->template;
        }

        return [$groupsHtml, $navHtml];
    }

    private function BuildModSettingField(string $slug, array $field, mixed $value, bool $secretSet = false): string
    {
        $key = (string) $field['key'];
        $id = 'mod-setting-' . $slug . '-' . $key;
        $name = 'settings[' . $key . ']';
        $type = (string) $field['type'];
        $label = (string) $field['label'];
        $hint = (string) ($field['hint'] ?? '');

        if ($type === 'checkbox')
        {
            $template = new Template('admin/main/mods', 'settings_checkbox');
            $template->AddEscapedEntry('{id}', $id);
            $template->AddEscapedEntry('{name}', $name);
            $template->AddEscapedEntry('{label}', $label);
            $template->AddEscapedEntry('{hint}', $hint);
            $template->AddEntry('{checked}', $value ? ' checked' : '');
            $template->Replace();

            return $template->template;
        }

        if ($type === 'select')
        {
            $options = '';

            foreach (($field['options'] ?? []) as $optionValue => $optionLabel)
            {
                $option = new Template('admin/main/mods', 'settings_option');
                $option->AddEscapedEntry('{value}', $optionValue);
                $option->AddEscapedEntry('{label}', $optionLabel);
                $option->AddEntry('{selected}', (string) $value === (string) $optionValue ? ' selected' : '');
                $option->Replace();
                $options .= $option->template;
            }

            $template = new Template('admin/main/mods', 'settings_select');
            $template->AddEscapedEntry('{id}', $id);
            $template->AddEscapedEntry('{name}', $name);
            $template->AddEscapedEntry('{label}', $label);
            $template->AddEscapedEntry('{hint}', $hint);
            $template->AddEntry('{options}', $options);
            $template->Replace();

            return $template->template;
        }

        if ($type === 'textarea')
        {
            $template = new Template('admin/main/mods', 'settings_textarea');
            $template->AddEscapedEntry('{id}', $id);
            $template->AddEscapedEntry('{name}', $name);
            $template->AddEscapedEntry('{label}', $label);
            $template->AddEscapedEntry('{hint}', $hint);
            $template->AddEntry('{value}', Template::Escape($value));
            $template->Replace();

            return $template->template;
        }

        $inputType = in_array($type, ['password', 'url', 'email', 'number'], true) ? $type : 'text';
        $displayValue = $type === 'password' ? '' : (string) $value;
        $placeholder = $type === 'password'
            ? Translator::Get($secretSet ? 'admin.mods.keep_secret' : 'admin.mods.secret_not_set')
            : '';
        $step = $inputType === 'number' ? ' step="any"' : '';
        $wideClass = $inputType === 'url' ? ' admin-mod-field-wide' : '';

        if ($hint !== '' && $placeholder !== '')
            $hint = $hint . ' ' . $placeholder;
        elseif ($placeholder !== '')
            $hint = $placeholder;

        $template = new Template('admin/main/mods', 'settings_field');
        $template->AddEscapedEntry('{id}', $id);
        $template->AddEscapedEntry('{name}', $name);
        $template->AddEscapedEntry('{label}', $label);
        $template->AddEscapedEntry('{type}', $inputType);
        $template->AddEscapedEntry('{value}', $displayValue);
        $template->AddEscapedEntry('{hint}', $hint);
        $template->AddEscapedEntry('{wide_class}', $wideClass);
        $template->AddEntry('{step}', $step);
        $template->Replace();

        return $template->template;
    }
}

?>
