<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Paper;

final class AspectRatio
{
    public static function compare(Paper $paper, string $value): ?int
    {
        $parts = explode('/', $value, 2);
        // The paper's aspect ratio and a nearby decimal limit can round to the same float.
        $left = self::product($paper->widthPx, trim($parts[1] ?? '1'));
        $right = self::product($paper->heightPx, trim($parts[0]));
        if ($left === null || $right === null) {
            return null;
        }
        // In aspect-ratio media queries, a zero denominator means infinity, even in 0/0.
        if ($left[1] === '') {
            return -1;
        }
        if ($right[1] === '') {
            return 1;
        }

        return ($left[0] <=> $right[0]) ?: strcmp($left[1], $right[1]);
    }

    private static function product(int $pixels, string $number): ?array
    {
        if (!preg_match('/\A[+-]?(?:\d++(?:\.\d++)?|\.\d++)\z/', $number)) {
            return null;
        }
        [$whole, $fraction] = array_pad(explode('.', ltrim($number, '+-'), 2), 2, '');
        $digits = ltrim($whole.$fraction, '0');
        if ($digits === '') {
            return [0, ''];
        }
        if ($number[0] === '-') {
            return null;
        }

        $carry = 0;
        for ($i = strlen($digits) - 1; $i >= 0; --$i) {
            $product = $pixels * intval($digits[$i]) + $carry;
            $digits[$i] = strval($product % 10);
            $carry = intdiv($product, 10);
        }
        if ($carry > 0) {
            $digits = $carry.$digits;
        }

        return [strlen($digits) - strlen($fraction), rtrim($digits, '0')];
    }
}
