<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\Length;

final readonly class SectionSpan
{
    private int $height;

    public function __construct(int $height, private array $ends)
    {
        $this->height = min($height, Length::MAX_PIXELS);
    }

    public function __invoke(array $remaining): array
    {
        foreach ($remaining as $index => $minimum) {
            $remaining[$index] = max(0, $minimum - $this->height);
        }

        return [$this->ends, $remaining];
    }

    public function followedBy(self $right, self $left): ?self
    {
        if (count($this->ends) === 1) {
            $next = $this->ends[0] === 0 ? $left : $right;

            return new self($this->height + $next->height, $next->ends);
        }
        // If either side can come next, unequal heights make the remaining minimum height depend on which side follows.
        if ($right->height !== $left->height) {
            return null;
        }

        $ends = $right->ends === $left->ends ? $right->ends : [0, 1];

        return new self($this->height + $right->height, $ends);
    }
}
