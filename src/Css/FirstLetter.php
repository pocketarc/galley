<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Html\Language;

final class FirstLetter
{
    public static function range(string $text, ?string $base, array $languageChanges = []): array
    {
        if (!preg_match('/\A(\p{Zs}*+)[\p{P}\p{Zs}]*+[\p{L}\p{N}\p{S}]/u', $text, $match)) {
            return [0, 0];
        }
        $start = strlen($match[1]);
        $end = strlen($match[0]);
        if (strtolower(substr($text, $end - 1, 2)) === 'ij') {
            $language = $base;
            foreach ($languageChanges as $offset => $change) {
                if ($offset >= $end) {
                    break;
                }
                $language = $change->tag ?? $base;
            }
            $next = array_key_exists($end, $languageChanges)
                ? ($languageChanges[$end]->tag ?? $base) : $language;
            if (Language::isDutch($language) && Language::isDutch($next)) {
                ++$end;
            }
        }
        // CSS counts opening punctuation and dashes only before the first letter.
        preg_match('/[^\P{P}(\[{\-]*+/Au', $text, $suffix, 0, $end);

        return [$start, $end - $start + strlen($suffix[0])];
    }
}
