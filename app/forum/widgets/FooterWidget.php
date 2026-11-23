<?php

declare(strict_types=1);

namespace App\Forum\Widgets;

use App\Classes\Mods\ModManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Classes\UrlManager;

/**
 * The FooterWidget class provides methods for rendering a footer section using a template.
 */
class FooterWidget
{
    public $template;

    /**
     * Constructor to initialize a FooterWidget with a theme.
     *
     * @param bool $showCredits Whether to show the BitBoard credit line.
     */
    public function __construct(bool $showCredits = true)
    {
        $this->template = new Template('footer', 'footer');
        $this->template->AddEntry('{language}', $this->BuildLanguageSwitcher());

        if ($showCredits)
            $this->template->template .= '<div id="bb-foot">' . Template::Escape(Translator::Get('common.powered_by')) . '</div>';

        $this->template->Replace();
        $this->template = (string) ModManager::ApplyFilter('footer.content', $this->template->template);
    }

    /**
     * Build the footer language switcher from available locale files.
     */
    private function BuildLanguageSwitcher(): string
    {
        $items = '';
        $current = Translator::Locale();

        foreach (Translator::AvailableLocales() as $code => $label)
        {
            $item = new Template('footer', 'language_item');
            $item->AddEscapedEntry('{url}', UrlManager::GetPath() . 'locale/' . rawurlencode($code));
            $item->AddEscapedEntry('{code}', $code);
            $item->AddEscapedEntry('{label}', $label);
            $item->AddEscapedEntry('{active_class}', $code === $current ? ' is-active' : '');
            $item->AddEntry('{aria_current}', $code === $current ? ' aria-current="true"' : '');
            $item->Replace();
            $items .= $item->template;
        }

        $template = new Template('footer', 'language');
        $template->AddEntry('{items}', $items);
        $template->Replace();

        return $template->template;
    }
}


?>