<?php

declare(strict_types=1);

namespace App\Classes;

/**
 * Time-based one-time passwords (RFC 6238) as used by authenticator apps:
 * SHA-1, six digits, 30-second steps.
 */
final class Totp
{
    public const STEP = 30;
    public const DIGITS = 6;

    /** Steps accepted before and after the current one, for clock drift. */
    private const DRIFT = 1;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /**
     * Random 160-bit secret in base32, the format authenticator apps accept.
     */
    public static function GenerateSecret(): string
    {
        $secret = '';

        foreach (str_split(random_bytes(32)) as $byte)
            $secret .= self::ALPHABET[ord($byte) & 31];

        return $secret;
    }

    public static function CodeAt(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::Decode($secret), true);
        $offset = ord($hash[19]) & 15;
        $number = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($number % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Find the time step a code belongs to.
     *
     * @param int $lastStep Steps up to this one were already used and are refused.
     * @return int|null The matched step, or null when the code is not valid now.
     */
    public static function Match(string $secret, string $code, int $lastStep = 0, ?int $time = null): ?int
    {
        if (preg_match('/^\d{' . self::DIGITS . '}$/D', $code) !== 1)
            return null;

        $current = intdiv($time ?? time(), self::STEP);
        $matched = null;

        for ($step = $current - self::DRIFT; $step <= $current + self::DRIFT; $step++)
            if (hash_equals(self::CodeAt($secret, $step), $code) && $step > $lastStep)
                $matched ??= $step;

        return $matched;
    }

    /**
     * Address encoded in the setup QR code.
     */
    public static function Uri(string $secret, string $issuer, string $account): string
    {
        // A colon separates the issuer from the account name.
        $issuer = trim(str_replace(':', ' ', mb_substr($issuer, 0, 40)));

        return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($account)
            . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer);
    }

    private static function Decode(string $secret): string
    {
        $bytes = '';
        $buffer = 0;
        $bits = 0;

        foreach (str_split($secret) as $character)
        {
            $value = strpos(self::ALPHABET, $character);

            if ($value === false)
                throw new \InvalidArgumentException('Invalid base32 secret.');

            $buffer = ($buffer << 5 | $value) & 0xFFF;
            $bits += 5;

            if ($bits >= 8)
            {
                $bits -= 8;
                $bytes .= chr($buffer >> $bits & 255);
            }
        }

        return $bytes;
    }
}
