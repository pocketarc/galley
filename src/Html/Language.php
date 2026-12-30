<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use InvalidArgumentException;
use PocketArc\Galley\PdfWriter;

final readonly class Language
{
    public function __construct(public string $tag)
    {
        if (strlen($tag) > PdfWriter::MAX_STRING_BYTES) {
            throw new InvalidArgumentException('The language tag exceeds 65,535 bytes.');
        }
        if (self::subtags($tag) === null) {
            throw new InvalidArgumentException('The language tag is invalid.');
        }
    }

    public static function primary(?string $tag): string
    {
        return $tag === null ? '' : strtolower(substr($tag, 0, strcspn($tag, '-')));
    }

    public static function isDutch(?string $tag): bool
    {
        return in_array(self::primary($tag), ['nl', 'nld', 'dut'], true);
    }

    public static function subtags(string $tag): ?array
    {
        if ($tag === '') {
            return [];
        }
        $subtags = explode('-', strtolower($tag));
        $primary = $subtags[0];
        $specialPrefix = isset($subtags[1]) && in_array($primary, ['i', 'x'], true);
        if (!$specialPrefix && !preg_match('/\A[a-z]{2,8}\z/', $primary)) {
            return null;
        }
        for ($i = 1; $i < count($subtags); ++$i) {
            if (!preg_match('/\A[a-z0-9]{1,8}\z/', $subtags[$i])) {
                return null;
            }
        }

        return $subtags;
    }
}
