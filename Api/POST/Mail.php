<?php

namespace Api\POST;

use Api\Classes\ApiResponse;
use Api\Classes\ApiCodes;

use App\Classes\Database;
use App\Classes\EmailUtils;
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
        $fromName = $this->ReadString($data, 'mail_from_name', 0, 64, 'From name');
        $fromEmail = $this->ReadString($data, 'mail_from_email', 0, 128, 'From address');

        if ($fromEmail !== null && $fromEmail !== '' && !EmailUtils::Validate($fromEmail))
            $this->errors['mail_from_email'] = 'Enter a valid From address.';

        if ($transport === 'mail' && ($fromEmail === null || $fromEmail === ''))
            $this->errors['mail_from_email'] = 'The PHP mail() transport requires a From address.';

        if (!empty($this->errors))
        {
            $this->code = ApiCodes::BAD_REQUEST;
            $this->message = 'Invalid mail settings.';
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
            sprintf('Updated mail settings: %s transport, from %s.', MailController::TransportLabel((string) $transport), $fromEmail !== '' ? $fromEmail : 'empty'),
            'settings',
            0
        );
    }

    private function ReadString(array $data, string $key, int $minimum, int $maximum, string $label): ?string
    {
        if (!array_key_exists($key, $data) || !is_string($data[$key]))
        {
            $this->errors[$key] = $label . ' must be a string.';
            return null;
        }

        $value = trim($data[$key]);
        $length = mb_strlen($value);

        if ($length < $minimum)
        {
            $this->errors[$key] = $label . ' is too short.';
            return null;
        }

        if ($length > $maximum)
        {
            $this->errors[$key] = $label . ' cannot be longer than ' . $maximum . ' characters.';
            return null;
        }

        return $value;
    }

    private function ReadTransport(array $data): ?string
    {
        $transport = $data['mail_transport'] ?? null;

        if (!is_string($transport) || !array_key_exists($transport, MailController::TRANSPORTS))
        {
            $this->errors['mail_transport'] = 'Choose a valid mail transport.';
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
