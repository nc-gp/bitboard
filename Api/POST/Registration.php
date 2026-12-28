<?php

namespace Api\POST;

use Api\Classes\ApiResponse;
use Api\Classes\ApiCodes;

use App\Classes\Database;
use App\Classes\Mods\ModManager;
use App\Classes\SessionManager;
use App\Classes\Translator;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\RegistrationController;

class Registration
{
    private int $code = ApiCodes::OK;
    private string $message = 'Registration settings updated!';
    private array $errors = [];

    public function __construct(Database $db, array $data)
    {
        $terms = $this->ReadString($data, 'registration_terms', 10, 2000, Translator::Get('admin.api.labels.registration_terms'));
        $enabled = $this->ReadBoolean($data, 'registration_enabled', Translator::Get('admin.api.labels.registration_enabled'));
        $emailActivation = $this->ReadBoolean($data, 'registration_email_activation', Translator::Get('admin.api.labels.registration_email_activation'));
        $closedMessage = $this->ReadString($data, 'registration_closed_message', 0, 255, Translator::Get('admin.api.labels.registration_closed'));
        $minimumDelay = $this->ReadInteger($data, 'registration_min_delay', 0, 60, Translator::Get('admin.api.labels.registration_min_delay'));
        $ipLimit = $this->ReadInteger($data, 'registration_ip_limit', 1, 100, Translator::Get('admin.api.labels.registration_ip_limit'));
        $emailMode = $this->ReadMode($data);
        $rawDomains = $this->ReadString($data, 'registration_email_domains', 0, 1000, Translator::Get('admin.api.labels.registration_email_domains'));
        $domains = RegistrationController::NormalizeDomains($rawDomains ?? '');

        if ($emailMode !== null && $emailMode !== 'off' && $domains === '')
            $this->errors['registration_email_domains'] = Translator::Get('admin.api.registration_domains_none');

        if (!empty($this->errors))
        {
            $this->code = ApiCodes::BAD_REQUEST;
            $this->message = Translator::Get('admin.api.invalid_registration');
            return;
        }

        $db->Query(
            'UPDATE bit_settings
                SET registration_terms = ?, registration_enabled = ?, registration_email_activation = ?, registration_closed_message = ?,
                    registration_min_delay = ?, registration_ip_limit = ?,
                    registration_email_mode = ?, registration_email_domains = ?
                WHERE settings_key = ?',
            $terms,
            $enabled,
            $emailActivation,
            $closedMessage,
            $minimumDelay,
            $ipLimit,
            $emailMode,
            $domains,
            'core'
        );

        AuditController::Log(
            $db,
            'settings.registration',
            Translator::Get('audit_log.registration_settings_updated'),
            'settings',
            0
        );

        ModManager::Dispatch('settings.updated', [
            'user_id' => SessionManager::UserId(),
            'group' => 'registration',
            'settings' => [
                'registration_terms' => $terms,
                'registration_enabled' => $enabled,
                'registration_email_activation' => $emailActivation,
                'registration_closed_message' => $closedMessage,
                'registration_min_delay' => $minimumDelay,
                'registration_ip_limit' => $ipLimit,
                'registration_email_mode' => $emailMode,
                'registration_email_domains' => $domains,
            ],
        ]);

        $this->message = Translator::Get('admin.api.registration_updated');
    }

    private function ReadString(array $data, string $key, int $minimum, int $maximum, string $label): ?string
    {
        if (!array_key_exists($key, $data) || !is_string($data[$key]))
        {
            $this->errors[$key] = Translator::Get('admin.api.must_be_string', ['label' => $label]);
            return null;
        }

        $value = trim($data[$key]);
        $length = mb_strlen($value);

        if ($minimum > 0 && $length < $minimum)
        {
            $this->errors[$key] = Translator::Get('admin.api.at_least', ['label' => $label, 'min' => $minimum]);
            return null;
        }

        if ($length > $maximum)
        {
            $this->errors[$key] = Translator::Get('admin.api.max_length', ['label' => $label, 'max' => $maximum]);
            return null;
        }

        return $value;
    }

    private function ReadInteger(array $data, string $key, int $minimum, int $maximum, string $label): ?int
    {
        if (!array_key_exists($key, $data) || !is_numeric($data[$key]))
        {
            $this->errors[$key] = Translator::Get('admin.api.must_be_number', ['label' => $label]);
            return null;
        }

        $value = (int) $data[$key];

        if ($value < $minimum || $value > $maximum)
        {
            $this->errors[$key] = Translator::Get('admin.api.between', ['label' => $label, 'min' => $minimum, 'max' => $maximum]);
            return null;
        }

        return $value;
    }

    private function ReadBoolean(array $data, string $key, string $label): ?int
    {
        if (!array_key_exists($key, $data))
            return 0;

        $value = $data[$key];

        if (is_bool($value))
            return $value ? 1 : 0;

        if (is_int($value))
            return $value === 1 ? 1 : 0;

        if (is_string($value))
        {
            $value = strtolower(trim($value));

            if (in_array($value, ['1', 'true', 'on', 'yes'], true))
                return 1;

            if (in_array($value, ['0', 'false', 'off', 'no', ''], true))
                return 0;
        }

        $this->errors[$key] = Translator::Get('admin.api.must_be_boolean', ['label' => $label]);
        return null;
    }

    private function ReadMode(array $data): ?string
    {
        $mode = $data['registration_email_mode'] ?? null;

        if (!is_string($mode) || !array_key_exists($mode, RegistrationController::EMAIL_MODES))
        {
            $this->errors['registration_email_mode'] = Translator::Get('admin.api.registration_mode_invalid');
            return null;
        }

        return $mode;
    }

    public function Response(): void
    {
        $response = ['message' => $this->message];

        if (!empty($this->errors))
            $response['errors'] = $this->errors;

        ApiResponse::Generate($this->code, $response);
    }
}
