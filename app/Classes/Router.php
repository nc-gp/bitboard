<?php

declare(strict_types=1);

namespace App\Classes;

/**
 * Small shared helper for the front-controller route segments.
 */
class Router
{
    /**
     * @return string[]
     */
    public static function Segments(?string $action = null): array
    {
        if ($action === null)
            $action = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '';

        return $action === '' ? [] : explode('/', $action);
    }

    public static function First(): string
    {
        return self::Segments()[0] ?? '';
    }

    public static function Segment(int $index, string $default = ''): string
    {
        $segments = self::Segments();

        return isset($segments[$index]) && is_string($segments[$index])
            ? $segments[$index]
            : $default;
    }

    public static function IntSegment(int $index): ?int
    {
        $value = self::Segment($index);

        return $value !== '' && ctype_digit($value) ? (int) $value : null;
    }
}

?>
