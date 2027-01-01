<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\PdfWriter;

final readonly class OpeningPagination
{
    private function __construct(public int $completedPages, public bool $complete, public ?RunningStrings $titles) {}

    public static function measure(Flow $flow): self
    {
        $strings = $flow->needsStrings() ? new RunningStrings($flow) : null;
        $count = 0;
        $interrupted = static function (array $rows) use ($strings, &$count): void {
            $strings?->collectInterrupted($count, $rows);
        };
        try {
            foreach (TextLayout::sheets($flow, $interrupted) as [, $items]) {
                if ($count >= PdfWriter::MAX_PAGES) {
                    return new self($count, false, $strings);
                }
                $strings?->collectOpening($count, $items);
                ++$count;
            }
        } catch (InvalidArgumentException) {
            // The first sheet's titles can be complete even if a later layout error leaves the page count unknown.
            return new self($count, false, $strings);
        }

        return new self($count, true, $strings);
    }
}
