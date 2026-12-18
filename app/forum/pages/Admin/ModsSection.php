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
    public function HandleRoute(): void
    {
        $this->HandleModRequest();
    }

    public function Handle(): string
    {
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

        if (!Request::IsPost())
            UrlManager::Redirect($this->AdminUrl('mods'));

        if (!$this->CsrfValid())
        {
            $this->Flash(Translator::Get('admin.errors.invalid_request'), false);
            UrlManager::Redirect($this->AdminUrl('mods'));
        }

        if ($action === 'install')
        {
            $file = isset($_FILES['mod_zip']) && is_array($_FILES['mod_zip']) ? $_FILES['mod_zip'] : [];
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
            $file = isset($_FILES['mod_zip']) && is_array($_FILES['mod_zip']) ? $_FILES['mod_zip'] : [];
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
            $button->AddEscapedEntry('{slug}', $mod['slug']);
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
        $card->AddEntry('{settings}', $this->BuildModSettings($mod));
        $card->Replace();

        return $card->template;
    }

    private function BuildModSettings(array $mod): string
    {
        if (!$mod['valid'] || empty($mod['settings']))
            return '';

        $values = ModController::Settings($mod['slug']);
        $fields = '';

        foreach ($mod['settings'] as $field)
        {
            $key = (string) $field['key'];
            $fields .= $this->BuildModSettingField(
                $mod['slug'],
                $field,
                $values[$key] ?? $field['default']
            );
        }

        $form = new Template('admin/main/mods', 'settings');
        $form->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $form->AddEscapedEntry('{url}', $this->AdminUrl('mods/settings/' . $mod['slug']));
        $form->AddEscapedEntry('{slug}', $mod['slug']);
        $form->AddEscapedEntry('{name}', $mod['name']);
        $form->AddEntry('{fields}', $fields);
        $form->Replace();

        return $form->template;
    }

    private function BuildModSettingField(string $slug, array $field, mixed $value): string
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
        $placeholder = $type === 'password' ? Translator::Get('admin.mods.keep_secret') : '';
        $step = $inputType === 'number' ? ' step="any"' : '';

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
        $template->AddEntry('{step}', $step);
        $template->Replace();

        return $template->template;
    }
}

?>
