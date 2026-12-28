<?php

namespace Api\POST;

use Api\Classes\ApiResponse;
use Api\Classes\ApiCodes;

use App\Classes\Database;
use App\Classes\FloodControl;
use App\Classes\Mods\ModManager;
use App\Classes\SessionManager;
use App\Classes\Translator;
use App\Forum\Controllers\AuditController;

class Limits
{
    private int $code = ApiCodes::OK;
    private string $message = 'Limit settings updated!';
    private array $errors = [];

    public function __construct(Database $db, array $data)
    {
        $settings = [];

        foreach (FloodControl::SETTINGS as $setting)
            $settings[$setting['column']] = $this->ReadDelay($data, $setting['column']);

        if (!empty($this->errors))
        {
            $this->code = ApiCodes::BAD_REQUEST;
            $this->message = Translator::Get('admin.api.invalid_limits');
            return;
        }

        $db->Query(
            'UPDATE bit_settings
                SET flood_post_delay = ?, flood_search_delay = ?, flood_report_delay = ?
                WHERE settings_key = ?',
            $settings['flood_post_delay'],
            $settings['flood_search_delay'],
            $settings['flood_report_delay'],
            'core'
        );

        AuditController::Log(
            $db,
            'settings.limits',
            Translator::Get('audit_log.limit_settings_updated'),
            'settings',
            0
        );

        ModManager::Dispatch('settings.updated', [
            'user_id' => SessionManager::UserId(),
            'group' => 'limits',
            'settings' => $settings,
        ]);

        $this->message = Translator::Get('admin.api.limits_updated');
    }

    private function ReadDelay(array $data, string $key): ?int
    {
        $label = Translator::Get('admin.api.labels.' . $key);
        $value = filter_var($data[$key] ?? null, FILTER_VALIDATE_INT);

        if ($value === false)
        {
            $this->errors[$key] = Translator::Get('admin.api.must_be_whole_number', ['label' => $label]);
            return null;
        }

        if ($value < 0 || $value > FloodControl::MAX_DELAY)
        {
            $this->errors[$key] = Translator::Get('admin.api.between', ['label' => $label, 'min' => 0, 'max' => FloodControl::MAX_DELAY]);
            return null;
        }

        return $value;
    }

    public function Response(): void
    {
        $response = ['message' => $this->message];

        if (!empty($this->errors))
            $response['errors'] = $this->errors;

        ApiResponse::Generate($this->code, $response);
    }
}
