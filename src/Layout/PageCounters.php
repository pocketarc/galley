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
    private array $running;

    public function __construct(private readonly array $root)
    {
        $this->running = $root;
    }

    public static function targets(Flow $flow, bool $totalOnly = false): array
    {
        $sequence = $totalOnly ? null : new self($flow->initialCounters());
        $pages = $initials = $blocks = [];
        $total = 0;
        foreach (TextLayout::sheets($flow) as $index => [, $items, $name]) {
            if ($index >= PdfWriter::MAX_PAGES) {
                throw new PageLimitExceeded();
            }
            $total = $index + 1;
            if ($sequence === null) {
                continue;
            }
            // Page references depend only on page counters.
            $counters = $sequence->advance($flow->pageCountersFor($name, $index));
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

        return ['pages' => $pages, 'initials' => $initials, 'total' => $total];
    }

    // Use the same counter rules for cross-references, page labels, and margin boxes.
    public function advance(array $rules): array
    {
        // A page reset masks a root counter for one sheet. Counters first created in page rules retain their values across sheets.
        $previous = [];
        foreach ($rules['reset'] as [$name]) {
            if (isset($this->root[$name])) {
                $previous[$name] = $this->running[$name];
            }
        }
        $current = self::apply($this->running, $rules['reset'], $rules['increment'], $rules['set']);
        $this->running = $previous + $current;

        return $current;
    }

    public static function forBox(array $counters, array $box): array
    {
        return self::apply($counters, $box['counter-reset'], $box['counter-increment'], $box['counter-set']);
    }

    private static function apply(array $counters, array $resets, array $increments, array $sets): array
    {
        foreach ($resets as [$counter, $value]) {
            $counters[$counter] = $value;
        }
        foreach ($increments as [$counter, $step]) {
            $next = ($counters[$counter] ?? 0) + $step;
            if (!is_int($next)) {
                throw new InvalidArgumentException('The page counter is outside the supported integer range.');
            }
            $counters[$counter] = $next;
        }
        foreach ($sets as [$counter, $value]) {
            $counters[$counter] = $value;
        }

        return $counters;
    }
}
