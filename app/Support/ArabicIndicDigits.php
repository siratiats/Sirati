<?php

namespace App\Support;

final class ArabicIndicDigits
{
    /**
     * Maps Arabic-Indic digits to ASCII and, when they sit between two digits,
     * the Arabic thousands separator (U+066C `٬`) to `,` and the Arabic decimal
     * separator (U+066B `٫`) to `.`.
     *
     * The separator mapping is positional (digit-flanked only) so Arabic text
     * punctuation outside numbers is never rewritten.
     */
    public static function normalize(string $text): string
    {
        $text = strtr($text, [
            '٠' => '0',
            '١' => '1',
            '٢' => '2',
            '٣' => '3',
            '٤' => '4',
            '٥' => '5',
            '٦' => '6',
            '٧' => '7',
            '٨' => '8',
            '٩' => '9',
        ]);

        $text = preg_replace('/(?<=[0-9])\x{066C}(?=[0-9])/u', ',', $text) ?? $text;

        return preg_replace('/(?<=[0-9])\x{066B}(?=[0-9])/u', '.', $text) ?? $text;
    }
}
