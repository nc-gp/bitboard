<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\AccentColor;
use App\Classes\Branding;
use App\Classes\FloodControl;
use App\Classes\Mail\SmtpClient;
use App\Classes\Mail\SmtpPassword;
use App\Classes\Mods\ModManager;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\UrlManager;
use App\Classes\Template;
use App\Classes\Timezone;
use App\Classes\Translator;
use App\Forum\Controllers\AttachmentController;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\MailController;
use App\Forum\Controllers\RegistrationController;

use Throwable;

class SettingsSection extends AdminSection
{
    public function HandleRoute(): void
    {
        if (($this->forumData->actionParameters[2] ?? '') === 'branding' && Request::IsPost())
        {
            // A preset is a submit button of the accent form that carries its own color.
            if (Request::HasPost('preset') || str_starts_with($this->PostedString('branding_action'), 'accent'))
                $this->UpdateAccent();
            else
                $this->UpdateBranding();
        }
    }

    public function Handle(): string
    {
        return $this->BuildSettings();
    }

    private function UpdateBranding(): void
    {
        $image = $this->PostedString('image');
        $action = $this->PostedString('branding_action');
        $error = '';

        if (!$this->CsrfValid() || !isset(Branding::IMAGES[$image]) || !in_array($action, ['upload', 'reset', 'mode'], true))
            $error = 'admin.errors.invalid_request';
        else
        {
            try
            {
                if ($action === 'reset')
                    Branding::Reset($this->database, $this->forumData, $image);
                elseif ($action === 'mode')
                    $error = Branding::SetMode($this->database, $image, $this->PostedString('mode'), $this->PostedString('color'));
                else
                    $error = Branding::Store($this->database, $this->forumData, $image, Request::File('branding_file'));
            }
            catch (Throwable $e)
            {
                error_log('BitBoard logo or banner update failed: ' . $e->getMessage());
                $error = 'admin.branding.store_failed';
            }
        }

        if ($error === '')
        {
            AuditController::Log($this->database, 'settings.branding', Translator::Get('audit_log.settings_branding'), 'settings', 0);
            ModManager::Dispatch('settings.updated', [
                'user_id' => SessionManager::UserId(),
                'group' => 'branding',
                'settings' => $action === 'mode'
                    ? ['image' => $image, 'mode' => $this->PostedString('mode')]
                    : ['image' => $image, 'custom' => $action === 'upload'],
            ]);
        }

        $this->Flash(
            Translator::Get($error === '' ? 'admin.branding.updated' : $error, [
                'size' => Branding::SizeLabel(),
                'pixels' => Branding::MAX_DIMENSION,
            ]),
            $error === ''
        );
        UrlManager::Redirect($this->AdminUrl('settings/branding'));
    }

    private function UpdateAccent(): void
    {
        $reset = $this->PostedString('branding_action') === 'accent_reset';
        $color = $reset ? '' : AccentColor::Normalize($this->PostedString(Request::HasPost('preset') ? 'preset' : 'accent'));
        $error = '';

        if (!$this->CsrfValid())
            $error = 'admin.errors.invalid_request';
        elseif (!$reset && $color === '')
            $error = 'admin.branding.accent_invalid';
        else
        {
            try
            {
                $this->database->Query("UPDATE bit_settings SET forum_accent = ? WHERE settings_key = 'core'", $color);
            }
            catch (Throwable $e)
            {
                error_log('BitBoard accent color update failed: ' . $e->getMessage());
                $error = 'admin.branding.accent_failed';
            }
        }

        if ($error === '')
        {
            AuditController::Log($this->database, 'settings.accent', Translator::Get('audit_log.settings_accent'), 'settings', 0);
            ModManager::Dispatch('settings.updated', [
                'user_id' => SessionManager::UserId(),
                'group' => 'branding',
                'settings' => ['accent' => $color],
            ]);
        }

        $this->Flash(Translator::Get($error === '' ? 'admin.branding.accent_updated' : $error), $error === '');
        UrlManager::Redirect($this->AdminUrl('settings/branding'));
    }

    private function BuildAccent(): string
    {
        $current = AccentColor::Normalize((string) ($this->forumData->forum_accent ?? ''));
        $presets = '';

        foreach (AccentColor::PRESETS as $name => $color)
        {
            $preset = new Template('admin/main/settings', 'branding_preset');
            $preset->AddEscapedEntry('{color}', $color);
            $preset->AddEscapedEntry('{label}', Translator::Get('admin.branding.accent_colors.' . $name));
            $preset->AddEscapedEntry('{active}', $color === $current ? 'true' : 'false');
            $preset->Replace();
            $presets .= $preset->template;
        }

        $template = new Template('admin/main/settings', 'branding_accent');
        $template->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $template->AddEscapedEntry('{accent}', $current !== '' ? $current : AccentColor::DEFAULT);
        $template->AddEntry('{reset_button}', $current !== '' ? (new Template('admin/main/settings', 'branding_accent_reset'))->template : '');
        $template->AddEntry('{presets}', $presets);
        $template->Replace();

        return $template->template;
    }

    private function BuildBrandingImages(): string
    {
        $items = '';

        foreach (Branding::IMAGES as $image => $definition)
        {
            $reset = '';
            $modes = '';
            $colorField = '';
            $mode = Branding::Mode($this->forumData, $image);
            $color = Branding::BannerColor($this->forumData);

            foreach ($definition['modes'] as $option)
                $modes .= AdminUi::Option($option, Translator::Get('admin.branding.modes.' . $option), $option === $mode);

            if (in_array('color', $definition['modes'], true))
            {
                $field = new Template('admin/main/settings', 'branding_color');
                $field->AddEscapedEntry('{color}', $color !== '' ? $color : AccentColor::DEFAULT);
                $field->Replace();
                $colorField = $field->template;
            }

            $preview = new Template('admin/main/settings', $mode === 'color' ? 'branding_preview_color' : 'branding_preview');
            $preview->AddEscapedEntry('{url}', Branding::Url($this->forumData, $image, (string) BB_THEME));
            $preview->AddEscapedEntry('{title}', Translator::Get('admin.branding.' . $image));
            $preview->AddEscapedEntry('{mode}', $mode);
            $preview->AddEscapedEntry('{color}', $color);
            $preview->Replace();

            if ($mode !== 'image' || Branding::CustomUrl($this->forumData, $image) !== '')
                $reset = (new Template('admin/main/settings', 'branding_reset'))->template;

            $item = new Template('admin/main/settings', 'branding_image');
            $item->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
            $item->AddEscapedEntry('{image}', $image);
            $item->AddEscapedEntry('{title}', Translator::Get('admin.branding.' . $image));
            $item->AddEscapedEntry('{hint}', Translator::Get('admin.branding.' . $image . '_hint'));
            $item->AddEscapedEntry('{limits}', Translator::Get('admin.branding.limits', ['size' => Branding::SizeLabel()]));
            $item->AddEntry('{preview}', $preview->template);
            $item->AddEntry('{modes}', $modes);
            $item->AddEntry('{color_field}', $colorField);
            $item->AddEntry('{reset_button}', $reset);
            $item->Replace();
            $items .= $item->template;
        }

        return $items;
    }

    private function BuildRegistrationModeOptions(string $selected): string
    {
        $options = '';

        foreach (RegistrationController::EMAIL_MODES as $mode => $label)
            $options .= AdminUi::Option($mode, Translator::Get('admin.registration_modes.' . $mode), $mode === $selected);

        return $options;
    }

    private function BuildLocaleOptions(string $selected): string
    {
        $options = '';

        foreach (Translator::AvailableLocales() as $code => $label)
            $options .= AdminUi::Option($code, $label, $code === $selected);

        return $options;
    }

    private function BuildTimezoneOptions(string $selected): string
    {
        $options = '';

        foreach (Timezone::Available() as $timezone)
        {
            $option = new Template('admin/main/settings', 'timezone_option');
            $option->AddEscapedEntry('{value}', $timezone);
            $option->Replace();
            $options .= $option->template;
        }

        return $options;
    }

    private function BuildMailTransportOptions(string $selected): string
    {
        $options = '';

        foreach (MailController::TRANSPORTS as $transport => $label)
            $options .= AdminUi::Option($transport, Translator::Get('admin.mail_transports.' . $transport), $transport === $selected);

        return $options;
    }

    private function BuildSmtpEncryptionOptions(string $selected): string
    {
        $options = '';

        foreach (SmtpClient::ENCRYPTIONS as $encryption)
            $options .= AdminUi::Option($encryption, Translator::Get('admin.smtp_encryptions.' . $encryption), $encryption === $selected);

        return $options;
    }

    private function BuildAttachmentFormatOptions(array $selected): string
    {
        $options = '';

        foreach (AttachmentController::SUPPORTED_FORMATS as $extension => $label)
        {
            $item = new Template('admin/main/settings', 'attachment_format');
            $item->AddEscapedEntry('{value}', $extension);
            $item->AddEscapedEntry('{label}', $label);
            $item->AddEntry('{checked}', in_array($extension, $selected, true) ? ' checked' : '');
            $item->Replace();
            $options .= $item->template;
        }

        return $options;
    }

    private function BuildSettings(): string
    {
        $tabs = [
            'general' => [
                Translator::Get('admin.settings_tabs.general'),
                'ti-adjustments',
                'settings',
                Translator::Get('admin.settings_tabs.general_desc'),
            ],
            'branding' => [
                Translator::Get('admin.settings_tabs.branding'),
                'ti-brush',
                'settings/branding',
                Translator::Get('admin.settings_tabs.branding_desc'),
            ],
            'avatars' => [
                Translator::Get('admin.settings_tabs.avatars'),
                'ti-photo',
                'settings/avatars',
                Translator::Get('admin.settings_tabs.avatars_desc'),
            ],
            'attachments' => [
                Translator::Get('admin.settings_tabs.attachments'),
                'ti-paperclip',
                'settings/attachments',
                Translator::Get('admin.settings_tabs.attachments_desc'),
            ],
            'registration' => [
                Translator::Get('admin.settings_tabs.registration'),
                'ti-user-plus',
                'settings/registration',
                Translator::Get('admin.settings_tabs.registration_desc'),
            ],
            'limits' => [
                Translator::Get('admin.settings_tabs.limits'),
                'ti-clock',
                'settings/limits',
                Translator::Get('admin.settings_tabs.limits_desc'),
            ],
            'mail' => [
                Translator::Get('admin.settings_tabs.mail'),
                'ti-mail',
                'settings/mail',
                Translator::Get('admin.settings_tabs.mail_desc'),
            ],
        ];

        $tab = isset($this->forumData->actionParameters[2]) && is_string($this->forumData->actionParameters[2])
            ? $this->forumData->actionParameters[2]
            : 'general';

        if (!array_key_exists($tab, $tabs))
            UrlManager::Redirect($this->AdminUrl('settings'));

        $content = new Template('admin/main/settings', $tab);

        if ($tab === 'general')
        {
            $content->AddEscapedEntry('{forum_name}', $this->forumData->forum_name);
            $content->AddEscapedEntry('{forum_desc}', $this->forumData->forum_description);
            $content->AddEntry('{forum_online}', $this->forumData->forum_online ? 'checked' : '');
            $content->AddEscapedEntry('{forum_online_msg}', $this->forumData->forum_online_msg);
            $content->AddEntry('{forum_force_login}', $this->forumData->forum_force_login ? 'checked' : '');
            $content->AddEntry('{forum_credits}', $this->forumData->forum_credits ? 'checked' : '');
            $content->AddEntry('{forum_locale_options}', $this->BuildLocaleOptions((string) ($this->forumData->forum_locale ?? 'en')));
            $content->AddEntry('{forum_timezone_options}', $this->BuildTimezoneOptions((string) ($this->forumData->forum_timezone ?? 'UTC')));
            $content->AddEscapedEntry('{forum_timezone}', (string) ($this->forumData->forum_timezone ?? 'UTC'));
        }
        elseif ($tab === 'branding')
        {
            $content->AddEntry('{accent}', $this->BuildAccent());
            $content->AddEntry('{images}', $this->BuildBrandingImages());
        }
        elseif ($tab === 'avatars')
        {
            $content->AddEntry('{avatar_uploads}', ($this->forumData->avatar_uploads ?? true) ? 'checked' : '');
            $content->AddEscapedEntry('{avatar_max_size}', max(1, (int) ($this->forumData->avatar_max_size ?? 2048)));
            $content->AddEscapedEntry('{avatar_formats}', (string) ($this->forumData->avatar_formats ?? 'jpg,png,webp,gif'));
            $content->AddEscapedEntry('{avatar_max_width}', max(0, (int) ($this->forumData->avatar_max_width ?? 0)));
            $content->AddEscapedEntry('{avatar_max_height}', max(0, (int) ($this->forumData->avatar_max_height ?? 0)));
        }
        elseif ($tab === 'attachments')
        {
            $config = AttachmentController::Config($this->forumData);
            $content->AddEntry('{attachment_uploads}', $config['enabled'] ? 'checked' : '');
            $content->AddEscapedEntry('{attachment_max_size}', $config['max_size_kb']);
            $content->AddEscapedEntry('{attachment_max_files}', $config['max_files']);
            $content->AddEntry('{attachment_format_options}', $this->BuildAttachmentFormatOptions($config['formats']));
        }
        elseif ($tab === 'limits')
        {
            foreach (FloodControl::SETTINGS as $action => $setting)
                $content->AddEscapedEntry('{' . $setting['column'] . '}', FloodControl::Delay($this->forumData, $action));
        }
        else
        {
            if ($tab === 'registration')
            {
                $terms = trim((string) ($this->forumData->registration_terms ?? ''));

                if ($terms === '')
                    $terms = 'By registering, you agree to follow the forum rules and keep your account secure.';

                $emailMode = (string) ($this->forumData->registration_email_mode ?? 'off');

                if (!array_key_exists($emailMode, RegistrationController::EMAIL_MODES))
                    $emailMode = 'off';

                $domains = RegistrationController::ParseDomains((string) ($this->forumData->registration_email_domains ?? ''));

                $content->AddEscapedEntry('{registration_terms}', $terms);
                $content->AddEntry('{registration_enabled}', ($this->forumData->registration_enabled ?? true) ? 'checked' : '');
                $content->AddEntry('{registration_email_activation}', ($this->forumData->registration_email_activation ?? true) ? 'checked' : '');
                $content->AddEscapedEntry('{registration_closed_message}', (string) ($this->forumData->registration_closed_message ?? 'Registration is currently closed. Please check back later.'));
                $content->AddEscapedEntry('{registration_min_delay}', max(0, min(60, (int) ($this->forumData->registration_min_delay ?? 3))));
                $content->AddEscapedEntry('{registration_ip_limit}', max(1, min(100, (int) ($this->forumData->registration_ip_limit ?? 5))));
                $content->AddEntry('{registration_mode_options}', $this->BuildRegistrationModeOptions($emailMode));
                $content->AddEscapedEntry('{registration_email_domains}', implode("\n", $domains));
            }
            else
            {
                $transport = (string) ($this->forumData->mail_transport ?? 'log');

                if (!array_key_exists($transport, MailController::TRANSPORTS))
                    $transport = 'log';

                $content->AddEntry('{mail_transport_options}', $this->BuildMailTransportOptions($transport));
                $content->AddEscapedEntry('{mail_from_name}', (string) ($this->forumData->mail_from_name ?? 'BitBoard'));
                $content->AddEscapedEntry('{mail_from_email}', (string) ($this->forumData->mail_from_email ?? ''));
                $content->AddEntry('{smtp_hidden}', $transport === 'smtp' ? '' : ' hidden');
                $content->AddEscapedEntry('{smtp_host}', $this->forumData->smtp_host);
                $content->AddEscapedEntry('{smtp_port}', $this->forumData->smtp_port);
                $content->AddEntry('{smtp_encryption_options}', $this->BuildSmtpEncryptionOptions($this->forumData->smtp_encryption));
                $content->AddEscapedEntry('{smtp_username}', $this->forumData->smtp_username);
                $content->AddEscapedEntry('{smtp_password_status}', Translator::Get(
                    SmtpPassword::Get() !== '' ? 'admin.settings.smtp_password_saved' : 'admin.settings.smtp_password_missing'
                ));
            }
        }

        $content->Replace();

        $wrapper = new Template('admin/main', 'settings');
        $wrapper->AddEscapedEntry('{settings_description}', $tabs[$tab][3]);
        $wrapper->AddEntry('{settings_tabs}', $this->BuildSettingsTabs($tabs, $tab));
        $wrapper->AddEntry('{settings_content}', $content->template);
        $wrapper->Replace();

        return $wrapper->template;
    }

    private function BuildSettingsTabs(array $tabs, string $current): string
    {
        $items = '';

        foreach ($tabs as $key => [$label, $icon, $route])
        {
            $item = new Template('admin/main/settings', 'tab_item');
            $item->AddEscapedEntry('{url}', $this->AdminUrl($route));
            $item->AddEscapedEntry('{label}', $label);
            $item->AddEscapedEntry('{icon}', $icon);
            $item->AddEscapedEntry('{active_class}', $key === $current ? ' is-active' : '');
            $item->AddEntry('{aria_current}', $key === $current ? ' aria-current="page"' : '');
            $item->Replace();
            $items .= $item->template;
        }

        $nav = new Template('admin/main/settings', 'tabs');
        $nav->AddEntry('{items}', $items);
        $nav->Replace();

        return $nav->template;
    }
}

?>
