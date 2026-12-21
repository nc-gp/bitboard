<?php

declare(strict_types=1);

namespace App\Classes;

use App\Forum\Controllers\SettingsController;
use Throwable;

/**
 * Imports provider-supplied avatar images using the forum's avatar rules.
 */
final class AvatarImporter
{
    /**
     * Download an HTTPS avatar URL and store it as a local avatar.
     */
    public static function FromUrl(string $url, object $forumData): ?string
    {
        if ($url === '' || !(bool) ($forumData->avatar_uploads ?? true))
            return null;

        try
        {
            $maxBytes = max(1, (int) ($forumData->avatar_max_size ?? 2048)) * 1024;
            $bytes = self::Download($url, $maxBytes);

            return $bytes === null ? null : self::FromBytes($bytes, $forumData);
        }
        catch (Throwable $e)
        {
            Log::Warning('BitBoard provider avatar import failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Validate image bytes against the forum's avatar rules and store them locally.
     */
    public static function FromBytes(string $bytes, object $forumData): ?string
    {
        if ($bytes === '' || !(bool) ($forumData->avatar_uploads ?? true))
            return null;

        $maxBytes = max(1, (int) ($forumData->avatar_max_size ?? 2048)) * 1024;

        if (strlen($bytes) > $maxBytes)
            return null;

        $info = @getimagesizefromstring($bytes);

        if ($info === false || !isset($info['mime']))
            return null;

        $mime = strtolower((string) $info['mime']);

        if (class_exists(\finfo::class))
        {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = @$finfo->buffer($bytes);

            if (is_string($detected) && $detected !== '')
                $mime = strtolower($detected);
        }

        $formats = (string) ($forumData->avatar_formats ?? 'jpg,png,webp,gif');
        $mimeMap = SettingsController::AvatarMimeMap($formats);

        if (!isset($mimeMap[$mime]))
            return null;

        $width = (int) ($info[0] ?? 0);
        $height = (int) ($info[1] ?? 0);
        $maxWidth = max(0, (int) ($forumData->avatar_max_width ?? 0));
        $maxHeight = max(0, (int) ($forumData->avatar_max_height ?? 0));

        if ($width <= 0 || $height <= 0
            || ($maxWidth > 0 && $width > $maxWidth)
            || ($maxHeight > 0 && $height > $maxHeight))
            return null;

        $directory = self::Directory();

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory))
            return null;

        $name = bin2hex(random_bytes(16)) . '.' . $mimeMap[$mime];
        $path = $directory . '/' . $name;

        if (@file_put_contents($path, $bytes, LOCK_EX) === false)
        {
            @unlink($path);
            return null;
        }

        return $name;
    }

    /**
     * Delete a previously imported avatar file when registration is rolled back.
     */
    public static function Delete(?string $avatarName): void
    {
        if ($avatarName === null || $avatarName === '' || $avatarName === 'default.webp' || $avatarName !== basename($avatarName))
            return;

        $path = self::Directory() . '/' . $avatarName;

        if (is_file($path))
            @unlink($path);
    }

    private static function Directory(): string
    {
        return dirname(__DIR__, 2) . '/assets/images/avatars';
    }

    private static function Download(string $url, int $maxBytes): ?string
    {
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) === 1)
            return null;

        $parts = parse_url($url);

        if (!is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || !isset($parts['host'])
            || $parts['host'] === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443))
            return null;

        if (function_exists('curl_init'))
            return self::DownloadWithCurl($url, $maxBytes);

        return self::DownloadWithStreams($url, $maxBytes);
    }

    private static function DownloadWithCurl(string $url, int $maxBytes): ?string
    {
        $data = '';
        $tooLarge = false;
        $curl = curl_init($url);

        if ($curl === false)
            return null;

        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: image/*', 'User-Agent: BitBoard-Login/1.0'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$data, &$tooLarge, $maxBytes): int {
                if (strlen($data) + strlen($chunk) > $maxBytes)
                {
                    $tooLarge = true;
                    return 0;
                }

                $data .= $chunk;

                return strlen($chunk);
            },
        ]);

        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        if ($ok === false || $tooLarge || $status !== 200 || $data === '')
            return null;

        return $data;
    }

    private static function DownloadWithStreams(string $url, int $maxBytes): ?string
    {
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => "Accept: image/*\r\nUser-Agent: BitBoard-Login/1.0\r\n",
            'timeout' => 10,
            'ignore_errors' => true,
            'follow_location' => 0,
        ]]);

        $handle = @fopen($url, 'rb', false, $context);

        if (!is_resource($handle))
            return null;

        try
        {
            $meta = stream_get_meta_data($handle);
            $status = 0;

            foreach ((array) ($meta['wrapper_data'] ?? []) as $line)
            {
                if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1)
                    $status = (int) $match[1];
            }

            if ($status !== 200)
                return null;

            $data = '';

            while (!feof($handle))
            {
                $chunk = fread($handle, 8192);

                if ($chunk === false)
                    return null;

                if ($chunk === '')
                    break;

                $data .= $chunk;

                if (strlen($data) > $maxBytes)
                    return null;
            }

            return $data === '' ? null : $data;
        }
        finally
        {
            fclose($handle);
        }
    }
}

?>
