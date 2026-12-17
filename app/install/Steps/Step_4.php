<?php

namespace App\Install\Steps;

use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\Install\StepBase;
use App\Classes\Install\ExampleContent;
use App\Interfaces\Install\StepInterface;

use App\Classes\UsernameUtils;
use App\Classes\EmailUtils;
use App\Classes\PasswordUtils;

use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\RankController;
use App\Classes\Database;
use App\Classes\Timezone;
use Exception;

class Step_4 extends StepBase implements StepInterface
{
    private static string $error = '';

    public static function Execute()
    {
        self::$step = 4;
        self::$template = new Template('./app/install/templates/', '4', true);

        if(isset($_SESSION['bb-info-account']))
        {
            $err = new Template('./app/install/templates/other/', 'error', true);
            $err->AddJsEntry('{error}', $_SESSION['bb-info-account']['msg']);
            $err->Replace();

            self::$error = $err->template;

            SessionManager::RemoveInformation('account');
        }

        self::$template->AddEntry('{error}', self::$error);

        parent::RenderPage();
    }

    public static function Handler()
    {
        $username = isset($_POST['username']) ? $_POST['username'] : '';

        if(!UsernameUtils::Validate($username))
        {
            SessionManager::AddInformation('account', 'Username is too short! ( 4 >= )', true);
            return;
        }

        $email = isset($_POST['email']) ? $_POST['email'] : '';

        if(!EmailUtils::Validate($email))
        {
            SessionManager::AddInformation('account', 'Email is not valid. Try another one.', true);
            return;
        }

        $password = isset($_POST['password']) ? $_POST['password'] : '';

        if (!PasswordUtils::CheckLength($password))
        {
            SessionManager::AddInformation('account', 'Password is too short! ( 8 >= )', true);
            return;
        }

        if (!PasswordUtils::CheckNumber($password))
        {
            SessionManager::AddInformation('account', 'Password needs to have at least one number!', true);
            return;
        }

        if (!PasswordUtils::CheckLowercase($password))
        {
            SessionManager::AddInformation('account', 'Password needs to have at least one lowercase letter!', true);
            return;
        }

        if (!PasswordUtils::CheckUppercase($password))
        {
            SessionManager::AddInformation('account', 'Password needs to have at least one uppercase letter!', true);
            return;
        }

        require_once './app/config.php';

        try {
            $NewUserDatabase = Database::FromConfig($config);

            $adminRankID = RankController::GetIDByName($NewUserDatabase, 'Admin');

            if ($adminRankID <= 0)
                throw new Exception('The built-in Admin rank could not be found.');

            AccountController::Create(
                $NewUserDatabase,
                $_POST['username'],
                PasswordUtils::GetHash($_POST['password']),
                $_POST['email'],
                $adminRankID
            );

            $adminID = (int) $NewUserDatabase->LastInsertID();

            // The first administrator is created by the installer, so there is
            // no verification email to confirm. Mark the account verified.
            $NewUserDatabase->Query(
                'UPDATE bit_accounts SET email_verified_at = ? WHERE id = ?',
                Timezone::StorageNow(),
                $adminID
            );

            ExampleContent::SeedPosts($NewUserDatabase, $adminID);

            $NewUserDatabase->Close();
        }
        catch (Exception $e) {
            SessionManager::AddInformation('account', $e->getMessage(), true);
            return;
        }

        parent::Handler();
    }
}

?>