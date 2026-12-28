<?php

declare(strict_types=1);

namespace App\Forum\Widgets;

use App\Classes\Database;
use App\Classes\Mods\ModManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Classes\SessionManager;
use App\Classes\AvatarUtils;
use App\Classes\Branding;
use App\Classes\Permissions;
use App\Classes\UrlManager;
use App\Classes\AdminPath;

use App\Forum\Controllers\NotificationController;
use App\Forum\Controllers\PendingPostController;
use App\Forum\Controllers\ReportController;

use Throwable;

/**
 * HeaderWidget represents a widget for rendering the header section of a forum page.
 */
class HeaderWidget
{
    /**
     * @var mixed The HTML template for the header section.
     */
    public $template;

    /**
     * @var string The optional staff-only offline notice.
     */
    private string $offlineNotice = '';

    private string $previewNotice = '';

    private ?object $forumData;

    private Database $database;
    private bool $registrationEnabled = true;

    /**
     * Constructs a new HeaderWidget instance.
     *
     * @param Database database       The database instance.
     * @param string   offlineNotice  Optional staff-only offline notice.
     * @param string   previewNotice  Optional admin theme-preview notice HTML.
     * @param object|null forumData   Forum settings with the name, logo, and banner.
     */
    public function __construct(Database $database, string $offlineNotice = '', string $previewNotice = '', ?object $forumData = null)
    {
        $this->database = $database;
        $this->offlineNotice = $offlineNotice;
        $this->previewNotice = $previewNotice;
        $this->forumData = $forumData;
        $this->template = new Template('header', 'header');

        try
        {
            $settings = $this->database->Query("SELECT registration_enabled FROM bit_settings WHERE settings_key = 'core'")->FetchArray();

            if (!empty($settings))
                $this->registrationEnabled = (int) $settings['registration_enabled'] === 1;
        }
        catch (Throwable $e)
        {
            // Keep registration links visible when the setting cannot be read.
        }

        $this->Do();
    }

    /**
     * Perform the rendering logic for the header.
     */
    private function Do()
    {
        $menuTemplate = new Template('header/nav', 'menu');

        $offlineNotice = '';
        if ($this->offlineNotice !== '')
        {
            $noticeTemplate = new Template('header', 'offline_notice');
            $noticeTemplate->AddEscapedEntry('{message}', $this->offlineNotice);
            $noticeTemplate->Replace();
            $offlineNotice = $noticeTemplate->template;
        }

        $this->template->AddEntry('{offline_notice}', $offlineNotice);
        $this->template->AddEntry('{preview_notice}', $this->previewNotice);

        $settings = $this->forumData ?? (object) [];
        $logoUrl = Branding::Url($settings, 'logo', Template::GetTheme());
        $forumName = (string) ($settings->forum_name ?? 'BitBoard');
        $logo = '';

        if (Branding::Mode($settings, 'logo') !== 'none')
        {
            $logoTemplate = new Template('header', 'logo');
            $logoTemplate->AddEscapedEntry('{logo_url}', $logoUrl);
            $logoTemplate->AddEscapedEntry('{forum_name}', $forumName);
            $logoTemplate->Replace();
            $logo = $logoTemplate->template;
        }

        // With nothing to show above the navigation, that space is removed.
        $isBare = $logo === '' && Branding::Mode($settings, 'banner') === 'none';
        $this->template->AddEntry('{header_class}', $isBare ? ' class="is-bare"' : '');
        $this->template->AddEntry('{logo}', $logo);
        $this->template->AddEscapedEntry('{logo_url}', $logoUrl);
        $this->template->AddEscapedEntry('{forum_name}', $forumName);
        $this->template->AddEntry('{banner_style}', Branding::BannerStyle($settings));
        $this->template->AddEntry('{menu}', (string) ModManager::ApplyFilter('header.menu', $menuTemplate->template));

        if (SessionManager::IsLogged())
            $this->RenderLoggedUser();
        else
            $this->RenderGuest();

        $this->template->AddEntry('{csrf_token}', SessionManager::CsrfToken());
        $this->template->Replace();
        $this->template = $this->template->template;
    }

    /**
     * Render the content for a logged-in user.
     */
    private function RenderLoggedUser()
    {
        $userOptions = '';

        $userTemplate = new Template('header/nav', 'user');
        $userTemplate->AddEntry('{avatar}', AvatarUtils::GetPath((string) (SessionManager::UserValue('avatar') ?? 'default.webp')));
        $userTemplate->AddEscapedEntry('{user_id}', SessionManager::UserId());
        $userTemplate->AddEscapedEntry('{username}', SessionManager::UserValue('username', ''));
        $userTemplate->AddEntry('{notification_bell}', $this->BuildNotificationBell());
        $userTemplate->Replace();

        $userMenuTemplate = new Template('header/nav', 'user_menu');

        $reportsOption = '';
        if (SessionManager::HasPermission(Permissions::VIEWING_REPORTS))
        {
            try
            {
                $openReports = ReportController::CountOpen($this->database);
            }
            catch (Throwable $e)
            {
                error_log('BitBoard report count failed: ' . $e->getMessage());
                $openReports = 0;
            }

            $label = Translator::Get('header.reports') . ($openReports > 0 ? ' (' . $openReports . ')' : '');
            $reportsOption = '<li><a href="' . Template::Escape(UrlManager::GetPath() . 'reports/page/1') . '">'
                . Template::Escape($label) . '</a></li>' . $this->BuildPendingOption();
        }

        if(SessionManager::HasPermission(Permissions::ADMIN_PANEL_ACCESS))
        {
            $userOptions = new Template('header/nav', 'user_menu_admin_panel');
            $userOptions->AddEscapedEntry('{admin_url}', UrlManager::GetPath() . AdminPath::FromDatabase($this->database));
            $userOptions->Replace();
            $userOptions = $userOptions->template;
        }

        $this->template->AddEntry('{user}', $userTemplate->template);
        $this->template->AddEntry('{login_register}', '');
        $this->template->AddEntry('{user_menu}', (string) ModManager::ApplyFilter('header.user_menu', $userMenuTemplate->template));
        $this->template->AddEntry('{reports_option}', $reportsOption);
        $this->template->AddEntry('{user_options}', $userOptions);
    }

    /**
     * Link staff to the approval queue while a rank uses it or something waits.
     */
    private function BuildPendingOption(): string
    {
        try
        {
            if (!PendingPostController::IsInUse($this->database))
                return '';

            $waiting = PendingPostController::Count($this->database);
        }
        catch (Throwable $e)
        {
            error_log('BitBoard approval queue count failed: ' . $e->getMessage());
            return '';
        }

        return '<li><a href="' . Template::Escape(UrlManager::GetPath() . 'pending/page/1') . '">'
            . Template::Escape(Translator::Get('header.pending') . ($waiting > 0 ? ' (' . $waiting . ')' : '')) . '</a></li>';
    }

    /**
     * Render the notification bell with the unread count.
     */
    private function BuildNotificationBell(): string
    {
        try
        {
            $userID = SessionManager::UserId();
            $unread = NotificationController::CountUnread($this->database, $userID);
        }
        catch (Throwable $e)
        {
            // A notification failure must not take down every forum page.
            error_log('BitBoard notification count failed: ' . $e->getMessage());
            $unread = 0;
        }

        $template = new Template('header/nav', 'notifications');
        $template->AddEscapedEntry('{label}', $unread > 0
            ? Translator::Get('header.notifications_unread', ['count' => $unread])
            : Translator::Get('header.notifications'));
        $template->AddEscapedEntry('{badge_count}', $unread > 99 ? '99+' : $unread);
        $template->AddEntry('{badge_hidden}', $unread > 0 ? '' : ' hidden');
        $template->Replace();

        return $template->template;
    }

    /**
     * Render the content for a guest user.
     */
    private function RenderGuest()
    {
        $loginRegisterTemplate = new Template('header/nav', 'login_register');
        $registerLink = '';

        if ($this->registrationEnabled)
        {
            $link = new Template('header/nav', 'register_link');
            $link->Replace();
            $registerLink = $link->template;
        }

        $loginRegisterTemplate->AddEntry('{register_link}', $registerLink);
        $loginRegisterTemplate->Replace();

        $this->template->AddEntry('{user}', '');
        $this->template->AddEntry('{notification_bell}', '');
        $this->template->AddEntry('{login_register}', $loginRegisterTemplate->template);
    }
}

?>
