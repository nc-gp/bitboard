<?php

namespace App\Install\Steps;

use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\Install\StepBase;
use App\Classes\Install\ConfigWriter;
use App\Classes\Install\ExampleContent;
use App\Interfaces\Install\StepInterface;

use App\Classes\File;

use App\Classes\Database;
use App\Classes\Timezone;
use App\Classes\Schema;
use App\Forum\Controllers\CategoryController;
use App\Forum\Controllers\ForumController;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\ThreadController;
use App\Forum\Controllers\RankController;
use App\Classes\Permissions;
use App\Classes\LoginThrottle;
use App\Forum\Controllers\PostController;
use App\Forum\Controllers\AttachmentController;
use App\Forum\Controllers\RegistrationController;
use App\Forum\Controllers\MailController;
use App\Forum\Controllers\SubForumController;
use App\Forum\Controllers\PrefixController;
use App\Forum\Controllers\NotificationController;
use App\Forum\Controllers\ReportController;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\BanController;
use App\Forum\Controllers\ForumSubscriptionController;
use App\Forum\Controllers\SubscriptionController;
use App\Forum\Controllers\ThreadReadController;
use App\Classes\Migrator;

use Exception;
use Throwable;

class Step_3 extends StepBase implements StepInterface
{
    private static string $error = '';

    public static function Execute()
    {
        self::$step = 3;
        self::$template = new Template('./app/install/templates/', '3', true);

        if(isset($_SESSION['bb-info-mysql']))
        {
            $err = new Template('./app/install/templates/other/', 'error', true);
            $err->AddJsEntry('{error}', $_SESSION['bb-info-mysql']['msg']);
            $err->Replace();

            self::$error = $err->template;

            SessionManager::RemoveInformation('mysql');
        }

        self::$template->AddEntry("{error}", self::$error);

        parent::RenderPage();
    }

    public static function Handler()
    {
        $driver = isset($_POST['driver']) && is_string($_POST['driver'])
            ? strtolower(trim($_POST['driver']))
            : 'mysql';

        if (!in_array($driver, ['mysql', 'sqlite'], true))
        {
            SessionManager::AddInformation('mysql', 'Unsupported database driver.', true);
            return;
        }

        if ($driver === 'mysql' && !extension_loaded('mysqli'))
        {
            SessionManager::AddInformation('mysql', 'The MySQLi extension is not installed on the server.', true);
            return;
        }

        if ($driver === 'sqlite' && !extension_loaded('pdo_sqlite'))
        {
            SessionManager::AddInformation('mysql', 'The PDO SQLite extension is not installed on the server.', true);
            return;
        }

        $config = [];
        $sqlitePath = null;
        $sqliteCreated = false;

        if ($driver === 'mysql')
        {
            $host = isset($_POST['host']) && is_string($_POST['host']) ? trim($_POST['host']) : '';
            $name = isset($_POST['name']) && is_string($_POST['name']) ? trim($_POST['name']) : '';
            $username = isset($_POST['username']) && is_string($_POST['username']) ? trim($_POST['username']) : '';
            $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';

            if($host === '')
            {
                SessionManager::AddInformation('mysql', 'Host can\'t be empty!', true);
                return;
            }

            if($name === '')
            {
                SessionManager::AddInformation('mysql', 'Database name can\'t be empty!', true);
                return;
            }

            if(!preg_match('/^[A-Za-z0-9_]+$/', $name))
            {
                SessionManager::AddInformation('mysql', 'Database name may only contain letters, numbers, and underscores.', true);
                return;
            }

            if($username === '')
            {
                SessionManager::AddInformation('mysql', 'Username can\'t be empty!', true);
                return;
            }

            $config = [
                'host' => $host,
                'user' => $username,
                'pass' => $password,
                'name' => $name,
            ];
        }
        else
        {
            $pathInput = isset($_POST['path']) && is_string($_POST['path']) ? trim($_POST['path']) : '';

            if ($pathInput === '')
            {
                SessionManager::AddInformation('mysql', 'SQLite database file path can\'t be empty!', true);
                return;
            }

            try
            {
                $sqlitePath = Database::SqlitePath(['driver' => 'sqlite', 'path' => $pathInput]);
            }
            catch (Throwable $e)
            {
                SessionManager::AddInformation('mysql', $e->getMessage(), true);
                return;
            }

            if (is_file($sqlitePath) && filesize($sqlitePath) > 0)
            {
                SessionManager::AddInformation('mysql', 'SQLite database file already exists and is not empty. Choose a new path or remove the existing file.', true);
                return;
            }

            $sqliteCreated = !is_file($sqlitePath);
            $config = [
                'driver' => 'sqlite',
                'path' => $pathInput,
            ];
        }

        $InstallDatabase = null;

        try {
            if ($driver === 'mysql')
            {
                $InstallDatabase = new Database($config['host'], $config['user'], $config['pass']);

                $InstallDatabase->Query('CREATE DATABASE IF NOT EXISTS ' . chr(96) . $config['name'] . chr(96));

                $InstallDatabase->SelectDatabase($config['name']);
            }
            else
            {
                $InstallDatabase = Database::FromConfig($config);
            }

            Schema::CreateTable($InstallDatabase, 'bit_settings');

            $InstallDatabase->Query('INSERT INTO bit_settings
                (settings_key,forum_name,forum_description,forum_online,forum_online_msg,forum_theme,forum_force_login,forum_credits,forum_timezone)
                VALUES (\'core\',?,?,?,?,?,?,?,?)',
                array('Forum', 'Your awesome forum', 1, 'Back soon.', 'default', 0, 1, date_default_timezone_get())
            );

            CategoryController::CreateTable($InstallDatabase);
            CategoryController::Create($InstallDatabase, 'Global', 'Everything goes here', 'world');

            ForumController::CreateTable($InstallDatabase);
            ForumController::Create($InstallDatabase, 1, 'Welcomes', 'Everyone says hello!', 'hand-stop', 1);

            SubForumController::CreateTable($InstallDatabase);
            ExampleContent::SeedBoards($InstallDatabase);

            RankController::CreateTable($InstallDatabase);
            RankController::Create($InstallDatabase, 'Admin', '<span class="rank-admin">{username}</span>', Permissions::$All, RankController::ADMIN_POSITION);
            RankController::Create($InstallDatabase, 'User', '<span style="font-weight: bold">{username}</span>', Permissions::VIEWING_FORUM | Permissions::CREATING_POSTS | Permissions::CREATING_THREADS, RankController::USER_POSITION);
            RankController::Create($InstallDatabase, 'Banned', '<span style="text-decoration: line-through">{username}</span>', 0, RankController::BANNED_POSITION);

            $adminRankID = RankController::GetIDByName($InstallDatabase, 'Admin');

            if ($adminRankID <= 0)
                throw new Exception('The built-in Admin rank could not be created.');

            AccountController::CreateTable($InstallDatabase);
            AccountController::Create($InstallDatabase, 'BitBot', '-', '-', $adminRankID, true);
            $InstallDatabase->Query('UPDATE bit_accounts SET email_verified_at = ? WHERE is_system = 1', Timezone::StorageNow());

            MailController::CreateTable($InstallDatabase);
            BanController::CreateTable($InstallDatabase);

            LoginThrottle::CreateTable($InstallDatabase);
            RegistrationController::CreateTable($InstallDatabase);
            \App\Classes\LoginProviders::CreateTable($InstallDatabase);

            ThreadController::CreateTable($InstallDatabase);
            ThreadController::Create($InstallDatabase, 1, 'Hi!', '<h2>Welcome to Bitboard!</h2><br><p>Bitboard has been successfully installed.</p><br><p>If you have any questions or need assistance, feel free to explore our issues section on github. We\'re here to make your experience with BitBoard as smooth as possible.</p><br><br><p>Thank you for choosing BitBoard. We hope you enjoy using our app to its fullest!</p>', true, false, 0, 1);

            PostController::CreateTable($InstallDatabase);
            AttachmentController::CreateTable($InstallDatabase);
            NotificationController::CreateTable($InstallDatabase);
            SubscriptionController::CreateTable($InstallDatabase);
            ReportController::CreateTable($InstallDatabase);
            AuditController::CreateTable($InstallDatabase);
            ForumSubscriptionController::CreateTable($InstallDatabase);
            ThreadReadController::CreateTable($InstallDatabase);

            PrefixController::CreateTable($InstallDatabase);
            PrefixController::Create($InstallDatabase, 'Closed', 'prclose');
            PrefixController::Create($InstallDatabase, 'Pinned', 'prpinned');

            Migrator::Run($InstallDatabase);

            ConfigWriter::Write('./app/config.php', $config);

            $InstallDatabase->Close();
        }
        catch (Throwable $e)
        {
            if ($InstallDatabase instanceof Database)
            {
                try
                {
                    $InstallDatabase->Close();
                }
                catch (Throwable $ignored)
                {
                }
            }

            if ($driver === 'sqlite' && $sqliteCreated && is_string($sqlitePath))
            {
                foreach ([$sqlitePath, $sqlitePath . '-wal', $sqlitePath . '-shm', $sqlitePath . '-journal'] as $file)
                {
                    if (is_file($file))
                        @unlink($file);
                }
            }

            SessionManager::AddInformation('mysql', $e->getMessage(), true);
            return;
        }

        parent::Handler();
    }
}

?>
