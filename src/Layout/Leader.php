<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;

final class Leader
{
    public static function fill(array $measurements, string $line, ?string $source, array $styles): array
    {
        [$at, $length, $free, $period, $tail] = $measurements;
        if ($period <= 0) {
            throw new InvalidArgumentException('The leader pattern must have a positive width.');
        }
        // Align complete pattern copies from the right edge.
        $right = ($period - $tail % $period) % $period;
        if ($right > $free) {
            $right = 0;
        }
        $copies = intdiv($free - $right, $period);
        $left = $free - $right - $copies * $period;
        $extra = $copies * $length;
        if ($length + $extra > 65535) {
            throw new InvalidArgumentException('A leader can contain at most 65,535 bytes.');
        }
        if ($extra > 0) {
            $line = substr_replace($line, str_repeat(substr($line, $at, $length), $copies), $at, 0);
            if ($source !== null) {
                $source = substr_replace($source, str_repeat(substr($source, $at, $length), $copies), $at, 0);
            }
            foreach ([1, 2, 4, 5, 6, 7, 9] as $index) {
                $shifted = [];
                foreach ($styles[$index] as $offset => $value) {
                    $shifted[$offset > $at ? $offset + $extra : $offset] = $value;
                }
                $styles[$index] = $shifted;
            }
        }

        // Keep the first and last gaps separate to end the label at the right edge.
        $gaps = [];
        if ($at > 0 && $left !== 0) {
            $gaps[$at - 1] = $left / 1000;
        }
        if ($right !== 0) {
            $gaps[$at + $length + $extra - 1] = $right / 1000;
        }

        return [$line, $source, $styles, $gaps, $at === 0 ? $left / 1000 : 0, $extra];
    }
}
