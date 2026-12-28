<?php

declare(strict_types=1);

namespace App\Forum\Controllers;

use App\Classes\Database;
use App\Classes\Timezone;
use App\Classes\Totp;

/**
 * Two-factor authentication state of accounts: the authenticator secret and
 * the single-use backup codes.
 */
class TwoFactorController
{
    public const BACKUP_CODES = 10;

    private const CODE_ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';
    private const CODE_LENGTH = 10;

    public static function IsEnabled(Database $db, int $userID): bool
    {
        return !empty($db->Query('SELECT user_id FROM bit_two_factor WHERE user_id = ?', $userID)->FetchArray());
    }

    /**
     * Turn two-factor authentication on after the member confirmed the secret.
     *
     * @param int $step Time step of the confirmation code, so it cannot be used again.
     * @return array<int, string> Backup codes to show once.
     */
    public static function Enable(Database $db, int $userID, string $secret, int $step): array
    {
        return self::Transaction($db, static function () use ($db, $userID, $secret, $step): array {
            $db->Query('DELETE FROM bit_two_factor WHERE user_id = ?', $userID);
            $db->Query('INSERT INTO bit_two_factor (user_id, secret, last_step, enabled_at) VALUES (?, ?, ?, ?)',
                $userID, $secret, $step, Timezone::StorageNow());

            return self::ReplaceCodes($db, $userID);
        });
    }

    /**
     * @return bool False when it was already off.
     */
    public static function Disable(Database $db, int $userID): bool
    {
        return self::Transaction($db, static function () use ($db, $userID): bool {
            $db->Query('DELETE FROM bit_two_factor_codes WHERE user_id = ?', $userID);

            return $db->Query('DELETE FROM bit_two_factor WHERE user_id = ?', $userID)->AffectedRows() > 0;
        });
    }

    /**
     * Replace all backup codes; the old ones stop working.
     *
     * @return array<int, string>
     */
    public static function RegenerateCodes(Database $db, int $userID): array
    {
        return self::Transaction($db, static fn(): array => self::ReplaceCodes($db, $userID));
    }

    public static function RemainingCodes(Database $db, int $userID): int
    {
        return (int) ($db->Query('SELECT COUNT(*) AS total FROM bit_two_factor_codes WHERE user_id = ?', $userID)->FetchArray()['total'] ?? 0);
    }

    /**
     * Check a code from the authenticator app or a backup code, and use it up.
     *
     * Both kinds are claimed with a single conditional write, so two requests
     * at the same time cannot both succeed with one code.
     */
    public static function Verify(Database $db, int $userID, string $code): bool
    {
        $code = self::Normalize($code);
        $record = $db->Query('SELECT secret, last_step FROM bit_two_factor WHERE user_id = ?', $userID)->FetchArray();

        if (empty($record))
            return false;

        if (strlen($code) === self::CODE_LENGTH)
            return $db->Query('DELETE FROM bit_two_factor_codes WHERE user_id = ? AND code_hash = ?',
                $userID, hash('sha256', $code))->AffectedRows() > 0;

        $step = Totp::Match((string) $record['secret'], $code, (int) $record['last_step']);

        return $step !== null
            && $db->Query('UPDATE bit_two_factor SET last_step = ? WHERE user_id = ? AND last_step < ?',
                $step, $userID, $step)->AffectedRows() > 0;
    }

    /**
     * Drop the spaces and dashes people type or paste with a code.
     */
    public static function Normalize(string $code): string
    {
        return strtolower((string) preg_replace('/[\s-]+/', '', $code));
    }

    /**
     * @return array<int, string>
     */
    private static function ReplaceCodes(Database $db, int $userID): array
    {
        $db->Query('DELETE FROM bit_two_factor_codes WHERE user_id = ?', $userID);
        $codes = [];

        for ($i = 0; $i < self::BACKUP_CODES; $i++)
        {
            $code = '';

            foreach (str_split(random_bytes(self::CODE_LENGTH)) as $byte)
                $code .= self::CODE_ALPHABET[ord($byte) & 31];

            $db->Query('INSERT INTO bit_two_factor_codes (user_id, code_hash) VALUES (?, ?)', $userID, hash('sha256', $code));
            $codes[] = implode('-', str_split($code, 5));
        }

        return $codes;
    }

    private static function Transaction(Database $db, callable $callback): mixed
    {
        $db->BeginTransaction();

        try
        {
            $result = $callback();
            $db->Commit();

            return $result;
        }
        catch (\Throwable $e)
        {
            $db->RollBack();
            throw $e;
        }
    }
}
