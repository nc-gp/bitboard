<?php

declare(strict_types=1);

namespace App\Classes;

use DOMDocument;
use DOMElement;

/**
 * Finds links to other sites for ranks that may not post them.
 *
 * Links within the forum are always allowed, as are links that were already
 * there: in the text being edited, or in the thread being replied to, so
 * members can still quote each other and correct their own posts.
 */
class LinkPolicy
{
    /**
     * Whether the signed-in member may post links to other sites.
     */
    public static function IsAllowed(): bool
    {
        return SessionManager::HasPermission(Permissions::POSTING_LINKS);
    }

    /**
     * List the external links and web addresses in stored HTML.
     *
     * @return list<string>
     */
    public static function InHtml(string $html): array
    {
        if ($html === '')
            return [];

        $links = [];

        if (class_exists(DOMDocument::class))
        {
            $document = new DOMDocument('1.0', 'UTF-8');
            $previous = libxml_use_internal_errors(true);
            $loaded = $document->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            foreach ($loaded ? ['a' => 'href', 'img' => 'src'] : [] as $tag => $attribute)
            {
                foreach ($document->getElementsByTagName($tag) as $element)
                {
                    $url = $element instanceof DOMElement ? self::Normalize($element->getAttribute($attribute)) : '';

                    if (self::IsExternal($url))
                        $links[] = $url;
                }
            }
        }

        // Block tags separate words, inline tags do not.
        $text = preg_replace('/<\/?(?:p|div|br|li|ul|ol|h[1-6]|hr|pre|blockquote|table|tr|td|th|figure|figcaption|img)\b[^>]*>/i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return array_values(array_unique(array_merge($links, self::InText($text))));
    }

    /**
     * List the external web addresses in plain text.
     *
     * @return list<string>
     */
    public static function InText(string $text): array
    {
        if (!preg_match_all('~(?:https?|ftp)://[^\s<>"\']+|(?<![\w.@/])www\.[^\s<>"\']+~i', $text, $matches))
            return [];

        $links = [];

        foreach ($matches[0] as $match)
        {
            $url = self::Normalize(rtrim($match, '.,;:!?)]}*_~`'));

            if (stripos($url, 'www.') === 0)
                $url = 'http://' . $url;

            if (self::IsExternal($url))
                $links[] = $url;
        }

        return array_values(array_unique($links));
    }

    /**
     * Keep only the links that are not in the thread yet.
     *
     * @param list<string> $links
     *
     * @return list<string>
     */
    public static function NotInThread(Database $db, int $threadID, array $links): array
    {
        $known = [];
        $hosts = [];

        foreach ($links as $link)
        {
            $host = (string) parse_url($link, PHP_URL_HOST);

            if ($host !== '')
                $hosts[$host] = true;
        }

        foreach (array_slice(array_keys($hosts), 0, 10) as $host)
        {
            $pattern = '%' . addcslashes((string) $host, '!%_') . '%';
            $pattern = str_replace('\\', '!', $pattern);
            $rows = $db->Query("SELECT thread_content AS content FROM bit_threads WHERE id = ? AND thread_content LIKE ? ESCAPE '!'
                UNION ALL SELECT post_content FROM bit_posts WHERE thread_id = ? AND post_content LIKE ? ESCAPE '!'",
                $threadID, $pattern, $threadID, $pattern)->FetchAll();

            foreach ($rows as $row)
                $known = array_merge($known, self::InHtml((string) $row['content']));
        }

        return array_values(array_diff($links, $known));
    }

    /**
     * Read an address the way browsers do: no control characters, and
     * backslashes count as slashes.
     */
    private static function Normalize(string $url): string
    {
        return str_replace('\\', '/', preg_replace('/[\x00-\x20]+/', '', $url) ?? '');
    }

    /**
     * Whether a normalized address leaves the forum.
     */
    private static function IsExternal(string $url): bool
    {
        if (!str_starts_with($url, '//') && !preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url))
            return false;

        $host = (string) parse_url($url, PHP_URL_HOST);
        $ownHost = (string) parse_url(UrlManager::GetPath(), PHP_URL_HOST);

        return $host === '' || strcasecmp($host, $ownHost) !== 0;
    }
}
