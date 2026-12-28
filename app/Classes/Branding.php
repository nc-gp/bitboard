<?php

declare(strict_types=1);

namespace App\Classes;

use App\Forum\Controllers\SettingsController;
use RuntimeException;
use Throwable;

/**
 * Forum logo, header banner, and footer logo uploaded in the admin panel.
 *
 * An empty setting means the image of the active theme is used. Each image can be turned off,
 * and the banner can be a plain color instead.
 */
final class Branding
{
    public const IMAGES = [
        'logo' => ['column' => 'forum_logo', 'theme_file' => 'logo.webp', 'modes' => ['image', 'none']],
        'banner' => ['column' => 'forum_banner', 'theme_file' => 'bg.webp', 'modes' => ['image', 'color', 'none']],
        'footer_logo' => ['column' => 'forum_footer_logo', 'theme_file' => 'bb.webp', 'modes' => ['image', 'none']],
    ];

    public const MAX_SIZE_KB = 5120;
    public const MAX_DIMENSION = 5000;

    /**
     * What is shown in place of the image: "image", "color" (banner only), or "none".
     */
    public static function Mode(object $settings, string $image): string
    {
        $mode = (string) ($settings->{self::IMAGES[$image]['column'] . '_mode'} ?? '');

        if (!in_array($mode, self::IMAGES[$image]['modes'], true))
            return 'image';

        return $mode === 'color' && self::BannerColor($settings) === '' ? 'image' : $mode;
    }

    public static function BannerColor(object $settings): string
    {
        return AccentColor::Normalize((string) ($settings->forum_banner_color ?? ''));
    }

    /**
     * Style attribute of the banner element, or an empty string for the banner of the theme.
     */
    public static function BannerStyle(object $settings): string
    {
        $url = self::CustomUrl($settings, 'banner');
        $style = match (self::Mode($settings, 'banner'))
        {
            'none' => 'background: none',
            'color' => 'background: ' . self::BannerColor($settings) . '; opacity: 1',
            default => $url === '' ? '' : "background-image: url('" . Template::Escape($url) . "')",
        };

        return $style === '' ? '' : ' style="' . $style . '"';
    }

    /**
     * Choose between the image, a color, and nothing. The uploaded image is kept.
     *
     * @return string Translation key of the error, or an empty string on success.
     */
    public static function SetMode(Database $db, string $image, string $mode, string $color): string
    {
        if (!in_array($mode, self::IMAGES[$image]['modes'], true))
            return 'admin.errors.invalid_request';

        $column = self::IMAGES[$image]['column'];

        if ($mode !== 'color')
        {
            $db->Query("UPDATE bit_settings SET {$column}_mode = ? WHERE settings_key = 'core'", $mode);
            return '';
        }

        $color = AccentColor::Normalize($color);

        if ($color === '')
            return 'admin.branding.accent_invalid';

        $db->Query("UPDATE bit_settings SET forum_banner_mode = 'color', forum_banner_color = ? WHERE settings_key = 'core'", $color);

        return '';
    }

    /**
     * URL of the uploaded image, or an empty string when there is none.
     */
    public static function CustomUrl(object $settings, string $image): string
    {
        $file = self::FileName($settings, $image);

        return $file === '' ? '' : UrlManager::GetPath() . 'assets/images/branding/' . $file;
    }

    /**
     * URL of the uploaded image, or of the theme's own one.
     */
    public static function Url(object $settings, string $image, string $theme): string
    {
        $custom = self::CustomUrl($settings, $image);

        if ($custom !== '')
            return $custom;

        $file = self::IMAGES[$image]['theme_file'];

        if (!is_file(dirname(__DIR__, 2) . '/themes/' . $theme . '/images/' . $file))
            $theme = 'default';

        return UrlManager::GetPath() . 'themes/' . rawurlencode($theme) . '/images/' . $file;
    }

    /**
     * Largest accepted file in kilobytes, including the limits of the server.
     */
    public static function MaxSizeKb(): int
    {
        $limits = [self::MAX_SIZE_KB];

        foreach (['upload_max_filesize', 'post_max_size'] as $option)
        {
            $value = trim((string) ini_get($option));
            $factor = ['k' => 1, 'm' => 1024, 'g' => 1048576][strtolower(substr($value, -1))] ?? 1 / 1024;
            $limit = (int) ((float) $value * $factor);

            if ($limit > 0)
                $limits[] = $limit;
        }

        return min($limits);
    }

    public static function SizeLabel(): string
    {
        $size = self::MaxSizeKb();

        return $size % 1024 === 0 ? ($size / 1024) . ' MB' : $size . ' KB';
    }

    /**
     * Check and save an uploaded image in place of the current one.
     *
     * @return string Translation key of the error, or an empty string on success.
     */
    public static function Store(Database $db, object $settings, string $image, ?array $file): string
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;

        if ($error === UPLOAD_ERR_NO_FILE)
            return 'admin.branding.no_file';

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE)
            return 'admin.branding.too_large';

        if ($error !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name']))
            return 'admin.branding.store_failed';

        $size = (int) filesize($file['tmp_name']);

        if ($size <= 0 || $size > self::MAX_SIZE_KB * 1024)
            return 'admin.branding.too_large';

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $extension = array_search($mime, SettingsController::AVATAR_FORMAT_MIME, true);
        $dimensions = $extension === false ? false : @getimagesize($file['tmp_name']);

        if ($dimensions === false)
            return 'admin.branding.invalid_image';

        if ($dimensions[0] > self::MAX_DIMENSION || $dimensions[1] > self::MAX_DIMENSION)
            return 'admin.branding.too_many_pixels';

        // A new name every time keeps browsers from showing the previous image.
        $name = $image . '-' . bin2hex(random_bytes(8)) . '.' . $extension;
        $directory = self::Directory();

        if ((!is_dir($directory) && !@mkdir($directory, 0775, true))
            || !@move_uploaded_file($file['tmp_name'], $directory . '/' . $name))
            return 'admin.branding.store_failed';

        try
        {
            self::Save($db, $settings, $image, $name);
        }
        catch (Throwable $e)
        {
            @unlink($directory . '/' . $name);
            throw $e;
        }

        return '';
    }

    /**
     * Return to the image of the theme.
     */
    public static function Reset(Database $db, object $settings, string $image): void
    {
        self::Save($db, $settings, $image, '');
    }

    private static function Save(Database $db, object $settings, string $image, string $name): void
    {
        if (!isset(self::IMAGES[$image]))
            throw new RuntimeException('Unknown forum image: ' . $image);

        $previous = self::FileName($settings, $image);

        $column = self::IMAGES[$image]['column'];

        // A new image, like the one of the theme, is meant to be seen.
        $db->Query("UPDATE bit_settings SET {$column} = ?, {$column}_mode = 'image' WHERE settings_key = 'core'", $name);

        if ($previous !== '')
            @unlink(self::Directory() . '/' . $previous);
    }

    private static function FileName(object $settings, string $image): string
    {
        $name = (string) ($settings->{self::IMAGES[$image]['column']} ?? '');

        if (preg_match('/^(logo|banner|footer_logo)-[a-f0-9]{16}\.(jpg|png|webp|gif)$/D', $name) !== 1)
            return '';

        return is_file(self::Directory() . '/' . $name) ? $name : '';
    }

    private static function Directory(): string
    {
        return dirname(__DIR__, 2) . '/assets/images/branding';
    }
}
