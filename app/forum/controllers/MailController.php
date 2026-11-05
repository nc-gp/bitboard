<?php

declare(strict_types=1);

namespace App\Forum\Controllers;

use App\Classes\Database;
use App\Classes\EmailUtils;
use App\Classes\Translator;
use App\Classes\UrlManager;

/**
 * Activation/reset tokens and a small dependency-free mail layer.
 */
class MailController
{
    public const PURPOSE_ACTIVATION = 'activate';
    public const PURPOSE_RESET = 'reset';

    public const TRANSPORTS = [
        'log' => 'Log file (development)',
        'mail' => 'PHP mail()',
    ];

    private const ACTIVATION_TTL = 172800; // 48 hours
    private const RESET_TTL = 3600; // 1 hour
    private const COOLDOWN = 60; // one message per user/purpose per minute
    private const RETENTION = 604800; // 7 days

    public static function CreateTable(Database $db): void
    {
        $db->Query('CREATE TABLE IF NOT EXISTS bit_account_tokens (
            id INT(11) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT(6) UNSIGNED NOT NULL,
            purpose VARCHAR(16) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            expires_at TIMESTAMP NOT NULL,
            used_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_token_hash (token_hash),
            KEY tokens_user_purpose (user_id, purpose),
            KEY tokens_expiry (expires_at),
            CONSTRAINT fk_tokens_user FOREIGN KEY (user_id) REFERENCES bit_accounts (id) ON DELETE CASCADE
        )');
    }

    public static function SendActivation(Database $db, object $forumData, array $account): bool
    {
        $token = self::IssueToken($db, (int) $account['id'], self::PURPOSE_ACTIVATION, self::ACTIVATION_TTL);

        if ($token === '')
            return false;

        $link = UrlManager::GetPath() . 'activate/' . $token;
        $forumName = (string) ($forumData->forum_name ?? 'BitBoard');
        $locale = self::RecipientLocale($forumData, $account);

        $body = Translator::GetFor($locale, 'email.activation_body', [
            'username' => (string) $account['username'],
            'forum' => $forumName,
            'link' => $link,
        ]);

        $subject = Translator::GetFor($locale, 'email.activation_subject', ['forum' => $forumName]);

        return self::Send($forumData, (string) $account['email'], $subject, $body);
    }

    public static function SendPasswordReset(Database $db, object $forumData, array $account): bool
    {
        $token = self::IssueToken($db, (int) $account['id'], self::PURPOSE_RESET, self::RESET_TTL);

        if ($token === '')
            return false;

        $link = UrlManager::GetPath() . 'reset/' . $token;
        $forumName = (string) ($forumData->forum_name ?? 'BitBoard');
        $locale = self::RecipientLocale($forumData, $account);

        $body = Translator::GetFor($locale, 'email.reset_body', [
            'username' => (string) $account['username'],
            'forum' => $forumName,
            'link' => $link,
        ]);

        $subject = Translator::GetFor($locale, 'email.reset_subject', ['forum' => $forumName]);

        return self::Send($forumData, (string) $account['email'], $subject, $body);
    }

    /**
     * Resolve the language used for a member's email.
     */
    private static function RecipientLocale(object $forumData, array $account): string
    {
        $locale = (string) ($account['locale'] ?? '');

        if ($locale === '')
            $locale = (string) ($forumData->forum_locale ?? 'en');

        return Translator::Normalize($locale);
    }

    public static function FindToken(Database $db, string $token, string $purpose): array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1)
            return [];

        return $db->Query('SELECT t.*, a.username, a.email, a.rank_id, a.email_verified_at
            FROM bit_account_tokens AS t
            JOIN bit_accounts AS a ON a.id = t.user_id
            WHERE t.token_hash = ?
                AND t.purpose = ?
                AND t.used_at IS NULL
                AND t.expires_at > NOW()
            LIMIT 1', hash('sha256', $token), $purpose)->FetchArray();
    }

    public static function UseToken(Database $db, int $tokenID): void
    {
        $db->Query('UPDATE bit_account_tokens SET used_at = NOW() WHERE id = ? AND used_at IS NULL', $tokenID);
    }

    public static function InvalidateTokens(Database $db, int $userID): void
    {
        $db->Query('DELETE FROM bit_account_tokens WHERE user_id = ?', $userID);
    }

    public static function IssueToken(Database $db, int $userID, string $purpose, int $ttl): string
    {
        $recent = $db->Query('SELECT created_at FROM bit_account_tokens
            WHERE user_id = ? AND purpose = ? AND used_at IS NULL
            ORDER BY id DESC LIMIT 1', $userID, $purpose)->FetchArray();

        if (!empty($recent) && strtotime($recent['created_at']) > time() - self::COOLDOWN)
            return '';

        $db->Query('DELETE FROM bit_account_tokens WHERE user_id = ? AND purpose = ?', $userID, $purpose);

        $token = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', time() + $ttl);

        $db->Query('INSERT INTO bit_account_tokens (user_id, purpose, token_hash, expires_at)
            VALUES (?,?,?,?)', $userID, $purpose, hash('sha256', $token), $expiresAt);

        $db->Query('DELETE FROM bit_account_tokens WHERE created_at < ?',
            date('Y-m-d H:i:s', time() - self::RETENTION)
        );

        return $token;
    }

    public static function Send(object $forumData, string $to, string $subject, string $body): bool
    {
        $to = trim($to);

        if (!EmailUtils::Validate($to))
            return false;

        $transport = (string) ($forumData->mail_transport ?? 'log');
        $fromEmail = trim((string) ($forumData->mail_from_email ?? ''));
        $fromName = trim((string) ($forumData->mail_from_name ?? ''));
        $fromName = str_replace(["\r", "\n"], '', $fromName !== '' ? $fromName : 'BitBoard');
        $subject = str_replace(["\r", "\n"], ' ', $subject);

        if ($transport === 'mail')
        {
            if (!EmailUtils::Validate($fromEmail))
                return false;

            $headers = 'From: ' . $fromName . ' <' . $fromEmail . ">\r\n"
                . "MIME-Version: 1.0\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "X-Mailer: BitBoard";

            return @mail($to, $subject, $body, $headers, '-f' . $fromEmail);
        }

        return self::LogMail($to, $subject, $body, $fromName, $fromEmail);
    }

    public static function TransportLabel(string $transport): string
    {
        return self::TRANSPORTS[$transport] ?? self::TRANSPORTS['log'];
    }

    private static function LogMail(string $to, string $subject, string $body, string $fromName, string $fromEmail): bool
    {
        try
        {
            $directory = dirname(__DIR__, 2) . '/storage/mail';

            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory))
                return false;

            $from = $fromEmail !== '' ? $fromEmail : 'no-reply@localhost';
            $entry = '[' . date('Y-m-d H:i:s') . "]\r\n"
                . 'From: ' . $fromName . ' <' . $from . ">\r\n"
                . 'To: ' . $to . "\r\n"
                . 'Subject: ' . $subject . "\r\n\r\n"
                . $body . "\r\n"
                . str_repeat('-', 72) . "\r\n";

            return file_put_contents($directory . '/' . date('Y-m-d') . '.log', $entry, FILE_APPEND | LOCK_EX) !== false;
        }
        catch (\Throwable $e)
        {
            error_log('BitBoard mail log failed: ' . $e->getMessage());
            return false;
        }
    }
}
