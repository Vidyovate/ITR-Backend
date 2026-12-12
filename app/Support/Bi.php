<?php

namespace App\Support;

use Illuminate\Support\Facades\App;

/** Bilingual text helpers. Every user-facing message is an {en, hi} pair. */
final class Bi
{
    public static function t(string $en, string $hi): array
    {
        return ['en' => $en, 'hi' => $hi];
    }

    /** Pick the current locale from an {en, hi} pair. */
    public static function pick(array|string|null $pair, ?string $lang = null): string
    {
        if (!is_array($pair)) {
            return (string) $pair;
        }
        $lang ??= App::getLocale();

        return (string) ($pair[$lang] ?? $pair['en'] ?? reset($pair));
    }
}
