<?php

declare(strict_types=1);

namespace App\Classes;

/**
 * Small response helper for JSON and plain-text endpoints.
 */
final class Response
{
    /**
     * Send baseline browser-hardening headers shared by the public entry points.
     */
    public static function SecurityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
    }

    /**
     * Mark the response as rate limited and announce when to retry.
     */
    public static function RetryAfter(int $seconds): void
    {
        http_response_code(429);
        header('Retry-After: ' . max(1, $seconds));
    }

    public static function Json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');

        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        echo $encoded === false ? '{"error":"encoding_failed"}' : $encoded;
        exit;
    }

    public static function Text(string $text, int $status = 200, string $contentType = 'text/plain; charset=UTF-8'): void
    {
        http_response_code($status);
        header('Content-Type: ' . $contentType);
        header('X-Content-Type-Options: nosniff');

        echo $text;
        exit;
    }
}

?>
