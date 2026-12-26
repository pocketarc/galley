<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class FirstLetter
{
    public static function from(string $text, string $base, array $languageChanges = []): string
    {
        $start = strspn($text, ' ');
        if (!preg_match('/[\p{P} ]*+[\p{L}\p{N}\p{S}]/Au', $text, $match, 0, $start)) {
            return '';
        }
        $end = $start + strlen($match[0]);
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
            if (preg_match('/\Anl(?:-|\z)/i', $language) && preg_match('/\Anl(?:-|\z)/i', $next)) {
                ++$end;
            }
        }
        // CSS counts opening punctuation and dashes only before the first letter.
        preg_match('/[^\P{P}(\[{\-]*+/Au', $text, $suffix, 0, $end);

        return substr($text, $start, $end - $start).$suffix[0];
    }
}
