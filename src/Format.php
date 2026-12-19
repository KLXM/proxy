<?php

namespace Klxm\Proxy;

/** @internal */
final class Format
{
    /** "1,5 MB" */
    public static function bytes(int $bytes, string $decimal = ',', string $thousands = '.'): string
    {
        return match (true) {
            $bytes >= 1_073_741_824 => number_format($bytes / 1_073_741_824, 2, $decimal, $thousands) . ' GB',
            $bytes >= 1_048_576 => number_format($bytes / 1_048_576, 1, $decimal, $thousands) . ' MB',
            default => number_format($bytes / 1024, 0, $decimal, $thousands) . ' KB',
        };
    }

    /** "30 Tage", "1 Std." – lifetime in the overview */
    public static function seconds(int $seconds): string
    {
        return match (true) {
            $seconds >= 86400 && 0 === $seconds % 86400 => ($seconds / 86400) . ' d',
            $seconds >= 3600 && 0 === $seconds % 3600 => ($seconds / 3600) . ' h',
            $seconds >= 60 => intdiv($seconds, 60) . ' min',
            default => $seconds . ' s',
        };
    }
}
