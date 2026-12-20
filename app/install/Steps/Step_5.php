<?php

namespace App\Install\Steps;

use Exception;

use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\AdminPath;
use App\Classes\Install\ExampleContent;
use App\Classes\Install\StepBase;
use App\Interfaces\Install\StepInterface;

use App\Classes\Database;

class Step_5 extends StepBase implements StepInterface
{
    static string $error = '';

    public static function Execute()
    {
        self::$step = 5;
        self::$template = new Template('./app/install/templates/', '5', true);

        $info = SessionManager::GetInformation('forum');

        if ($info !== null)
        {
            $err = new Template('./app/install/templates/other/', 'error', true);
            $err->AddJsEntry('{error}', $info['msg'] ?? '');
            $err->Replace();

            self::$error = $err->template;

            SessionManager::RemoveInformation('forum');
        }

        self::$template->AddEntry("{error}", self::$error);

        parent::RenderPage();
    }

    public static function Handler()
    {
        $forumName = Request::Post('name');

        if($forumName === '')
        {
            SessionManager::AddInformation('forum', 'Forum name cannot be empty.', true);
            return;
        }

        if(mb_strlen($forumName) < 2)
        {
            SessionManager::AddInformation('forum', 'Forum name must be at least 2 characters long.', true);
            return;
        }

        if(mb_strlen($forumName) > 64)
        {
            SessionManager::AddInformation('forum', 'Forum name cannot be longer than 64 characters.', true);
            return;
        }

        $forumDesc = Request::Post('description');

        if($forumDesc === '')
        {
            SessionManager::AddInformation('forum', 'Forum description cannot be empty.', true);
            return;
        }

        if(mb_strlen($forumDesc) < 2)
        {
            SessionManager::AddInformation('forum', 'Forum description must be at least 2 characters long.', true);
            return;
        }

        if(mb_strlen($forumDesc) > 256)
        {
            SessionManager::AddInformation('forum', 'Forum description cannot be longer than 256 characters.', true);
            return;
        }

        $adminPath = Request::HasPost('admin_path') ? AdminPath::Normalize(Request::Post('admin_path')) : '';

        if(!AdminPath::IsValid($adminPath))
        {
            SessionManager::AddInformation('forum', 'Admin panel path must be 3-64 characters using letters, numbers, hyphens, or underscores, and cannot match an existing page.', true);
            return;
        }

        $includeExamples = Request::RawPost('example_content') === '1';

        require_once './app/config.php';

        try {
            $db = Database::FromConfig($config);
            $db->BeginTransaction();

            try {
                $db->Query("UPDATE bit_settings SET forum_name = ?, forum_description = ?, admin_path = ? WHERE settings_key = 'core'", $forumName, $forumDesc, $adminPath);

                if ($includeExamples) {
                    $admin = $db->Query('SELECT id FROM bit_accounts WHERE is_system = 0 ORDER BY id ASC LIMIT 1')->FetchArray();
                    $adminID = (int) ($admin['id'] ?? 0);

                    if ($adminID <= 0)
                        throw new Exception('The administrator account could not be found.');

                    ExampleContent::SeedBoards($db);
                    $memberIDs = ExampleContent::SeedMembers($db);
                    ExampleContent::SeedPosts($db, $adminID, $memberIDs);
                }

                $db->Commit();
            }
            catch (Exception $e) {
                $db->RollBack();
                throw $e;
            }

            $db->Close();
        }
        catch (Exception $e) {
            SessionManager::AddInformation('forum', $e->getMessage(), true);
            return;
        }

        parent::Handler();
    }
}

?>