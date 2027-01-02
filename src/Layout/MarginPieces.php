<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final class MarginPieces
{
    private array $runs = [];
    private array $pieces = [];

    public function append(self $run): void
    {
        // All uses of a cached run share its gap definitions.
        $this->runs[spl_object_id($run)] = $run;
    }

    public function join(string $left, string $right): string
    {
        $key = hash('sha256', $left.$right);
        $this->pieces[$key] = [$left, $right];

        return $key;
    }

    public function definitions(): array
    {
        $seen = $pieces = [];
        $this->collect($seen, $pieces);

        return $pieces;
    }

    private function collect(array &$seen, array &$pieces): void
    {
        foreach ($this->runs as $id => $run) {
            if (!isset($seen[$id])) {
                $seen[$id] = true;
                $run->collect($seen, $pieces);
            }
        }
        $pieces += $this->pieces;
    }
}
