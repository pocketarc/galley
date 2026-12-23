<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class CoverMeasurements
{
    /**
     * Each array is keyed by cover break. In $matches and $openings,
     * the second key is the row where text resumes after rewrapping.
     *
     * @param array<int, string> $errors
     * @param array<int, non-empty-array<int, array<int, int>>> $matches
     * @param array<int, int> $fitsOnSecond
     * @param array<int, array<int, list<int>>> $openings
     * @param array<int, int> $starts
     */
    public function __construct(
        public array $errors,
        public SectionFailure|string|null $failureAfterCover,
        public array $matches = [],
        public array $fitsOnSecond = [],
        public array $openings = [],
        public array $starts = [],
    ) {}
}
