<?php

namespace App\Domain\Assistant\Rules;

use Illuminate\Support\Str;

final class TextNormalizer
{
    public static function normalize(string $text): string
    {
        $ascii = Str::ascii(mb_strtolower(trim($text)));
        $noPunct = (string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $ascii);

        return trim((string) preg_replace('/\s+/', ' ', $noPunct));
    }
}
