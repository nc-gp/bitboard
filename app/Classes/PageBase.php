<?php

declare(strict_types=1);

namespace App\Classes;

use App\Classes\UrlManager;
use App\Classes\Template;
use App\Classes\Mods\ModManager;

use App\Forum\Widgets\StylesWidget;
use App\Forum\Widgets\HeaderWidget;
use App\Forum\Widgets\HeadWidget;
use App\Forum\Widgets\FooterWidget;
use App\Forum\Controllers\ThemeController;

class PageBase
{
    protected Template $template;
    protected string $forumName;
    protected string $forumDesc;
    protected string $serverPath;
    protected string $canonicalUrl = '';
    protected string $ogTitle = '';
    protected string $ogDescription = '';
    protected string $ogType = 'website';
    protected string $ogImage = '';

    protected object $forumData;

    protected Database $database;

    public function __construct(Database $db, object $data)
    {
        $this->forumName = $data->forum_name;
        $this->forumData = $data;
        $this->forumDesc = '';
        $this->database = $db;
        $this->serverPath = UrlManager::GetPath();
    }

    /**
     * Build the admin theme-preview notice for front-end pages.
     */
    private function BuildPreviewNotice(): string
    {
        $preview = ThemeController::PreviewTheme();

        if ($preview === '' || Template::GetTheme() !== $preview)
            return '';

        $adminRoot = AdminPath::FromSettings($this->forumData);
        $parameters = $this->forumData->actionParameters;

        if (($parameters[0] ?? '') === $adminRoot)
            return '';

        $metadata = ThemeController::Metadata($preview);
        $template = new Template('header', 'preview_notice');
        $template->AddEscapedEntry('{theme}', $metadata['name']);
        $template->AddEscapedEntry('{exit_url}', $this->serverPath . $adminRoot . '/themes/preview-exit');
        $template->Replace();

        return $template->template;
    }

    protected function RenderPage(string $templateCategory): void
    {
        $this->CommonSetup($templateCategory);
        $this->template->Render(true);
    }

    private function CommonSetup(string $templateCategory): void
    {
        $stylesTemplate = new StylesWidget($templateCategory);

        $ogTitle = $this->ogTitle !== '' ? $this->ogTitle : $this->forumName;
        $ogDescription = Text::Excerpt(
            $this->ogDescription !== '' ? $this->ogDescription : $this->forumDesc,
            160
        );
        $ogImage = $this->ogImage !== ''
            ? $this->ogImage
            : (Branding::Mode($this->forumData, 'logo') === 'none' ? '' : Branding::Url($this->forumData, 'logo', Template::GetTheme()));

        $metadata = [
            'description' => $ogDescription,
            'canonical' => $this->canonicalUrl,
            'site_name' => $this->forumName,
            'og_title' => $ogTitle,
            'og_description' => $ogDescription,
            'og_type' => $this->ogType,
            'og_url' => $this->canonicalUrl,
            'og_image' => $ogImage,
            'feed_url' => $this->serverPath . 'feed.xml',
        ];

        $headTemplate = new HeadWidget($this->forumName, $this->forumDesc, $stylesTemplate->Template->template . AccentColor::StyleTag($this->forumData), $metadata);

        $offlineNotice = '';
        if (!$this->forumData->forum_online && SessionManager::IsStaff())
        {
            $offlineNotice = Translator::Get('header.offline_staff');
            $offlineMessage = trim((string) ($this->forumData->forum_online_msg ?? ''));

            if ($offlineMessage !== '')
                $offlineNotice .= ' ' . $offlineMessage;
        }

        $headerTemplate = new HeaderWidget($this->database, $offlineNotice, $this->BuildPreviewNotice(), $this->forumData);
        $footerTemplate = new FooterWidget($this->forumData->forum_credits ?? true, (string) $this->forumName, $this->database, $this->forumData);

        /**
         * Here we can add more global variables in HTML.
         * Just remember we actually don't need to.
         */
        $this->template->AddEntry('{head}', $headTemplate->template);
        $this->template->AddEntry('{header}', $headerTemplate->template);
        $this->template->AddEntry('{footer}', $footerTemplate->template);
        $this->template->AddEntry('{csrf_token}', SessionManager::CsrfToken());

        // Adding global javascripts inside the page body.
        $i18nTemplate = new Template('footer', 'js_i18n');
        $i18nTemplate->AddEntry('{json}', Template::EncodeJs(Translator::Js()));
        $i18nTemplate->Replace();

        $globalJS = new Template('footer', 'end');
        $scripts = $i18nTemplate->template . $globalJS->template;
        $scripts = (string) ModManager::ApplyFilter('footer.scripts', $scripts);

        // Expose the query count only when the optional debug flag is enabled.
        if (defined('BB_DEBUG') && BB_DEBUG)
            $scripts .= "\n<!-- queries: " . (int) $this->database->query_count . " -->";

        $this->template->AddEntry('{scripts}', $scripts);
    }
}

?>