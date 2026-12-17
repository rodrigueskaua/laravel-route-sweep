<?php

namespace RodriguesKaua\RouteSweep;

final class Format
{
    public static function ms(float $ms): string
    {
        return self::decimal($ms >= 1000 ? sprintf('%.2f s', $ms / 1000) : sprintf('%.0f ms', $ms));
    }

    public static function kb(float $kb): string
    {
        return self::decimal(sprintf('%.1f', $kb));
    }

    public static function size(int $bytes): string
    {
        return $bytes >= 1048576
            ? self::decimal(sprintf('%.1f MB', $bytes / 1048576))
            : self::decimal(sprintf('%.1f KB', $bytes / 1024));
    }

    public static function decimal(string $number): string
    {
        $separator = trans('route-sweep::messages.decimal');

        return is_string($separator) && $separator !== '.' ? str_replace('.', $separator, $number) : $number;
    }
}
