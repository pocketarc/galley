<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use ArrayObject;

enum Rollback: string
{
    case Layer = 'revert-layer';
    case Origin = 'revert';

    private static function layer(array $rank): int
    {
        return $rank[1] ?: ($rank[0] ? -$rank[2] : $rank[2]);
    }

    public static function add(array &$style, string $name, array $rank, mixed $value): void
    {
        $current = $style[$name] ?? null;
        $candidate = [$rank, $value];
        if ($current === null) {
            $style[$name] = $candidate;
            return;
        }

        // Only a winning `revert-layer` declaration rolls back the current layer,
        // including less-specific declarations that lost.
        $previous = self::layer($current[0]);
        $layer = self::layer($rank);
        if ($layer === $previous && !isset($current[2])) {
            if ($rank >= $current[0]) {
                $style[$name] = $candidate;
            }
            return;
        }

        $layers = $current[2] ?? new ArrayObject([$previous => $current]);
        if (!isset($layers[$layer]) || $rank >= $layers[$layer][0]) {
            $layers[$layer] = $candidate;
            $winner = $rank >= $current[0] ? $candidate : $current;
            $style[$name] = [$winner[0], $winner[1], $layers];
        }
    }

    public static function candidates(array $entry): iterable
    {
        if ($entry[1] !== self::Layer) {
            yield [$entry[0], $entry[1]];
        }
        if (!isset($entry[2])) {
            return;
        }

        $layers = $entry[2]->getArrayCopy();
        $before = self::layer($entry[0]);
        // An important `revert-layer` in a style attribute preserves important stylesheet rules.
        // In a stylesheet, it skips intervening layers.
        if ($before === 1) {
            $important = null;
            foreach ($layers as $layer => $candidate) {
                if ($layer < 1 && $candidate[0][0] && ($important === null || $candidate[0] > $important[0])) {
                    $important = $candidate;
                }
            }
            if ($important !== null) {
                if ($important[1] !== self::Layer) {
                    yield $important;
                }
                $before = self::layer($important[0]);
            }
        }

        krsort($layers, SORT_NUMERIC);
        foreach ($layers as $layer => $candidate) {
            if ($layer < $before && $candidate[1] !== self::Layer) {
                yield $candidate;
            }
        }
    }
}
