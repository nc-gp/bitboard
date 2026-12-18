<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\AdminPath;
use App\Classes\Database;
use App\Classes\ForbiddenException;
use App\Classes\PageBase;
use App\Classes\Permissions;
use App\Classes\Mods\ModManager;
use App\Classes\SessionManager;
use App\Classes\State;
use App\Classes\UrlManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Forum\Pages\Admin\AdminNav;
use App\Forum\Pages\Admin\AdminPageContext;
use App\Forum\Pages\Admin\AdminSection;
use App\Forum\Pages\Admin\AuditSection;
use App\Forum\Pages\Admin\BansSection;
use App\Forum\Pages\Admin\CategoriesSection;
use App\Forum\Pages\Admin\DashboardSection;
use App\Forum\Pages\Admin\ForumsSection;
use App\Forum\Pages\Admin\ModsSection;
use App\Forum\Pages\Admin\PrefixesSection;
use App\Forum\Pages\Admin\RanksSection;
use App\Forum\Pages\Admin\SettingsSection;
use App\Forum\Pages\Admin\ThemesSection;
use App\Forum\Pages\Admin\UsersSection;
use App\Forum\Widgets\NotifyWidget;
use App\Interfaces\PageInterface;

use Throwable;

class AdminPage extends PageBase implements PageInterface
{
    private $content = '';
    private string $adminPath = 'admin';
    private AdminPageContext $context;

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);

        $this->adminPath = AdminPath::FromSettings($this->forumData);
        Template::SetAdminUrl($this->serverPath . $this->adminPath);

        // The admin panel has its own required interface theme. It is separate
        // from front-end themes and is not listed by the theme manager.
        Template::SetTheme('_admin');

        $this->context = new AdminPageContext(
            $this->database,
            $this->forumData,
            $this->serverPath,
            $this->adminPath
        );

        $this->UrlHandler();
        $this->forumDesc = 'Admin panel';
    }

    private function CheckError()
    {
        if(!isset($_SESSION['bb-info-settings']) || !is_array($_SESSION['bb-info-settings']))
            return;

        $message = $_SESSION['bb-info-settings']['msg'] ?? '';
        $rgb = $_SESSION['bb-info-settings']['rgb'] ?? '255, 53, 53';
        $errorTemplate = new NotifyWidget($message, $rgb);
        $this->context->SetErrorHtml($errorTemplate->template);

        SessionManager::RemoveInformation('settings');
    }

    private function UrlHandler()
    {
        if(!SessionManager::IsLogged() || !SessionManager::HasPermission(Permissions::ADMIN_PANEL_ACCESS))
            UrlManager::Redirect($this->serverPath);

        $option = isset($this->forumData->actionParameters[1]) && is_string($this->forumData->actionParameters[1])
            ? $this->forumData->actionParameters[1]
            : '';

        if ($option === ModManager::ADMIN_NAMESPACE)
        {
            $this->HandleModAdminRequest();
            return;
        }

        if (in_array($option, ['settings', 'categories', 'forums', 'prefixes', 'themes'], true)
            && !SessionManager::HasPermission(Permissions::MANAGING_SETTINGS))
            UrlManager::Redirect($this->context->AdminUrl());

        if ($option === 'ranks' && !SessionManager::HasPermission(Permissions::MANAGING_ROLES))
            UrlManager::Redirect($this->context->AdminUrl());

        if ($option === 'users' && !SessionManager::HasPermission(Permissions::MANAGING_USERS))
            UrlManager::Redirect($this->context->AdminUrl());

        if ($option === 'bans' && !SessionManager::HasPermission(Permissions::MANAGING_USERS))
            UrlManager::Redirect($this->context->AdminUrl());

        if ($option === 'audit' && !SessionManager::HasPermission(Permissions::VIEWING_AUDIT_LOG))
            UrlManager::Redirect($this->context->AdminUrl());

        if ($option === 'mods' && !SessionManager::HasPermission(Permissions::MANAGING_MODS))
            UrlManager::Redirect($this->context->AdminUrl());

        $section = $this->ResolveSection($option);
        $section->HandleRoute();

        try
        {
            $this->content = $section->Handle();
        }
        catch (Throwable $e)
        {
            error_log('BitBoard admin page build failed: ' . $e->getMessage());
            $this->content = State::Error(
                Translator::Get('admin.errors.page_failed_title'),
                Translator::Get('admin.errors.page_failed_message'),
                'alert-triangle',
                'admin-page-state'
            );
        }
    }

    private function ResolveSection(string $option): AdminSection
    {
        $sections = [
            'settings' => SettingsSection::class,
            'prefixes' => PrefixesSection::class,
            'categories' => CategoriesSection::class,
            'forums' => ForumsSection::class,
            'ranks' => RanksSection::class,
            'users' => UsersSection::class,
            'bans' => BansSection::class,
            'audit' => AuditSection::class,
            'themes' => ThemesSection::class,
            'mods' => ModsSection::class,
        ];

        $class = $sections[$option] ?? DashboardSection::class;

        return new $class($this->context);
    }

    /**
     * Dispatch an admin page registered by a mod.
     */
    private function HandleModAdminRequest(): void
    {
        $parameters = is_array($this->forumData->actionParameters) ? $this->forumData->actionParameters : [];
        $slug = isset($parameters[2]) && is_string($parameters[2]) ? $parameters[2] : '';
        $segments = array_slice($parameters, 3);
        $path = implode('/', array_map(
            static fn (mixed $segment): string => is_string($segment) ? $segment : '',
            $segments
        ));

        try
        {
            $content = ModManager::DispatchAdminRoute(
                $slug,
                $path,
                $this->database,
                $this->forumData,
                $this->adminPath
            );

            if ($content === null)
            {
                $this->content = State::Error(
                    Translator::Get('admin.errors.mod_page_not_found'),
                    Translator::Get('admin.errors.mod_page_not_found_message'),
                    'alert-triangle',
                    'admin-page-state'
                );
                return;
            }

            $this->content = $content;
        }
        catch (ForbiddenException $e)
        {
            $this->content = State::Error(
                Translator::Get('admin.errors.mod_page_forbidden'),
                Translator::Get('admin.errors.mod_page_forbidden_message'),
                'lock',
                'admin-page-state'
            );
        }
        catch (Throwable $e)
        {
            error_log('BitBoard mod admin page failed: ' . $e->getMessage());
            $this->content = State::Error(
                Translator::Get('admin.errors.page_failed_title'),
                Translator::Get('admin.errors.page_failed_message'),
                'alert-triangle',
                'admin-page-state'
            );
        }
    }

    public function Do()
    {
        $this->CheckError();
        $this->template = new Template('admin', 'admin');
        $this->template->AddEscapedEntry('{admin_username}', SessionManager::UserValue('username', ''));
        $this->template->AddEntry('{admin_nav}', (new AdminNav($this->context))->Render());
        $this->template->AddEntry('{content}', $this->content);
        $this->template->AddEntry('{error}', $this->context->ErrorHtml());

        parent::RenderPage('admin');
    }
}

?>
