<?php

namespace App\Install\Steps;

use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\Install\StepBase;
use App\Interfaces\Install\StepInterface;

use App\Classes\File;

use App\Classes\Database;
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

        $config = array(
            'host' => $host,
            'user' => $username,
            'pass' => $password,
            'name' => $name
        );

        $configFile = new File('./app/config.php');
        $data = '<?php' . "\n\n";
        $data .= '$config["host"] = ' . var_export($config['host'], true) . ';' . "\n";
        $data .= '$config["user"] = ' . var_export($config['user'], true) . ';' . "\n";
        $data .= '$config["pass"] = ' . var_export($config['pass'], true) . ';' . "\n";
        $data .= '$config["name"] = ' . var_export($config['name'], true) . ';' . "\n\n?>";
        $configFile->UpdateData($data);
        $configFile->Save();

        try {
            $InstallDatabase = new Database($config['host'], $config['user'], $config['pass']);

            $InstallDatabase->Query('CREATE DATABASE IF NOT EXISTS `' . $config['name'] . '`');

            $InstallDatabase->SelectDatabase($config['name']);

            $InstallDatabase->Query('CREATE TABLE IF NOT EXISTS bit_settings (
                settings_key VARCHAR(32) NOT NULL DEFAULT \'core\' PRIMARY KEY,
                forum_name VARCHAR(64) NOT NULL,
                forum_description VARCHAR(256) NOT NULL,
                forum_online TINYINT(1) NOT NULL,
                forum_online_msg VARCHAR(1024) NOT NULL,
                forum_theme VARCHAR(64) NOT NULL,
                forum_locale VARCHAR(8) NOT NULL DEFAULT \'en\',
                forum_timezone VARCHAR(64) NOT NULL DEFAULT \'UTC\',
                forum_force_login TINYINT(1) NOT NULL,
                forum_credits TINYINT(1) NOT NULL DEFAULT 1,
                avatar_uploads TINYINT(1) NOT NULL DEFAULT 1,
                avatar_max_size INT(6) NOT NULL DEFAULT 2048,
                avatar_formats VARCHAR(64) NOT NULL DEFAULT \'jpg,png,webp,gif\',
                avatar_max_width INT(6) NOT NULL DEFAULT 0,
                avatar_max_height INT(6) NOT NULL DEFAULT 0,
                admin_path VARCHAR(64) NOT NULL DEFAULT \'admin\',
                registration_terms VARCHAR(2000) NOT NULL DEFAULT \'By registering, you agree to follow the forum rules and keep your account secure.\',
                registration_enabled TINYINT(1) NOT NULL DEFAULT 1,
                registration_closed_message VARCHAR(255) NOT NULL DEFAULT \'Registration is currently closed. Please check back later.\',
                registration_min_delay INT(6) NOT NULL DEFAULT 3,
                registration_ip_limit INT(6) NOT NULL DEFAULT 5,
                registration_email_mode VARCHAR(16) NOT NULL DEFAULT \'off\',
                registration_email_domains VARCHAR(1000) NOT NULL DEFAULT \'gmail.com,outlook.com,hotmail.com,yahoo.com,icloud.com,protonmail.com\',
                attachment_uploads TINYINT(1) NOT NULL DEFAULT 1,
                attachment_max_size INT(6) NOT NULL DEFAULT 5120,
                attachment_max_files INT(6) NOT NULL DEFAULT 5,
                attachment_formats VARCHAR(255) NOT NULL DEFAULT \'jpg,png,gif,webp,pdf,txt,zip\',
                mail_transport VARCHAR(16) NOT NULL DEFAULT \'log\',
                mail_from_name VARCHAR(64) NOT NULL DEFAULT \'BitBoard\',
                mail_from_email VARCHAR(128) NOT NULL DEFAULT \'\'
            )');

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

            RankController::CreateTable($InstallDatabase);
            RankController::Create($InstallDatabase, 'Admin', '<span class="rank-admin">{username}</span>', Permissions::$All, RankController::ADMIN_POSITION);
            RankController::Create($InstallDatabase, 'User', '<span style="font-weight: bold">{username}</span>', Permissions::VIEWING_FORUM | Permissions::CREATING_POSTS | Permissions::CREATING_THREADS, RankController::USER_POSITION);
            RankController::Create($InstallDatabase, 'Banned', '<span style="text-decoration: line-through">{username}</span>', 0, RankController::BANNED_POSITION);

            $adminRankID = RankController::GetIDByName($InstallDatabase, 'Admin');

            if ($adminRankID <= 0)
                throw new Exception('The built-in Admin rank could not be created.');

            AccountController::CreateTable($InstallDatabase);
            AccountController::Create($InstallDatabase, 'BitBot', '-', '-', $adminRankID, true);
            $InstallDatabase->Query('UPDATE bit_accounts SET email_verified_at = NOW() WHERE is_system = 1');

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

            $InstallDatabase->Close();
        }
        catch (Exception $e)
        {
            SessionManager::AddInformation('mysql', $e->getMessage(), true);
            return;
        }

        parent::Handler();
    }
}

?>
