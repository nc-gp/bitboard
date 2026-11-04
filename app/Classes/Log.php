<?php

declare(strict_types=1);

namespace App\Classes;

use Throwable;

/**
 * Small dependency-free file logger for application and operational errors.
 */
class Log
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    public static function Error(string $message, array $context = []): void
    {
        self::Write('error', $message, $context);
    }

    public static function Warning(string $message, array $context = []): void
    {
        self::Write('warning', $message, $context);
    }

    public static function Info(string $message, array $context = []): void
    {
        self::Write('info', $message, $context);
    }

    public static function Exception(Throwable $exception, string $message = ''): void
    {
        self::Write('error', $message !== '' ? $message : $exception->getMessage(), [
            'exception' => $exception,
        ]);
    }

    public static function Write(string $level, string $message, array $context = []): void
    {
        $path = self::Path();
        $directory = dirname($path);

        if (!is_dir($directory) && !@mkdir($directory, 0775, true))
            return;

        self::Rotate($path);

        $entry = [
            'time' => date('c'),
            'level' => strtoupper($level),
            'message' => $message,
        ];

        if (PHP_SAPI !== 'cli')
        {
            $entry['request'] = [
                'method' => $_SERVER['REQUEST_METHOD'] ?? '',
                'uri' => $_SERVER['REQUEST_URI'] ?? '',
                'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
            ];
        }

        if (!empty($context))
            $entry['context'] = self::Normalize($context);

        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($line === false)
            $line = '{"level":"' . addslashes(strtoupper($level)) . '","message":"log encoding failed"}';

        @file_put_contents($path, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    public static function Path(): string
    {
        return dirname(__DIR__, 2) . '/app/storage/logs/bitboard.log';
    }

    private static function Rotate(string $path): void
    {
        if (!is_file($path) || filesize($path) < self::MAX_BYTES)
            return;

        @rename($path, $path . '.1');
    }

    private static function Normalize(mixed $value): mixed
    {
        if ($value instanceof Throwable)
        {
            return [
                'class' => get_class($value),
                'message' => $value->getMessage(),
                'file' => $value->getFile(),
                'line' => $value->getLine(),
                'trace' => $value->getTraceAsString(),
            ];
        }

        if (is_array($value))
        {
            $normalized = [];

            foreach ($value as $key => $item)
                $normalized[$key] = self::Normalize($item);

            return $normalized;
        }

        if (is_object($value))
            return ['class' => get_class($value)];

        if (is_resource($value))
            return ['resource' => get_resource_type($value)];

        return $value;
    }
}

?>
