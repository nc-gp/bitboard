<?php

declare(strict_types=1);

namespace App\Classes;

/**
 * Read-only access to the current HTTP request.
 *
 * Pages still receive route segments through ForumDataStruct, but new code
 * should use this class instead of reading superglobals directly.
 */
final class Request
{
    public static function Method(): string
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        return is_string($method) ? strtoupper($method) : 'GET';
    }

    /**
     * Whether the current request uses HTTPS.
     */
    public static function IsSecure(): bool
    {
        return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    }

    /**
     * Client IP address from the request, or an empty string when unavailable.
     */
    public static function Ip(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;

        return is_string($ip) ? $ip : '';
    }

    public static function IsPost(): bool
    {
        return self::Method() === 'POST';
    }

    /**
     * Read a trimmed query or form value.
     */
    public static function Input(string $key, string $default = ''): string
    {
        $value = $_GET[$key] ?? $_POST[$key] ?? null;

        return is_string($value) ? trim($value) : $default;
    }

    /**
     * Read a raw query-string value without trimming.
     */
    public static function Query(string $key, string $default = ''): string
    {
        $value = $_GET[$key] ?? null;

        return is_string($value) ? $value : $default;
    }

    public static function HasQuery(string $key): bool
    {
        return isset($_GET[$key]);
    }

    /**
     * Read a trimmed POST value.
     */
    public static function Post(string $key, string $default = ''): string
    {
        $value = $_POST[$key] ?? null;

        return is_string($value) ? trim($value) : $default;
    }

    /**
     * Read a raw POST value without trimming. Use for passwords and tokens.
     */
    public static function RawPost(string $key, string $default = ''): string
    {
        $value = $_POST[$key] ?? null;

        return is_string($value) ? $value : $default;
    }

    public static function HasPost(string $key): bool
    {
        return isset($_POST[$key]);
    }

    /**
     * Read a positive integer POST value.
     */
    public static function PostInt(string $key, ?int $default = null): ?int
    {
        $value = $_POST[$key] ?? null;

        if (!is_string($value) || $value === '' || !ctype_digit($value))
            return $default;

        return (int) $value;
    }

    /**
     * Read a positive integer from the query string or POST body.
     */
    public static function IntInput(string $key, ?int $default = null): ?int
    {
        $value = $_POST[$key] ?? $_GET[$key] ?? null;

        if (!is_string($value) || $value === '' || !ctype_digit($value))
            return $default;

        return (int) $value;
    }

    /**
     * Read a POST array, returning an empty array when it is absent or malformed.
     */
    public static function PostArray(string $key): array
    {
        $value = $_POST[$key] ?? null;

        return is_array($value) ? $value : [];
    }

    public static function Cookie(string $key, string $default = ''): string
    {
        $value = $_COOKIE[$key] ?? null;

        return is_string($value) ? $value : $default;
    }

    /**
     * One uploaded file entry from the request, or null when absent or malformed.
     *
     * @return array<string, mixed>|null
     */
    public static function File(string $key): ?array
    {
        $value = $_FILES[$key] ?? null;

        return is_array($value) ? $value : null;
    }

    /**
     * Raw route action string from the query string.
     */
    public static function Action(): string
    {
        $value = $_GET['action'] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * @return string[]
     */
    public static function Segments(): array
    {
        return Router::Segments(self::Action());
    }

    public static function Segment(int $index, string $default = ''): string
    {
        $segments = self::Segments();

        return isset($segments[$index]) && is_string($segments[$index])
            ? $segments[$index]
            : $default;
    }

    public static function Header(string $name): string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $value = $_SERVER[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    public static function IsAjax(): bool
    {
        return strcasecmp(self::Header('X-Requested-With'), 'xmlhttprequest') === 0;
    }

    public static function CsrfToken(): string
    {
        $value = $_POST['csrf_token'] ?? self::Header('X-CSRF-Token');

        return is_string($value) ? $value : '';
    }
}

?>
