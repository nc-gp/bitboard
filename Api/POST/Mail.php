<?php

namespace Api\POST;

use Api\Classes\ApiResponse;
use Api\Classes\ApiCodes;

use App\Classes\Database;
use App\Classes\EmailUtils;
use App\Classes\Mail\SmtpClient;
use App\Classes\Mail\SmtpPassword;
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
        $current = $db->Query("SELECT smtp_host, smtp_port, smtp_encryption, smtp_username
            FROM bit_settings WHERE settings_key = 'core'")->FetchArray();
        $current['smtp_port'] = (string) $current['smtp_port'];

        // SMTP fields may be left out while another transport is used.
        $data += $current + ['smtp_password' => ''];

        $transport = $this->ReadTransport($data);
        $fromName = $this->ReadString($data, 'mail_from_name', 0, 64, Translator::Get('admin.api.labels.mail_from_name'));
        $fromEmail = $this->ReadString($data, 'mail_from_email', 0, 128, Translator::Get('admin.api.labels.mail_from_email'));

        if ($fromEmail !== null && $fromEmail !== '' && !EmailUtils::Validate($fromEmail))
            $this->errors['mail_from_email'] = Translator::Get('admin.api.mail_from_invalid');

        if (in_array($transport, ['mail', 'smtp'], true) && ($fromEmail === null || $fromEmail === ''))
            $this->errors['mail_from_email'] = Translator::Get('admin.api.mail_from_required');

        $smtp = $this->ReadSmtp($data, $transport === 'smtp');
        $password = $this->ReadPassword($data, $smtp, $current, $transport === 'smtp');

        if (!empty($this->errors))
        {
            $this->code = ApiCodes::BAD_REQUEST;
            $this->message = Translator::Get('admin.api.invalid_mail') . ' ' . reset($this->errors);
            return;
        }

        if ($password === '')
            SmtpPassword::Clear();
        elseif ($password !== null)
            SmtpPassword::Set($password);

        $db->Query(
            'UPDATE bit_settings
                SET mail_transport = ?, mail_from_name = ?, mail_from_email = ?,
                    smtp_host = ?, smtp_port = ?, smtp_encryption = ?, smtp_username = ?
                WHERE settings_key = ?',
            $transport,
            $fromName,
            $fromEmail,
            $smtp['smtp_host'],
            $smtp['smtp_port'],
            $smtp['smtp_encryption'],
            $smtp['smtp_username'],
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
            ] + $smtp,
        ]);

        $this->message = Translator::Get('admin.api.mail_updated');
    }

    /**
     * @return array{smtp_host: ?string, smtp_port: int, smtp_encryption: string, smtp_username: ?string}
     */
    private function ReadSmtp(array $data, bool $required): array
    {
        $host = $this->ReadString($data, 'smtp_host', 0, 253, Translator::Get('admin.api.labels.smtp_host'));
        $username = $this->ReadString($data, 'smtp_username', 0, 255, Translator::Get('admin.api.labels.smtp_username'));
        $port = filter_var($data['smtp_port'], FILTER_VALIDATE_INT);
        $encryption = $data['smtp_encryption'];

        if ($host === '' && $required)
            $this->errors['smtp_host'] = Translator::Get('admin.api.cannot_be_empty', ['label' => Translator::Get('admin.api.labels.smtp_host')]);
        elseif ($host !== null && $host !== '' && !SmtpClient::IsValidHost($host))
            $this->errors['smtp_host'] = Translator::Get('admin.api.smtp_host_invalid');

        if ($port === false || $port < 1 || $port > 65535)
            $this->errors['smtp_port'] = Translator::Get('admin.api.between', [
                'label' => Translator::Get('admin.api.labels.smtp_port'),
                'min' => 1,
                'max' => 65535,
            ]);

        if (!in_array($encryption, SmtpClient::ENCRYPTIONS, true))
            $this->errors['smtp_encryption'] = Translator::Get('admin.api.smtp_encryption_invalid');

        if ($username !== null && preg_match('/[\x00-\x1F\x7F]/', $username) === 1)
            $this->errors['smtp_username'] = Translator::Get('admin.api.smtp_username_invalid');

        return [
            'smtp_host' => $host,
            'smtp_port' => (int) $port,
            'smtp_encryption' => is_string($encryption) ? $encryption : '',
            'smtp_username' => $username,
        ];
    }

    /**
     * @return string|null The new password, an empty string to remove it, or null to keep it.
     */
    private function ReadPassword(array $data, array $smtp, array $current, bool $required): ?string
    {
        $password = $data['smtp_password'];

        if (!is_string($password) || strlen($password) > 1024 || preg_match('/[\x00\r\n]/', $password) === 1)
        {
            $this->errors['smtp_password'] = Translator::Get('admin.api.smtp_password_invalid');
            return null;
        }

        if ($smtp['smtp_username'] === '')
            return '';

        if ($password !== '')
            return $password;

        if (SmtpPassword::Get() === '')
        {
            if ($required)
                $this->errors['smtp_password'] = Translator::Get('admin.api.smtp_password_required');

            return null;
        }

        // A saved password must not reach another server or account, or lose its
        // encryption, unless the administrator knows it.
        if (
            $smtp['smtp_host'] !== $current['smtp_host']
            || $smtp['smtp_username'] !== $current['smtp_username']
            || ($smtp['smtp_encryption'] === 'none' && $current['smtp_encryption'] !== 'none')
        )
            $this->errors['smtp_password'] = Translator::Get('admin.api.smtp_password_again');

        return null;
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
