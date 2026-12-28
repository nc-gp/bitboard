<?php

namespace Api\POST;

use Api\Classes\ApiResponse;
use Api\Classes\ApiCodes;

use App\Classes\Database;
use App\Classes\SessionManager;
use App\Classes\Translator;
use App\Forum\Controllers\MailController;
use App\Forum\Structs\ForumDataStruct;

/**
 * Sends a test message to the signed-in administrator using the saved settings.
 */
class MailTest
{
    private int $code = ApiCodes::OK;
    private string $message;

    public function __construct(Database $db, array $data)
    {
        $settings = new ForumDataStruct($db->Query("SELECT * FROM bit_settings WHERE settings_key = 'core'")->FetchArray());
        $email = (string) SessionManager::UserValue('email', '');
        $error = MailController::SendTest($settings, $email);

        if ($error !== null)
        {
            $this->code = ApiCodes::BAD_REQUEST;
            $this->message = $error;
            return;
        }

        $this->message = Translator::Get(
            $settings->mail_transport === 'log' ? 'admin.api.mail_test_logged' : 'admin.api.mail_test_sent',
            ['email' => $email]
        );
    }

    public function Response(): void
    {
        ApiResponse::Generate($this->code, ['message' => $this->message]);
    }
}
