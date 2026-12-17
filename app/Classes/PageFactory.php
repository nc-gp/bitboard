<?php

declare(strict_types=1);

namespace App\Classes;

use App\Classes\Mods\ModManager;
use App\Forum\Pages\_403Page;
use App\Forum\Pages\_404Page;

class PageFactory
{
    /**
     * Create a page instance based on the given page name.
     */
    public static function CreatePage(string $pageName, Database $database, object $data): object
    {
        if ($pageName === 'mod')
        {
            try
            {
                // Routes are registered only by enabled mods during boot.
                if (ModManager::DispatchPage($database, $data))
                    return new \stdClass();
            }
            catch (ForbiddenException $e)
            {
                return self::RenderErrorPage(new _403Page($database, $data));
            }
            catch (PageNotFoundException $e)
            {
                return self::RenderErrorPage(new _404Page($database, $data));
            }

            return self::RenderErrorPage(new _404Page($database, $data));
        }

        if (preg_match('/^[a-z0-9_]+$/', $pageName) !== 1)
            return self::RenderErrorPage(new _404Page($database, $data));

        $className = 'App\Forum\Pages\\' . ucfirst($pageName) . 'Page';

        if (class_exists($className))
        {
            try
            {
                $page = new $className($database, $data);
                $page->Do();
                return $page;
            }
            catch (ForbiddenException $e)
            {
                return self::RenderErrorPage(new _403Page($database, $data));
            }
            catch (PageNotFoundException $e)
            {
                return self::RenderErrorPage(new _404Page($database, $data));
            }
        }

        return self::RenderErrorPage(new _404Page($database, $data));
    }

    private static function RenderErrorPage(object $page): object
    {
        $page->Do();
        return $page;
    }
}

?>
