<?php

declare(strict_types=1);

namespace App\Forum\Widgets;

use App\Classes\Database;
use App\Classes\Mods\ModManager;
use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Classes\UrlManager;
use Throwable;

/**
 * The FooterWidget class provides methods for rendering a footer section using a template.
 */
class FooterWidget
{
    public $template;

    /**
     * @param bool $showCredits Whether to show the BitBoard credit line.
     * @param string $forumName Forum name for the logo alt text and copyright line.
     * @param Database|null $database Used to check whether registration is open.
     */
    public function __construct(bool $showCredits = true, string $forumName = 'BitBoard', ?Database $database = null)
    {
        $this->template = new Template('footer', 'footer');
        $this->template->AddEntry('{language}', $this->BuildLanguageSwitcher());
        $this->template->AddEntry('{account_links}', $this->BuildAccountLinks($database));
        $this->template->AddEntry('{credits}', $showCredits ? $this->Render('credits') : '');
        $this->template->AddEscapedEntry('{forum_name}', $forumName !== '' ? $forumName : 'BitBoard');
        $this->template->AddEscapedEntry('{year}', date('Y'));
        $this->template->Replace();
        $this->template = (string) ModManager::ApplyFilter('footer.content', $this->template->template);
    }

    /**
     * Account links: settings and log out for members, log in and (when open)
     * register for guests.
     */
    private function BuildAccountLinks(?Database $database): string
    {
        if (SessionManager::IsLogged())
        {
            $account = new Template('footer', 'account_user');
            $account->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
            $account->Replace();

            return $account->template;
        }

        $registrationEnabled = true;

        if ($database !== null)
        {
            try
            {
                $settings = $database->Query("SELECT registration_enabled FROM bit_settings WHERE settings_key = 'core'")->FetchArray();

                if (!empty($settings))
                    $registrationEnabled = (int) $settings['registration_enabled'] === 1;
            }
            catch (Throwable $e)
            {
                // Keep the register link when the setting cannot be read.
            }
        }

        $guest = new Template('footer', 'account_guest');
        $guest->AddEntry('{register_link}', $registrationEnabled
            ? '<li><a href="' . Template::Escape(UrlManager::GetPath() . 'register') . '">' . Template::Escape(Translator::Get('header.register')) . '</a></li>'
            : '');
        $guest->Replace();

        return $guest->template;
    }

    private function Render(string $name): string
    {
        $template = new Template('footer', $name);
        $template->Replace();

        return $template->template;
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