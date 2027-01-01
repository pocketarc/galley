<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\Html\Language;
use PocketArc\Galley\Html\TextRun;

final class MarginTitle
{
    private array $sources = [];
    private array $transitions = [];

    public function __construct(private readonly array $patterns)
    {
        foreach ($patterns as $id => $pattern) {
            foreach ($pattern['sources'] as $source => $copies) {
                $this->sources[$source][$id] = $copies;
            }
        }
    }

    public function fits(array $ranges, array $constraints, Closure $fits): bool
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
        foreach ($this->patterns as $id => $pattern) {
            [$low, $high] = $ranges[$id];
            $ceilings[$id] = $high - min($pattern['endings']);
            if ($pattern['endings'] === [0] && $low === $high && $low > $pattern['floor'] && $pattern['start'] !== '') {
                $exact[$id] = $pattern['advances'];
            }
        }
        $accept = static function (array $widths) use ($ratios, $fits): bool {
            foreach ($ratios as [$a, $b, $x, $y]) {
                if ($widths[$a] * $y > $widths[$b] * $x) {
                    return false;
                }
            }

            return $fits($widths);
        };

        $budget = MarginGlyphPairs::SEARCH_LIMIT;
        foreach ($this->boundaries() as $kinds) {
            if (--$budget < 0) {
                return true;
            }
            $initial = $this->initial($kinds, $ranges, $ceilings);
            if ($initial === null) {
                continue;
            }
            [$steps, $widths, $last] = $initial;
            if ($steps === [] ? $accept($widths)
                : $this->search($steps, $widths, $last, $ranges, $ceilings, $exact, $budget, $accept)) {
                return true;
            }
        }

        return false;
    }

    private function initial(array $kinds, array $ranges, array $ceilings): ?array
    {
        $last = $steps = [];
        foreach ($kinds as $source => $kind) {
            [$leading, $text, $trailing] = DeferredLabel::CONTINUATIONS[$kind];
            if (!$text) {
                continue;
            }
            $contexts = [];
            foreach ($this->sources[$source] as $id => $_) {
                $pattern = $this->patterns[$id];
                $contexts[$id] = !$leading && $pattern['transform'] === TextTransform::Capitalize ? $pattern['start'] : '';
                $last[$id] = count($steps);
            }
            $steps[] = [$source, $contexts, $trailing];
        }
        $widths = [];
        foreach ($this->patterns as $id => $pattern) {
            $text = isset($last[$id]);
            if (!$text && $pattern['occupied']) {
                return null;
            }
            $ending = '';
            if (isset($pattern['joins'])) {
                $kind = $kinds[$pattern['glyphs'][0]];
                $spaces = $pattern['joins'][$kind];
                $ending = $kind === 'empty' ? $pattern['start'] : '';
            } else {
                $spaces = DeferredLabel::additionalSpaces($pattern, $kinds);
            }
            $width = !$text && $pattern['empty'] ? $pattern['floor'] : $pattern['base'] + $spaces * $pattern['space'];
            if (!$text) {
                $width = self::completeWidth($pattern, $width, $ending);
                if ($width === null || $width < $ranges[$id][0] || $width > $ranges[$id][1]) {
                    return null;
                }
            } elseif ($width > $ceilings[$id]) {
                return null;
            }
            $widths[$id] = $width;
        }

        return [$steps, $widths, $last];
    }

    private function boundaries(): Generator
    {
        $options = array_keys(DeferredLabel::CONTINUATIONS);
        $indices = array_fill_keys(array_keys($this->sources), 0);
        do {
            yield array_map(static fn (int $index) => $options[$index], $indices);
            foreach ($indices as $source => $index) {
                if (isset($options[$index + 1])) {
                    ++$indices[$source];
                    continue 2;
                }
                $indices[$source] = 0;
            }
            return;
        } while (true);
    }

    private function search(
        array $steps, array $widths, array $last, array $ranges, array $ceilings, array $exact, int &$budget, Closure $accept,
    ): bool {
        $pending = [[0, $widths, $steps[0][1]]];
        $seen = [];
        while ($pending !== []) {
            [$i, $widths, $contexts] = array_pop($pending);
            [$source, , $trailing] = $steps[$i];
            $state = implode(':', $contexts);
            $key = $i.':'.$state.'|'.implode(':', $widths);
            if (isset($seen[$key])) {
                continue;
            }
            if (--$budget < count($pending)) {
                return true;
            }
            $seen[$key] = true;
            $this->transitions[$source][$state] ??= $this->transitions($source, $contexts);
            foreach ($this->transitions[$source][$state] as [$increments, $next]) {
                $candidate = $widths;
                foreach ($increments as $id => $increment) {
                    $candidate[$id] += $increment;
                    if ($candidate[$id] > $ceilings[$id]) {
                        continue 2;
                    }
                    if (isset($exact[$id])) {
                        $remaining = $ceilings[$id] - $candidate[$id];
                        $advances = $exact[$id];
                        if ($remaining % $advances->step !== 0 || !$advances->allows(intdiv($remaining, $advances->step))) {
                            continue 2;
                        }
                    }
                }
                $pending[] = [$i, $candidate, $next];
                foreach ($next as $id => $context) {
                    if ($last[$id] !== $i) {
                        continue;
                    }
                    $width = self::completeWidth($this->patterns[$id], $candidate[$id], $trailing ? '' : $context);
                    if ($width === null || $width < $ranges[$id][0] || $width > $ranges[$id][1]) {
                        continue 2;
                    }
                    $candidate[$id] = $width;
                }
                if (isset($steps[$i + 1])) {
                    $pending[] = [$i + 1, $candidate, $steps[$i + 1][1]];
                } elseif ($accept($candidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function completeWidth(array $pattern, int $width, string $ending): ?int
    {
        $suffix = $pattern['endings'][0] ?? $pattern['endings'][$ending] ?? null;

        return $suffix === null ? null : max($pattern['floor'], $width + $suffix);
    }

    private function transitions(string|int $source, array $contexts): array
    {
        $steps = [];
        for ($code = 32; $code <= 126; ++$code) {
            $widths = $next = [];
            // The same character can start a word in one box and continue a word in another.
            foreach ($this->sources[$source] as $id => $copies) {
                $pattern = $this->patterns[$id];
                $transform = $pattern['transform'];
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
                $widths[$id] = $copies * MarginGlyphPairs::advance($pattern, ord($char));
            }
            $key = implode(':', $widths).'|'.implode(':', $next);
            $steps[$key] = [$widths, $next];
        }

        return array_values($steps);
    }
}
