<?php

namespace Api\POST;

use Api\Classes\ApiResponse;
use Api\Classes\ApiCodes;

use App\Classes\Database;
use App\Classes\EmailUtils;
use App\Classes\Mods\ModManager;
use App\Classes\SessionManager;
use App\Classes\Translator;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\MailController;

class Mail
{
    private int $code = ApiCodes::OK;
    private string $message = 'Mail settings updated!';
    private array $errors = [];

    public function __construct(Database $db, array $data)
    {
        $transport = $this->ReadTransport($data);
        $fromName = $this->ReadString($data, 'mail_from_name', 0, 64, Translator::Get('admin.api.labels.mail_from_name'));
        $fromEmail = $this->ReadString($data, 'mail_from_email', 0, 128, Translator::Get('admin.api.labels.mail_from_email'));

        if ($fromEmail !== null && $fromEmail !== '' && !EmailUtils::Validate($fromEmail))
            $this->errors['mail_from_email'] = Translator::Get('admin.api.mail_from_invalid');

        if ($transport === 'mail' && ($fromEmail === null || $fromEmail === ''))
            $this->errors['mail_from_email'] = Translator::Get('admin.api.mail_from_required');

        if (!empty($this->errors))
        {
            $this->code = ApiCodes::BAD_REQUEST;
            $this->message = Translator::Get('admin.api.invalid_mail');
            return;
        }

        $db->Query(
            'UPDATE bit_settings SET mail_transport = ?, mail_from_name = ?, mail_from_email = ? WHERE settings_key = ?',
            $transport,
            $fromName,
            $fromEmail,
            'core'
        );

        AuditController::Log(
            $db,
            'settings.mail',
            Translator::Get('audit_log.mail_settings_updated'),
            'settings',
            0
        );

        ModManager::Dispatch('settings.updated', [
            'user_id' => SessionManager::UserId(),
            'group' => 'mail',
            'settings' => [
                'mail_transport' => $transport,
                'mail_from_name' => $fromName,
                'mail_from_email' => $fromEmail,
            ],
        ]);

        $this->message = Translator::Get('admin.api.mail_updated');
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

        if ($length < $minimum)
        {
            $this->errors[$key] = Translator::Get('admin.api.too_short', ['label' => $label]);
            return null;
        }

        if ($length > $maximum)
        {
            $this->errors[$key] = Translator::Get('admin.api.max_length', ['label' => $label, 'max' => $maximum]);
            return null;
        }

        return $value;
    }

    private function ReadTransport(array $data): ?string
    {
        $transport = $data['mail_transport'] ?? null;

        if (!is_string($transport) || !array_key_exists($transport, MailController::TRANSPORTS))
        {
            $this->errors['mail_transport'] = Translator::Get('admin.api.mail_transport_invalid');
            return null;
        }

        return $transport;
    }

    public function Response(): void
    {
        $response = ['message' => $this->message];

        if (!empty($this->errors))
            $response['errors'] = $this->errors;

        ApiResponse::Generate($this->code, $response);
    }
}
