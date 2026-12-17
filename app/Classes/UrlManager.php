<?php

declare(strict_types=1);

namespace App\Classes;

/**
 * The UrlManager class provides utility methods for managing URLs and HTTP redirects.
 */
class UrlManager
{
    private static ?string $baseUrl = null;

    /**
     * Configure an explicit canonical base URL from app/config.php.
     * Passing an empty string clears the override.
     *
     * @throws \InvalidArgumentException When the URL is not a safe HTTP(S) base URL.
     */
    public static function SetBaseUrl(string $url): void
    {
        $url = trim($url);

        if ($url === '')
        {
            self::$baseUrl = null;
            return;
        }

        if (preg_match('/[\x00-\x20\x7F]/', $url) === 1)
            throw new \InvalidArgumentException('Invalid base_url configuration.');

        $parts = parse_url($url);

        if (!is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
            || !is_string($parts['host'])
            || $parts['host'] === ''
            || preg_match('/^[A-Za-z0-9._\-\[\]:]+$/', $parts['host']) !== 1
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment']))
            throw new \InvalidArgumentException('Invalid base_url configuration.');

        $path = isset($parts['path']) && is_string($parts['path']) ? trim($parts['path'], '/') : '';

        if ($path !== '' && (str_contains($path, '\\') || preg_match('#(^|/)\.{1,2}(/|$)#', $path) === 1))
            throw new \InvalidArgumentException('Invalid base_url configuration.');

        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        self::$baseUrl = strtolower((string) $parts['scheme']) . '://' . strtolower($parts['host']) . $port
            . ($path !== '' ? '/' . $path : '') . '/';
    }

    /**
     * Refresh the current page after a specified time.
     *
     * @param int $time The time in seconds before the page should refresh.
     * @return bool True if the refresh header was set successfully, false otherwise.
     */
    public static function Refresh(int $time = 0): bool
    {
        header('Refresh:' . $time);
        return true;
    }

    /**
     * Redirect to a specified URL with optional query parameters.
     *
     * @param string $url    The URL to redirect to.
     * @param array  $params An associative array of query parameters (optional).
     * @return bool True if the redirect header was set successfully, false otherwise.
     */
    public static function Redirect(string $url = './', array $params = array()): void
    {
        header('Location: ' . $url . (!empty($params) ? ('?' . http_build_query($params)) : ''));
        die();
    }

    /**
     * Permanently redirect to a specified URL. Used to point old thread URLs at
     * their current slug.
     *
     * @param string $url The URL to redirect to.
     * @return void
     */
    public static function RedirectPermanent(string $url): void
    {
        header('Location: ' . $url, true, 301);
        die();
    }

    /**
     * Build a thread URL with its readable slug.
     *
     * @param int    $threadID The thread ID.
     * @param string $slug     The thread slug.
     * @param int    $page     The thread page.
     *
     * @return string The absolute thread URL.
     */
    public static function ThreadUrl(int $threadID, string $slug, int $page = 1): string
    {
        if ($slug === '')
            $slug = 'thread';

        return self::GetPath() . 'thread/' . $threadID . '/' . rawurlencode($slug) . '/page/' . $page;
    }

    /**
     * Get the base URL path for the current application.
     *
     * Always returns a value with a trailing slash and forward slashes so it can
     * be safely concatenated with relative routes such as "login" or "forum/1".
     *
     * @return string The base URL (e.g., "https://example.com/myapp/").
     */
    public static function GetPath(): string
    {
        if (self::$baseUrl !== null)
            return self::$baseUrl;

        $protocol = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https://' : 'http://';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';

        // The Host header is client-controlled. Keep only characters that are valid
        // in a hostname, IPv6 literal, or host:port pair so the base URL cannot break
        // out of HTML attributes or inline JavaScript strings.
        if (!is_string($host) || !preg_match('/^[A-Za-z0-9._\-:\[\]]+$/', $host))
            $host = 'localhost';

        $script = $_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? '/index.php';
        $directory = rtrim(str_replace('\\', '/', dirname($script)), '/');

        if ($directory === '.' || $directory === '/')
            $directory = '';

        return $protocol . $host . $directory . '/';
    }
}

?>