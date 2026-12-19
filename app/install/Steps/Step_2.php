<?php

namespace App\Install\Steps;

use App\Classes\Template;
use App\Classes\Install\StepBase;
use App\Interfaces\Install\StepInterface;
use App\Classes\SessionManager;

class Step_2 extends StepBase implements StepInterface
{
    static string $error = '';

    public static function Execute()
    {
        self::$step = 2;
        self::$template = new Template('./app/install/templates/', '2', true);

        $phpTemplate = new Template('./app/install/templates/other/', '2_php_ok', true);
        $mysqlTemplate = new Template('./app/install/templates/other/', '2_mysql_ok', true);
        $sqliteTemplate = new Template('./app/install/templates/other/', '2_sqlite_ok', true);

        if(!version_compare(phpversion(), '8.0.0', '>='))
            $phpTemplate = new Template("./app/install/templates/other/", '2_php_bad', true);

        if(!extension_loaded("mysqli"))
            $mysqlTemplate = new Template('./app/install/templates/other/', '2_mysql_bad', true);

        if(!extension_loaded("pdo_sqlite"))
            $sqliteTemplate = new Template('./app/install/templates/other/', '2_sqlite_bad', true);

        $phpTemplate->AddEntry("{phpversion}", phpversion());
        $phpTemplate->Replace();

        self::$template->AddEntry("{php}", $phpTemplate->template);
        self::$template->AddEntry("{mysql}", $mysqlTemplate->template);
        self::$template->AddEntry("{sqlite}", $sqliteTemplate->template);

        $info = SessionManager::GetInformation('mysql');

        if ($info !== null)
        {
            $err = new Template('./app/install/templates/other/', 'error', true);
            $err->AddJsEntry('{error}', $info['msg'] ?? '');
            $err->Replace();

            self::$error = $err->template;

            SessionManager::RemoveInformation('mysql');
        }

        self::$template->AddEntry("{error}", self::$error);

        parent::RenderPage();
    }

    public static function Handler()
    {
        if (!version_compare(phpversion(), '8.0.0', '>='))
        {
            SessionManager::AddInformation('mysql', 'PHP 8.0 or newer is required!', true);
            return;
        }

        if (!extension_loaded('mysqli') && !extension_loaded('pdo_sqlite'))
        {
            SessionManager::AddInformation('mysql', 'Either the MySQLi or PDO SQLite extension is required!', true);
            return;
        }

        parent::Handler();
    }
}

?>