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
        $pages = $initials = $blocks = [];
        foreach (TextLayout::sheets($flow) as $index => [, $items, $name]) {
            if ($index >= PdfWriter::MAX_PAGES) {
                throw new PageLimitExceeded();
            }
            self::advance($counters, $flow->marginsFor($name, $index));
            foreach ($items as $item) {
                if ($item instanceof TextLine) {
                    // Count a blank first line even when the block continues on the next sheet.
                    foreach ($item->stringBlocks as $id) {
                        if (isset($blocks[$id])) {
                            $initials[$blocks[$id]] = $item->firstLetter($flow->language ?? '');
                            unset($blocks[$id]);
                        }
                    }
                    continue;
                }
                if (!($item instanceof ElementStrings || $item instanceof BlockStrings) || $item->target === null) {
                    continue;
                }
                $target = $item->target;
                if ($target->page) {
                    $pages[$target->key] ??= $counters['page'];
                }
                if ($target->initial) {
                    $initials[$target->key] = $item->initial ?? '';
                    if ($item instanceof BlockStrings) {
                        $blocks[$item->id] = $target->key;
                    }
                }
            }
        }

        return ['pages' => $pages, 'initials' => $initials];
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
