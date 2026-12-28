<?php

declare(strict_types=1);

namespace App\Forum\Controllers;

use App\Classes\Database;
use App\Classes\EmailUtils;
use App\Classes\Permissions;
use App\Classes\Schema;
use App\Classes\Timezone;
use App\Classes\Translator;

/**
 * Bans on IP addresses, IP ranges, and email addresses.
 *
 * They are enforced on registration and login. Account bans live in BanController.
 */
class AddressBanController
{
    public const IP = 'ip';
    public const EMAIL = 'email';

    /** Widest accepted ranges, so a typo cannot lock out most of the internet. */
    private const MIN_PREFIX_V4 = 8;
    private const MIN_PREFIX_V6 = 16;

    /** ::ffff:0:0/96, the IPv6 form of IPv4 addresses. */
    private const MAPPED_V4 = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    public static function CreateTable(Database $db): void
    {
        Schema::CreateTable($db, 'bit_address_bans');
    }

    /**
     * Recognize an email address, an IP address, or a CIDR range.
     *
     * @return array{type: string, value: string, from: string, to: string}|null
     */
    public static function Parse(string $input): ?array
    {
        $input = strtolower(trim($input));

        if (str_contains($input, '@'))
        {
            return EmailUtils::Validate($input) && mb_strlen($input) <= 64
                ? ['type' => self::EMAIL, 'value' => $input, 'from' => '', 'to' => '']
                : null;
        }

        $parts = explode('/', $input);
        $address = self::Pack($parts[0]);

        if ($address === null || count($parts) > 2)
            return null;

        $isV4 = str_starts_with($address, self::MAPPED_V4);
        // A mapped address (::ffff:1.2.3.4) counts its prefix from the IPv6 start.
        $offset = $isV4 && !str_contains($parts[0], ':') ? 96 : 0;
        $prefix = 128;

        if (isset($parts[1]))
        {
            if (!ctype_digit($parts[1]) || strlen($parts[1]) > 3)
                return null;

            $prefix = $offset + (int) $parts[1];
        }

        if ($prefix > 128 || $prefix < ($isV4 ? 96 + self::MIN_PREFIX_V4 : self::MIN_PREFIX_V6))
            return null;

        $from = '';
        $to = '';

        for ($i = 0; $i < 16; $i++)
        {
            $mask = 0xff & (0xff00 >> max(0, min(8, $prefix - $i * 8)));
            $from .= chr(ord($address[$i]) & $mask);
            $to .= chr((ord($address[$i]) & $mask) | (0xff & ~$mask));
        }

        // An IPv6 range must not silently cover every IPv4 address.
        if (!$isV4 && strcmp($from, self::MAPPED_V4 . "\0\0\0\0") <= 0 && strcmp($to, self::MAPPED_V4 . "\0\0\0\0") >= 0)
            return null;

        $value = (string) inet_ntop($isV4 ? substr($from, 12) : $from);

        if ($prefix < 128)
            $value .= '/' . ($isV4 ? $prefix - 96 : $prefix);

        return ['type' => self::IP, 'value' => $value, 'from' => bin2hex($from), 'to' => bin2hex($to)];
    }

    /**
     * Get the active ban matching an IP address, or an empty array.
     */
    public static function FindForIp(Database $db, string $ip): array
    {
        $address = self::Pack($ip);

        if ($address === null)
            return [];

        $address = bin2hex($address);

        return $db->Query('SELECT b.* FROM bit_address_bans AS b
            WHERE b.ban_type = ? AND b.range_from <= ? AND b.range_to >= ?
                AND ' . BanController::StatusWhere('active') . '
            ORDER BY b.id DESC LIMIT 1', self::IP, $address, $address, Timezone::StorageNow())->FetchArray();
    }

    /**
     * Get the active ban matching an email address, or an empty array.
     */
    public static function FindForEmail(Database $db, string $email): array
    {
        return $db->Query('SELECT b.* FROM bit_address_bans AS b
            WHERE b.ban_type = ? AND b.ban_value = ?
                AND ' . BanController::StatusWhere('active') . '
            ORDER BY b.id DESC LIMIT 1', self::EMAIL, strtolower(trim($email)), Timezone::StorageNow())->FetchArray();
    }

    /**
     * Message for a member who may not sign in, or null when nothing blocks them.
     *
     * Staff are exempt, so a ban on a shared address cannot lock them out.
     */
    public static function LoginBlock(Database $db, array $account, string $ip): ?string
    {
        if (Permissions::isStaff((int) ($account['permissions'] ?? 0)))
            return null;

        return self::IpBlock($db, $ip) ?? self::EmailBlock($db, (string) ($account['email'] ?? ''));
    }

    public static function IpBlock(Database $db, string $ip): ?string
    {
        return self::Message(self::FindForIp($db, $ip), 'auth.ip_banned');
    }

    public static function EmailBlock(Database $db, string $email): ?string
    {
        return self::Message(self::FindForEmail($db, $email), 'auth.email_banned');
    }

    private static function Message(array $ban, string $key): ?string
    {
        return empty($ban) ? null : Translator::Get($key, [
            'reason' => $ban['reason'],
            'expires' => BanController::ExpiryLabel(is_string($ban['expires_at']) ? $ban['expires_at'] : null),
        ]);
    }

    /**
     * Whether the same address or range already has an active ban.
     *
     * @param array{type: string, value: string, from: string, to: string} $address
     */
    public static function HasActive(Database $db, array $address): bool
    {
        return !empty($db->Query('SELECT b.id FROM bit_address_bans AS b
            WHERE b.ban_type = ? AND b.ban_value = ?
                AND ' . BanController::StatusWhere('active') . '
            LIMIT 1', $address['type'], $address['value'], Timezone::StorageNow())->FetchArray());
    }

    /**
     * @param array{type: string, value: string, from: string, to: string} $address Result of Parse().
     */
    public static function Create(Database $db, array $address, int $issuedBy, string $reason, int $durationDays): int
    {
        $db->Query('INSERT INTO bit_address_bans
            (ban_type, ban_value, range_from, range_to, issued_by, reason, issued_at, expires_at)
            VALUES (?,?,?,?,?,?,?,?)', [
            $address['type'],
            $address['value'],
            $address['from'],
            $address['to'],
            $issuedBy,
            $reason,
            Timezone::StorageNow(),
            $durationDays > 0 ? Timezone::StorageNow('+' . $durationDays . ' days') : null,
        ]);

        return (int) $db->LastInsertID();
    }

    public static function GetByID(Database $db, int $banID): array
    {
        return $db->Query('SELECT * FROM bit_address_bans WHERE id = ? LIMIT 1', $banID)->FetchArray();
    }

    public static function Lift(Database $db, int $banID, int $liftedBy): void
    {
        $db->Query('UPDATE bit_address_bans SET lifted_at = ?, lifted_by = ? WHERE id = ? AND lifted_at IS NULL',
            Timezone::StorageNow(),
            $liftedBy,
            $banID
        );
    }

    public static function Count(Database $db, string $status): int
    {
        $row = $db->Query(
            'SELECT COUNT(*) AS total FROM bit_address_bans AS b WHERE ' . BanController::StatusWhere($status),
            BanController::StatusParameters($status)
        )->FetchArray();

        return (int) ($row['total'] ?? 0);
    }

    public static function GetPage(Database $db, string $status, int $offset, int $limit): array
    {
        $parameters = BanController::StatusParameters($status);
        $parameters[] = $limit;
        $parameters[] = $offset;

        return $db->Query('SELECT b.*, i.username AS issuer_name, l.username AS lifter_name
            FROM bit_address_bans AS b
            LEFT JOIN bit_accounts AS i ON i.id = b.issued_by
            LEFT JOIN bit_accounts AS l ON l.id = b.lifted_by
            WHERE ' . BanController::StatusWhere($status) . '
            ORDER BY b.id DESC
            LIMIT ? OFFSET ?', $parameters)->FetchAll();
    }

    /**
     * Turn an IP address into 16 bytes; IPv4 uses its IPv6-mapped form.
     */
    private static function Pack(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false)
            return null;

        $packed = (string) inet_pton($ip);

        return strlen($packed) === 4 ? self::MAPPED_V4 . $packed : $packed;
    }
}
