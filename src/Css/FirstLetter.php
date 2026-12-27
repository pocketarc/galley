<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\WinAnsi;

final class FirstLetter
{
    public static function from(
        string $text, string $base, array $languageChanges = [], bool $glyphOffsets = false,
    ): string {
        $start = strspn($text, ' ');
        if (!preg_match('/[\p{P} ]*+[\p{L}\p{N}\p{S}]/Au', $text, $match, 0, $start)) {
            return '';
        }
        $end = $start + strlen($match[0]);
        if (strtolower(substr($text, $end - 1, 2)) === 'ij') {
            // The line stores one byte per glyph. First-letter matching uses UTF-8 offsets.
            // Count the opening punctuation in glyphs before looking up the language.
            $boundary = $glyphOffsets ? $start + strlen(WinAnsi::encode($match[0])) : $end;
            $language = $base;
            foreach ($languageChanges as $offset => $change) {
                if ($offset >= $boundary) {
                    break;
                }
                $language = $change->tag ?? $base;
            }
            $next = array_key_exists($boundary, $languageChanges)
                ? ($languageChanges[$boundary]->tag ?? $base) : $language;
            if (preg_match('/\Anl(?:-|\z)/i', $language) && preg_match('/\Anl(?:-|\z)/i', $next)) {
                ++$end;
            }
        }
        // CSS counts opening punctuation and dashes only before the first letter.
        preg_match('/[^\P{P}\p{Ps}\p{Pd}]*+/Au', $text, $suffix, 0, $end);

        return substr($text, $start, $end - $start).$suffix[0];
    }
}
