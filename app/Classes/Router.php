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
            return Request::Segments();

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

    /**
     * Read a positive integer from an explicit segment list.
     *
     * @param string[] $segments
     */
    public static function PositiveInt(array $segments, int $index): ?int
    {
        $value = $segments[$index] ?? null;

        if (!is_string($value) || $value === '' || !ctype_digit($value))
            return null;

        $number = (int) $value;

        return $number > 0 ? $number : null;
    }

    /**
     * Read a page number from a `.../page/{number}` route.
     *
     * @param string[] $segments
     */
    public static function PageNumber(array $segments, int $pageIndex, string $marker = 'page'): ?int
    {
        if (($segments[$pageIndex - 1] ?? '') !== $marker)
            return null;

        return self::PositiveInt($segments, $pageIndex);
    }
}

?>
