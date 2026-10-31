<?php

namespace App\Support\Format;

use Illuminate\Support\Number;

class CompactRupiah
{
    /**
     * Indonesian short scale: 1.500.000 → "Rp 1,5 Jt", 2.350.000.000 → "Rp 2,35 M".
     */
    public static function format(float|int|string $amount): string
    {
        $amount = (float) $amount;
        $sign = $amount < 0 ? '-' : '';
        $absolute = abs($amount);

        foreach ([1e12 => 'T', 1e9 => 'M', 1e6 => 'Jt', 1e3 => 'Rb'] as $unit => $suffix) {
            // Compare after rounding so 999.999 reads "1 Jt", not "1.000 Rb".
            if (($scaled = round($absolute / $unit, 2)) >= 1) {
                return "{$sign}Rp ".Number::format($scaled, maxPrecision: 2, locale: 'id')." {$suffix}";
            }
        }

        return "{$sign}Rp ".Number::format($absolute, locale: 'id');
    }
}
