<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Paper;

final class Row
{
    public array $markers = [];
    public array $stringsBefore = [];
    public array $stringsAfter = [];
    public int $minimumBottom = 0;
    public array $maximumBottoms = [];
    public array $contentBottoms = [];
    public int $leadingMargin = 0;
    public bool $canBreakBefore = true;
    public bool $softWrapAfter = false;
    public bool $canMeasureSuffix = true;
    public int $markerAdvance = 0;
    public int $leaderBytes = 0;
    public bool $unboundedLineLength = false;
    public int $avoidInsideDepth = 0;
    public int $widows = 1;
    public bool $orphan = false;
    public int $widowHeight = 0;
    public ?LineBreaker $breaker = null;

    public function __construct(
        public int $top,
        public int $bottom,
        public readonly Paper $paper,
        public readonly string $pageName,
        public readonly PageBreak $breakBefore,
        public readonly array $boxes,
        public readonly ?TextLine $line = null,
        public ?string $error = null,
        public readonly ?BlockWidth $constraint = null,
    ) {}

    public function requiredBottom(): int
    {
        return max($this->bottom, $this->minimumBottom);
    }

    public function progress(): int
    {
        // Empty lines and sized empty blocks count as progress even when the byte offset stays the same.
        // An inside marker counts as one position even when the first word wraps.
        // The source text remains unchanged when a line-break hyphen is added. The word may wrap differently on the next sheet.
        // Count the original pattern once when comparing page breaks across sheet widths.
        return $this->line === null ? 1 : max(1, strlen($this->line->text) - $this->line->hyphenLength - $this->leaderBytes
            + ($this->line->spaceAfter ? 1 : 0) + ($this->markerAdvance > 0 ? 1 : 0));
    }

    public function breakPenalty(?int $nextHeight = Paper::MAX_DIMENSION_PX): int
    {
        if ($this->breakBefore->forcesPage()) {
            return 0;
        }
        // Line-count limits are relaxed before avoid rules.
        $avoid = $this->avoidInsideDepth + ($this->breakBefore === PageBreak::Avoid ? 1 : 0);
        $widow = $nextHeight !== null && $this->widowHeight > $nextHeight;

        return 2 * $avoid + ($this->orphan || $widow ? 1 : 0);
    }
}
