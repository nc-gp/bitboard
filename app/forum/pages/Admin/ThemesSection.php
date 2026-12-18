<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\UrlManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Forum\Controllers\ThemeController;

class ThemesSection extends AdminSection
{
    public function HandleRoute(): void
    {
        $this->HandleThemeRequest();
    }

    public function Handle(): string
    {
        return $this->BuildThemes();
    }

    private function HandleThemeRequest(): void
    {
        $parameters = $this->forumData->actionParameters;
        $action = isset($parameters[2]) && is_string($parameters[2]) ? $parameters[2] : '';

        if ($action === '')
            return;

        $slug = isset($parameters[3]) && is_string($parameters[3]) ? $parameters[3] : '';

        if ($action === 'preview')
        {
            if (!ThemeController::SetPreview($slug))
            {
                $this->Flash(Translator::Get('admin.errors.theme_not_found'), false);
                UrlManager::Redirect($this->AdminUrl('themes'));
            }

            UrlManager::Redirect($this->serverPath);
        }

        if ($action === 'preview-exit')
        {
            ThemeController::ClearPreview();
            $this->Flash(Translator::Get('admin.themes.preview_mode_ended'), true);
            UrlManager::Redirect($this->AdminUrl('themes'));
        }

        if (!in_array($action, ['install', 'create', 'activate', 'delete'], true))
        {
            $this->Flash(Translator::Get('admin.errors.unknown_theme_action'), false);
            UrlManager::Redirect($this->AdminUrl('themes'));
        }

        if (!Request::IsPost())
            UrlManager::Redirect($this->AdminUrl('themes'));

        if (!$this->CsrfValid())
        {
            $this->Flash(Translator::Get('admin.errors.invalid_request'), false);
            UrlManager::Redirect($this->AdminUrl('themes'));
        }

        if ($action === 'install')
        {
            $file = isset($_FILES['theme_zip']) && is_array($_FILES['theme_zip']) ? $_FILES['theme_zip'] : [];
            $result = ThemeController::Install($file);
        }
        elseif ($action === 'create')
        {
            $name = Request::Post('theme_name');
            $slug = Request::Post('theme_slug');

            $result = ThemeController::Create(
                $name,
                $slug,
                (string) SessionManager::UserValue('username', '')
            );
        }
        elseif ($action === 'activate')
            $result = ThemeController::Activate($this->database, $slug);
        else
            $result = ThemeController::Delete($this->database, $slug);

        $this->Flash($result['message'], $result['ok']);
        UrlManager::Redirect($this->AdminUrl('themes'));
    }

    private function BuildThemes(): string
    {
        $cards = '';

        foreach (ThemeController::ListThemes($this->database) as $theme)
            $cards .= $this->BuildThemeCard($theme);

        if ($cards === '')
            $cards = '<p class="admin-category-empty">' . htmlspecialchars(Translator::Get('admin.pages.no_themes'), ENT_QUOTES, 'UTF-8') . '</p>';

        $content = new Template('admin/main', 'themes');
        $content->AddEntry('{themes}', $cards);
        $content->AddEntry('{install_form}', $this->BuildThemeInstallForm());
        $content->AddEntry('{create_form}', $this->BuildThemeCreateForm());
        $content->Replace();

        return $content->template;
    }

    private function BuildThemeCreateForm(): string
    {
        $form = new Template('admin/main/themes', 'create');
        $form->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $form->Replace();

        return $form->template;
    }

    private function BuildThemeInstallForm(): string
    {
        $form = new Template('admin/main/themes', 'install');
        $form->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $form->Replace();

        return $form->template;
    }

    private function BuildThemeCard(array $theme): string
    {
        $actions = '';

        if (!$theme['active'] && $theme['valid'])
        {
            $activate = new Template('admin/main/themes', 'activate_form');
            $activate->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
            $activate->AddEscapedEntry('{url}', $this->AdminUrl('themes/activate/' . $theme['slug']));
            $activate->Replace();
            $actions .= $activate->template;
        }

        if ($theme['valid'])
        {
            $link = new Template('admin/main/themes', $theme['preview'] ? 'preview_exit_link' : 'preview_link');
            $link->AddEscapedEntry('{url}', $theme['preview']
                ? $this->AdminUrl('themes/preview-exit')
                : $this->AdminUrl('themes/preview/' . $theme['slug']));
            $link->Replace();
            $actions .= $link->template;
        }

        if (!$theme['active'] && $theme['slug'] !== 'default')
        {
            $delete = new Template('admin/main/themes', 'delete_form');
            $delete->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
            $delete->AddEscapedEntry('{url}', $this->AdminUrl('themes/delete/' . $theme['slug']));
            $delete->AddEscapedEntry('{confirm}', Translator::Get('admin.themes.delete_confirm', ['name' => $theme['name']]));
            $delete->Replace();
            $actions .= $delete->template;
        }

        if ($theme['screenshot'] !== '')
        {
            $shot = new Template('admin/main/themes', 'screenshot');
            $shot->AddEscapedEntry('{url}', $theme['screenshot']);
            $shot->AddEscapedEntry('{name}', $theme['name']);
            $shot->Replace();
            $screenshot = $shot->template;
        }
        else
            $screenshot = (new Template('admin/main/themes', 'screenshot_empty'))->template;

        $badges = '';

        if ($theme['active'])
            $badges .= AdminUi::Badge('admin-theme-badge is-active', Translator::Get('admin.themes.active'));

        if ($theme['preview'])
            $badges .= AdminUi::Badge('admin-theme-badge is-preview', Translator::Get('admin.themes.preview'));

        if (!$theme['valid'])
            $badges .= AdminUi::Badge('admin-theme-badge is-invalid', Translator::Get('admin.themes.invalid'));

        $meta = array_filter([$theme['version'], $theme['author']]);

        $card = new Template('admin/main/themes', 'theme');
        $card->AddEscapedEntry('{name}', $theme['name']);
        $card->AddEscapedEntry('{desc}', $theme['desc'] !== '' ? $theme['desc'] : Translator::Get('admin.themes.no_description'));
        $card->AddEscapedEntry('{meta}', count($meta) > 0 ? implode(' · ', $meta) : Translator::Get('admin.themes.theme'));
        $card->AddEscapedEntry('{active_class}', $theme['active'] ? ' is-active' : '');
        $card->AddEntry('{badges}', $badges);
        $card->AddEntry('{screenshot}', $screenshot);
        $card->AddEntry('{error}', $theme['valid'] ? '' : '<p class="admin-theme-error">' . Template::Escape($theme['error']) . '</p>');
        $card->AddEntry('{actions}', $actions);
        $card->Replace();

        return $card->template;
    }
}

?>
