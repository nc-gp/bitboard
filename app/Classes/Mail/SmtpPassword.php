<?php

declare(strict_types=1);

namespace App\Classes\Mail;

use RuntimeException;

/**
 * Keeps the SMTP password in a private file, away from the settings row that
 * pages and mods can read and from database backups.
 */
final class SmtpPassword
{
    public static function Path(): string
    {
        return dirname(__DIR__, 2) . '/storage/mail/smtp.json';
    }

    public static function Get(): string
    {
        $path = self::Path();

        if (!is_file($path))
            return '';

        $data = json_decode((string) @file_get_contents($path), true);

        return is_array($data) && is_string($data['password'] ?? null) ? $data['password'] : '';
    }

    /**
     * @throws RuntimeException When the file cannot be written.
     */
    public static function Set(#[\SensitiveParameter] string $password): void
    {
        $path = self::Path();
        $directory = dirname($path);

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory))
            throw new RuntimeException('Unable to create the mail storage directory');

        $data = json_encode(['password' => $password], JSON_THROW_ON_ERROR);
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';

        // Restrict the empty file first so the password is never readable by others.
        $saved = @touch($temporary)
            && @chmod($temporary, 0600)
            && @file_put_contents($temporary, $data, LOCK_EX) === strlen($data)
            && @rename($temporary, $path);

        if (!$saved)
        {
            @unlink($temporary);
            throw new RuntimeException('Unable to save the SMTP password');
        }
    }

    public static function Clear(): void
    {
        $path = self::Path();

        if (is_file($path) && !@unlink($path))
            throw new RuntimeException('Unable to remove the SMTP password');
    }
}
