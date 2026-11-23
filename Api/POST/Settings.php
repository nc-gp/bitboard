<?php

namespace Api\POST;

use Api\Classes\ApiResponse;
use Api\Classes\ApiCodes;

use App\Classes\Database;
use App\Classes\Mods\ModManager;
use App\Classes\SessionManager;
use App\Classes\Timezone;
use App\Classes\Translator;
use App\Forum\Controllers\AuditController;

class Settings
{
    private int $code = ApiCodes::OK;
    private string $message = 'Settings updated!';
    private array $errors = [];

    public function __construct(Database $db, array $data)
    {
        $forumName = $this->ReadString($data, 'forumname', 2, 64, Translator::Get('admin.api.labels.forum_name'));
        $forumDesc = $this->ReadString($data, 'forumdesc', 2, 256, Translator::Get('admin.api.labels.forum_description'));
        $forumOnlineMsg = $this->ReadString($data, 'forumonline', 0, 1024, Translator::Get('admin.api.labels.offline_message'));

        $forumOnline = $this->ReadBoolean($data, 'online', Translator::Get('admin.api.labels.online_flag'));
        $forumForceLogin = $this->ReadBoolean($data, 'forum_force_login', Translator::Get('admin.api.labels.force_login_flag'));
        $forumCredits = $this->ReadBoolean($data, 'forum_credits', Translator::Get('admin.api.labels.credits_flag'));

        $existing = $db->Query("SELECT forum_locale, forum_timezone FROM bit_settings WHERE settings_key = 'core'")->FetchArray();
        $defaultLocale = (string) ($existing['forum_locale'] ?? 'en');
        $forumLocale = array_key_exists('forum_locale', $data) && is_string($data['forum_locale'])
            ? trim($data['forum_locale'])
            : $defaultLocale;

        $defaultTimezone = (string) ($existing['forum_timezone'] ?? 'UTC');
        $forumTimezone = array_key_exists('forum_timezone', $data) && is_string($data['forum_timezone'])
            ? trim($data['forum_timezone'])
            : $defaultTimezone;

        if (!Translator::Exists($forumLocale))
            $this->errors['forum_locale'] = Translator::Get('admin.api.unsupported_language');

        if (!Timezone::IsValid($forumTimezone))
            $this->errors['forum_timezone'] = Translator::Get('admin.api.invalid_timezone');

        if(!empty($this->errors))
        {
            $this->code = ApiCodes::BAD_REQUEST;
            $this->message = Translator::Get('admin.api.invalid_settings');
            return;
        }

        $db->Query(
            "UPDATE bit_settings SET forum_name = ?, forum_description = ?, forum_online_msg = ?, forum_online = ?, forum_force_login = ?, forum_credits = ?, forum_locale = ?, forum_timezone = ? WHERE settings_key = 'core'",
            $forumName,
            $forumDesc,
            $forumOnlineMsg,
            $forumOnline,
            $forumForceLogin,
            $forumCredits,
            $forumLocale,
            $forumTimezone
        );

        AuditController::Log(
            $db,
            'settings.update',
            Translator::Get('audit_log.settings_updated', ['name' => $forumName]),
            'settings',
            0
        );

        ModManager::Dispatch('settings.updated', [
            'user_id' => SessionManager::UserId(),
            'group' => 'general',
            'settings' => [
                'forum_name' => $forumName,
                'forum_description' => $forumDesc,
                'forum_online_msg' => $forumOnlineMsg,
                'forum_online' => $forumOnline,
                'forum_force_login' => $forumForceLogin,
                'forum_credits' => $forumCredits,
                'forum_locale' => $forumLocale,
                'forum_timezone' => $forumTimezone,
            ],
        ]);

        $this->message = Translator::Get('admin.api.settings_updated');
    }

    private function ReadString(array $data, string $key, int $minimum, int $maximum, string $label): ?string
    {
        if(!array_key_exists($key, $data) || !is_string($data[$key]))
        {
            $this->errors[$key] = Translator::Get('admin.api.must_be_string', ['label' => $label]);
            return null;
        }

        $value = trim($data[$key]);
        $length = mb_strlen($value);

        if($minimum > 0 && $length < $minimum)
        {
            $this->errors[$key] = Translator::Get('admin.api.at_least', ['label' => $label, 'min' => $minimum]);
            return null;
        }

        if($length > $maximum)
        {
            $this->errors[$key] = Translator::Get('admin.api.max_length', ['label' => $label, 'max' => $maximum]);
            return null;
        }

        return $value;
    }

    private function ReadBoolean(array $data, string $key, string $label): ?int
    {
        if(!array_key_exists($key, $data))
            return 0;

        $value = $data[$key];

        if(is_bool($value))
            return $value ? 1 : 0;

        if(is_int($value))
        {
            if($value === 1)
                return 1;

            if($value === 0)
                return 0;
        }

        if(is_string($value))
        {
            $value = strtolower(trim($value));

            if(in_array($value, array('1', 'true', 'on', 'yes'), true))
                return 1;

            if(in_array($value, array('0', 'false', 'off', 'no', ''), true))
                return 0;
        }

        $this->errors[$key] = Translator::Get('admin.api.must_be_boolean', ['label' => $label]);
        return null;
    }

    public function Response(): void
    {
        $response = ['message' => $this->message];

        if(!empty($this->errors))
            $response['errors'] = $this->errors;

        ApiResponse::Generate($this->code, $response);
    }
}

?>
