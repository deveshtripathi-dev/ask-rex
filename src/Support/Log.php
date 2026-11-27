<?php

namespace AskRex\Support;

/**
 * Appends lines to log files in the service's log folder (config log_dir, default storage/logs).
 */
class Log
{
    private static string $dir = '';

    public static function setDirectory(string $dir): void
    {
        self::$dir = rtrim($dir, '/\\');
    }

    public static function write(string $file, string $text): void
    {
        $dir = self::$dir !== '' ? self::$dir : dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($dir . '/' . basename($file), rtrim($text, "\n") . "\n", FILE_APPEND | LOCK_EX);
    }
}
