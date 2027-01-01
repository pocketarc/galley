<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use InvalidArgumentException;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\Html\Language;
use PocketArc\Galley\Html\TextRun;

final class MarginTitle
{
    private array $transitions = [];

    public function __construct(private readonly array $patterns) {}

    public function fits(array $ranges, array $constraints): bool
    {
        $ratios = [];
        foreach ($constraints as $constraint) {
            if (!isset($constraint[3])) {
                continue;
            }
            [$other, $x, $y] = $constraint[3];
            $a = spl_object_id($constraint[0]);
            $b = spl_object_id($other);
            if (isset($this->patterns[$a], $this->patterns[$b])) {
                $ratios[] = [$a, $b, $x, $y];
            }
        }

        $ceilings = $exact = [];
        $hasSuffix = false;
        foreach ($this->patterns as $id => $pattern) {
            [$low, $high] = $ranges[$id];
            $ceilings[$id] = $high - min($pattern['endings']);
            if ($pattern['endings'] !== [0]) {
                $hasSuffix = true;
            } elseif ($low === $high && $low > $pattern['floor'] && $pattern['start'] !== '') {
                $exact[$id] = $pattern['advances'];
            }
        }
        $pending = $seen = [];
        foreach (DeferredLabel::CONTINUATIONS as $kind => [$leading, $text, $trailing]) {
            $widths = $contexts = [];
            foreach ($this->patterns as $id => $pattern) {
                if (!$text && $pattern['occupied']) {
                    continue 2;
                }
                $contexts[$id] = !$leading && $pattern['glyphs'][2] === TextTransform::Capitalize ? $pattern['start'] : '';
                $widths[$id] = !$text && $pattern['empty'] ? $pattern['floor']
                    : $pattern['base'] + $pattern['joins'][$kind] * $pattern['space'];
                if ($widths[$id] > $ceilings[$id]) {
                    continue 2;
                }
            }
            if (!$text) {
                if ($this->matches($widths, $contexts, $trailing, $ranges, $ratios)) {
                    return true;
                }
            } else {
                $pending[] = [$widths, $contexts, $hasSuffix && $trailing];
            }
        }

        while ($pending !== []) {
            [$widths, $contexts, $trailing] = array_pop($pending);
            $state = implode(':', $contexts);
            $key = ($trailing ? '1' : '0').$state.'|'.implode(':', $widths);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $this->transitions[$state] ??= $this->transitions($contexts);
            foreach ($this->transitions[$state] as [$increments, $next]) {
                $candidate = [];
                foreach ($increments as $id => $increment) {
                    $candidate[$id] = $widths[$id] + $increment;
                    if ($candidate[$id] > $ceilings[$id]) {
                        continue 2;
                    }
                }
                foreach ($exact as $id => $advances) {
                    $remaining = $ceilings[$id] - $candidate[$id];
                    if ($remaining % $advances->step !== 0 || !$advances->allows(intdiv($remaining, $advances->step))) {
                        continue 2;
                    }
                }
                if ($this->matches($candidate, $next, $trailing, $ranges, $ratios)) {
                    return true;
                }
                if (count($seen) + count($pending) >= MarginGlyphPairs::SEARCH_LIMIT) {
                    return true;
                }
                $pending[] = [$candidate, $next, $trailing];
            }
        }

        return false;
    }

    private function matches(array $widths, array $contexts, bool $trailing, array $ranges, array $ratios): bool
    {
        foreach ($this->patterns as $id => $pattern) {
            $ending = $trailing ? '' : $contexts[$id];
            $suffix = $pattern['endings'][0] ?? $pattern['endings'][$ending] ?? null;
            if ($suffix === null) {
                return false;
            }
            $widths[$id] = max($pattern['floor'], $widths[$id] + $suffix);
            if ($widths[$id] < $ranges[$id][0] || $widths[$id] > $ranges[$id][1]) {
                return false;
            }
        }
        foreach ($ratios as [$a, $b, $x, $y]) {
            if ($widths[$a] * $y > $widths[$b] * $x) {
                return false;
            }
        }

        return true;
    }

    private function transitions(array $contexts): array
    {
        $steps = [];
        for ($code = 32; $code <= 126; ++$code) {
            $widths = $next = [];
            // The same character can start a word in one box and continue a word in another.
            foreach ($this->patterns as $id => $pattern) {
                $transform = $pattern['glyphs'][2];
                $char = chr($code);
                $next[$id] = '';
                if ($transform !== null && $transform !== TextTransform::None) {
                    $language = $pattern['language'];
                    $run = new TextRun($char, $transform, Color::BLACK);
                    try {
                        $char = $run->display($contexts[$id], $language, $language);
                    } catch (InvalidArgumentException) {
                        continue 2;
                    }
                    if ($transform === TextTransform::Capitalize) {
                        $next[$id] = DeferredLabel::context($contexts[$id], $char, Language::isDutch($language));
                    }
                }
                $widths[$id] = $pattern['copies'] * MarginGlyphPairs::advance($pattern, ord($char));
            }
            $key = implode(':', $widths).'|'.implode(':', $next);
            $steps[$key] = [$widths, $next];
        }

        return array_values($steps);
    }
}
