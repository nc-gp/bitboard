<?php

declare(strict_types=1);

namespace App\Classes;

/**
 * Accent color chosen in the admin panel.
 *
 * The other shades are worked out from it for the light and the dark scheme, so that text
 * stays readable with any color. An empty setting means the colors of the active theme are used.
 */
final class AccentColor
{
    /** Accent of the bundled theme, offered in the color field until another one is saved. */
    public const DEFAULT = '#7127c3';

    public const PRESETS = [
        'blue' => '#1d4ed8',
        'teal' => '#0f766e',
        'green' => '#15803d',
        'yellow' => '#facc15',
        'orange' => '#ea580c',
        'red' => '#b91c1c',
        'pink' => '#be185d',
        'graphite' => '#475569',
    ];

    private const WHITE = [255, 255, 255];
    private const BLACK = [0, 0, 0];

    /** Backgrounds of cards and rows, which are harder to read on than the page itself. */
    private const LIGHT_SURFACE = [230, 230, 230];
    private const DARK_SURFACE = [26, 26, 26];

    /** Ordinary text of both schemes, which also appears on backgrounds tinted with the accent. */
    private const LIGHT_BODY_TEXT = [65, 84, 98];
    private const DARK_BODY_TEXT = [187, 198, 206];

    /** Smallest contrast of normal text required by WCAG AA. */
    private const TEXT_CONTRAST = 4.5;

    /**
     * The color as lowercase #rrggbb, or an empty string when it is not one.
     */
    public static function Normalize(string $color): string
    {
        $color = strtolower(trim($color));

        return preg_match('/^#[0-9a-f]{6}$/D', $color) === 1 ? $color : '';
    }

    /**
     * Style element that replaces the accent of the theme, or an empty string without a custom color.
     */
    public static function StyleTag(object $settings): string
    {
        $color = self::Normalize((string) ($settings->forum_accent ?? ''));

        if ($color === '')
            return '';

        $light = self::Declarations(self::Shades($color, false));
        $dark = self::Declarations(self::Shades($color, true));

        return "\n\t<style id=\"accent-color\">"
            . ':root:not([data-theme="dark"]){' . $light . '}'
            . '@media (prefers-color-scheme:dark){:root:not([data-theme]){' . $dark . '}}'
            . ':root[data-theme="dark"]{' . $dark . '}'
            . '</style>';
    }

    /**
     * CSS variables of one color scheme.
     *
     * @return array<string, string>
     */
    public static function Shades(string $color, bool $dark): array
    {
        $accent = [
            (int) hexdec(substr($color, 1, 2)),
            (int) hexdec(substr($color, 3, 2)),
            (int) hexdec(substr($color, 5, 2)),
        ];
        $surface = $dark ? self::DARK_SURFACE : self::LIGHT_SURFACE;
        $away = $dark ? self::WHITE : self::BLACK;

        // Only near-black on dark and near-white on light change here: buttons would vanish otherwise.
        $primary = self::Shift($accent, $away, $dark ? self::DARK_SURFACE : self::WHITE, 1.3);
        $inverse = self::Contrast($primary, self::WHITE) >= self::TEXT_CONTRAST ? self::WHITE : self::BLACK;

        $hover = self::Mix($primary, self::WHITE, 0.15);

        if ($hover === $primary || self::Contrast($hover, $inverse) < self::TEXT_CONTRAST)
            $hover = self::Mix($primary, self::BLACK, 0.12);

        // The darker hover of a color with black text can fall short too.
        if (self::Contrast($hover, $inverse) < self::TEXT_CONTRAST)
            $hover = self::Mix($primary, self::WHITE, 0.15);

        $text = self::Shift($primary, $away, $surface, self::TEXT_CONTRAST);

        $shades = [
            '--primary' => self::Hex($primary),
            '--primary-hover' => self::Hex($hover),
            '--primary-focus' => self::Rgba($primary, self::TintStrength($primary, $dark)),
            '--primary-inverse' => self::Hex($inverse),
            '--primary-text' => self::Hex($text),
            '--primary-deep' => self::Hex(self::Mix($primary, self::BLACK, 0.55)),
            '--primary-deepest' => self::Hex(self::Mix($primary, self::BLACK, 0.8)),
            '--focus-ring' => self::Rgba($text, 0.7),
            '--link-color' => self::Hex($text),
        ];

        // The marks of checked fields are images, white by default.
        if ($inverse === self::BLACK)
        {
            $shades['--icon-checkbox'] = self::Icon("%3Cpolyline points='20 6 9 17 4 12'%3E%3C/polyline%3E");
            $shades['--icon-minus'] = self::Icon("%3Cline x1='5' y1='12' x2='19' y2='12'%3E%3C/line%3E");
        }

        return $shades;
    }

    /**
     * WCAG contrast ratio of two colors, from 1 to 21.
     */
    public static function Contrast(array $first, array $second): float
    {
        $a = self::Luminance($first);
        $b = self::Luminance($second);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    /**
     * Move a color towards another one until it stands out from the background.
     */
    private static function Shift(array $color, array $towards, array $background, float $contrast): array
    {
        $shifted = $color;

        for ($step = 1; $step <= 50 && self::Contrast($shifted, $background) < $contrast; $step++)
            $shifted = self::Mix($color, $towards, $step / 50);

        return $shifted;
    }

    /**
     * Opacity of tinted backgrounds: 0.4 as in the bundled theme, less when text would be hard to read.
     */
    private static function TintStrength(array $primary, bool $dark): float
    {
        $page = $dark ? self::BLACK : self::WHITE;
        $body = $dark ? self::DARK_BODY_TEXT : self::LIGHT_BODY_TEXT;
        $percent = 40;

        while ($percent > 15 && self::Contrast(self::Mix($page, $primary, $percent / 100), $body) < self::TEXT_CONTRAST)
            $percent -= 5;

        return $percent / 100;
    }

    private static function Mix(array $color, array $with, float $amount): array
    {
        return array_map(
            static fn (int $from, int $to): int => (int) round($from + ($to - $from) * $amount),
            $color,
            $with
        );
    }

    private static function Luminance(array $color): float
    {
        $linear = array_map(static function (int $channel): float {
            $value = $channel / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, $color);

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }

    private static function Hex(array $color): string
    {
        return sprintf('#%02x%02x%02x', ...$color);
    }

    private static function Rgba(array $color, float $alpha): string
    {
        return 'rgba(' . implode(', ', $color) . ', ' . number_format($alpha, 2, '.', '') . ')';
    }

    private static function Icon(string $shape): string
    {
        return "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='24' height='24' viewBox='0 0 24 24' "
            . "fill='none' stroke='rgb(0, 0, 0)' stroke-width='4' stroke-linecap='round' stroke-linejoin='round'%3E"
            . $shape . '%3C/svg%3E")';
    }

    private static function Declarations(array $shades): string
    {
        $css = '';

        foreach ($shades as $name => $value)
            $css .= $name . ':' . $value . ';';

        return $css;
    }
}
