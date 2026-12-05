<?php

namespace App\Support;

class Money
{
    public static function parse($value): ?string
    {
        $text = trim((string) $value);
        $text = preg_replace('/^(?:INR|Rs\.?|₹)\s*/ui', '', $text);
        // Oracle exports legitimate sub-rupee values such as .04 without a leading zero.
        if (preg_match('/^(-?)\.(\d{1,2})$/D', $text, $fraction)) {
            $text = $fraction[1].'0.'.$fraction[2];
        }
        if (! preg_match('/^-?(?:\d{1,16}|\d{1,3}(?:,\d{2,3})+)(?:\.\d{1,2})?$/D', $text)) {
            return null;
        }
        $text = str_replace(',', '', $text);
        $negative = str_starts_with($text, '-');
        $text = ltrim($text, '-');
        $parts = explode('.', $text);
        $whole = ltrim($parts[0], '0');
        $whole = $whole === '' ? '0' : $whole;

        return ($negative ? '-' : '').$whole.'.'.str_pad($parts[1] ?? '', 2, '0');
    }

    public static function format($value): string
    {
        // Preserve exact database decimals, including totals above float's paise precision.
        $text = trim((string) $value);
        if (! preg_match('/^(-?)([0-9]+)(?:\\.([0-9]{1,2}))?$/D', $text, $parts)) {
            $text = number_format((float) $value, 2, '.', '');
            preg_match('/^(-?)([0-9]+)\\.([0-9]{2})$/D', $text, $parts);
        }
        $whole = ltrim($parts[2], '0') ?: '0';
        $fraction = str_pad($parts[3] ?? '', 2, '0');
        $sign = $whole === '0' && $fraction === '00' ? '' : $parts[1];
        if (strlen($whole) > 3) {
            $whole = preg_replace('/\\B(?=(\\d{2})+(?!\\d))/', ',', substr($whole, 0, -3)).','.substr($whole, -3);
        }

        return $sign.$whole.'.'.$fraction;
    }
}
