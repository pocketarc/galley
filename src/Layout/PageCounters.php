<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;
use PocketArc\Galley\Html\ElementStrings;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\PageLimitExceeded;
use PocketArc\Galley\PdfWriter;

final class PageCounters
{
    public static function targets(Flow $flow): array
    {
        $counters = [];
        $numbers = [];
        foreach (TextLayout::sheets($flow) as $index => [, $items, $name]) {
            if ($index >= PdfWriter::MAX_PAGES) {
                throw new PageLimitExceeded();
            }
            self::advance($counters, $flow->marginsFor($name, $index));
            foreach ($items as $item) {
                if (($item instanceof ElementStrings || $item instanceof BlockStrings) && $item->targetId !== null) {
                    $numbers[$item->targetId] ??= $counters['page'];
                }
            }
        }

        return $numbers;
    }

    // Use the same counter rules for cross-references, page labels, and margin boxes.
    public static function advance(array &$counters, array $rules): void
    {
        foreach ($rules['reset'] as [$counter, $value]) {
            $counters[$counter] = $value;
        }
        foreach ($rules['increment'] as [$counter, $step]) {
            $next = ($counters[$counter] ?? 0) + $step;
            if (!is_int($next)) {
                throw new InvalidArgumentException('The page counter is outside the supported integer range.');
            }
            $counters[$counter] = $next;
        }
        foreach ($rules['set'] as [$counter, $value]) {
            $counters[$counter] = $value;
        }
    }
}
