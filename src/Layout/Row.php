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
    public int $leadingMargin = 0;
    public bool $afterCover = false;
    public array $marginGaps = [];
    public array $minimumEnds { get => $this->heightLimits['minimums'] ?? []; }
    public array $extensions = [];
    public bool $canBreakBefore = true;
    public bool $softWrapAfter = false;
    public bool $spaceAfterBlock = false;
    public bool $retryOnNextPage = false;
    public bool $canMeasureSuffix = true;
    public int $markerAdvance = 0;
    public bool $preservesSpaces = false;
    public bool $differentFirstWidth = false;
    public bool $variableHeight = false;
    public int $avoidInsideDepth = 0;
    public ?LineBreaker $breaker = null;
    private array $heightLimits = [];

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

    public function extend(array $discarded, int $added): int
    {
        $this->extensions = [];
        $restored = [0];
        $previous = $added;
        foreach ($this->minimumEnds as $id => [$surplus, $depth]) {
            // Extra height in a nested block also counts toward its parent's minimum height.
            $extra = ($discarded[$id] ?? 0) - $surplus - $added;
            if ($extra > 0) {
                $this->extensions[$depth] = ($this->extensions[$depth] ?? 0) + $extra;
                $added += $extra;
            }
            $restored[] = $added - $previous;
        }
        if (isset($this->heightLimits['ends'])) {
            $this->heightLimits['restored'] = $restored;
        }

        return $added;
    }

    public function closeMinimum(int $id, int $surplus, int $depth): void
    {
        $this->heightLimits['minimums'][$id] = [$surplus, $depth];
    }

    public function openLimit(int $maximumBottom): void
    {
        $this->heightLimits['starts'][] = $maximumBottom;
    }

    public function closeLimit(int $contentBottom): void
    {
        // When blocks end on the same row, only extensions inside each block count toward its maximum height.
        $this->heightLimits['ends'][] = [$contentBottom, count($this->minimumEnds)];
    }

    public function openingLimits(): array
    {
        return array_reverse($this->heightLimits['starts'] ?? []);
    }

    public function closingBottoms(): array
    {
        $bottoms = [];
        foreach ($this->heightLimits['ends'] ?? [] as [$bottom, $count]) {
            $bottoms[] = $bottom + ($this->heightLimits['restored'][$count] ?? 0);
        }

        return $bottoms;
    }

    public function progress(): int
    {
        // Empty lines and sized empty blocks count as progress even when the byte offset stays the same.
        // An inside marker occupies one position even when the first word wraps to the next line.
        return $this->line === null ? 1 : max(1, strlen($this->line->text)
            + ($this->line->spaceAfter ? 1 : 0) + ($this->markerAdvance > 0 ? 1 : 0));
    }

    public function breakPenalty(): int
    {
        return match ($this->breakBefore) {
            PageBreak::Forced => 0,
            PageBreak::Auto => $this->avoidInsideDepth,
            PageBreak::Avoid => $this->avoidInsideDepth + 1,
        };
    }
}
