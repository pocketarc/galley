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
use SplStack;

final class MarginTitle
{
    private const int FIRST_PASS = 64;

    private array $sources = [];
    private array $options = [];
    private array $transitions = [];
    private bool $deferred = false;
    private ?int $limit = self::FIRST_PASS;

    public function __construct(private readonly array $patterns)
    {
        foreach ($patterns as $id => $pattern) {
            foreach ($pattern['sources'] as $source => $copies) {
                $this->sources[$source][$id] = $copies;
            }
        }
    }

    public function retryDeferredSplits(): bool
    {
        if (!$this->deferred) {
            return false;
        }
        $this->limit = $this->limit === self::FIRST_PASS ? MarginGlyphPairs::SEARCH_LIMIT : null;
        $this->deferred = false;

        return true;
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
            $ceilings[$id] = min($high, $pattern['limit']) - min($pattern['endings']);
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

        $checked = [];
        foreach ($this->boundaries() as $kinds) {
            $initial = $this->initial($kinds, $ranges, $ceilings);
            if ($initial === null) {
                continue;
            }
            // Matching text and widths can hide differences in the spaces around a passage.
            $key = hash('sha256', serialize($initial), true);
            if (isset($checked[$key])) {
                continue;
            }
            if (count($checked) === MarginGlyphPairs::SEARCH_LIMIT) {
                $checked = [];
            }
            $checked[$key] = true;
            [$steps, $widths, $last] = $initial;
            if ($steps === [] ? $accept($widths)
                : $this->search($steps, $widths, $last, $ranges, $ceilings, $exact, $accept)) {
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
            $suffix = false;
            foreach ($this->sources[$source] as $id => $_) {
                $pattern = $this->patterns[$id];
                $contexts[$id] = !$leading && $pattern['transform'] === TextTransform::Capitalize ? $pattern['start'] : '';
                $suffix = $suffix || $pattern['endings'] !== [0];
                $last[$id] = count($steps);
            }
            $steps[] = [$source, $contexts, $trailing && $suffix];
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
            $width = $pattern['base'] + $spaces * $pattern['space'];
            if (!$text && $pattern['empty']) {
                $width = $pattern['floor'];
            } elseif (!$text) {
                $width = self::completeWidth($pattern, $width, $ending);
            }
            if ($text ? $width > $ceilings[$id] : $width === null || $width < $ranges[$id][0] || $width > $ranges[$id][1]) {
                return null;
            }
            $widths[$id] = $width;
        }

        return [$steps, $widths, $last];
    }

    private function boundaries(): Generator
    {
        foreach ($this->sources as $source => $labels) {
            $this->options[$source] ??= $this->boundaryOptions($source, $labels);
        }
        $indices = array_fill_keys(array_keys($this->options), 0);
        $kinds = [];
        foreach ($this->options as $source => $options) {
            $kinds[$source] = $options[0];
        }
        do {
            yield $kinds;
            foreach ($indices as $source => $index) {
                if (isset($this->options[$source][$index + 1])) {
                    $kinds[$source] = $this->options[$source][++$indices[$source]];
                    continue 2;
                }
                $indices[$source] = 0;
                $kinds[$source] = $this->options[$source][0];
            }
            return;
        } while (true);
    }

    private function boundaryOptions(string|int $source, array $labels): array
    {
        $key = '|'.rawurlencode("$source").'|';
        $options = array_keys(DeferredLabel::CONTINUATIONS);
        $cases = [];
        foreach ($labels as $id => $copies) {
            $pattern = $this->patterns[$id];
            $gap = $pattern['gaps'][1][$key] ?? null;
            if ($pattern['transform'] === TextTransform::Capitalize || ($gap[0] ?? null) !== $copies) {
                return $options;
            }
            foreach (['empty' => 0, 'space' => 1, 'text' => 2, 'leading' => 3, 'trailing' => 4, 'both' => 5] as $kind => $i) {
                $cases[$kind][] = $i === 0 ? 0 : $gap[$i];
            }
        }
        $distinct = [];
        foreach ($cases as $kind => $spaces) {
            $signature = serialize([DeferredLabel::CONTINUATIONS[$kind][1], $spaces]);
            $distinct[$signature] ??= $kind;
        }

        return array_values($distinct);
    }

    private function search(
        array $steps, array $widths, array $last, array $ranges, array $ceilings, array $exact, Closure $accept,
    ): bool {
        $pending = new SplStack();
        $pending->push([0, $widths, $steps[0][1], 0]);
        $seen = $previous = [];
        while (!$pending->isEmpty()) {
            [$i, $widths, $contexts, $start] = $pending->pop();
            [$source, , $trailing] = $steps[$i];
            $state = implode(':', $contexts);
            if ($start === 0) {
                $key = $i.':'.$state.'|'.implode(':', $widths);
                if (isset($seen[$key]) || isset($previous[$key])) {
                    continue;
                }
                if ($this->limit !== null && count($seen) >= $this->limit) {
                    $this->deferred = true;
                    return false;
                }
                if (count($seen) === 8 * MarginGlyphPairs::SEARCH_LIMIT) {
                    $previous = $seen;
                    $seen = [];
                }
                $seen[$key] = true;
            }
            $choices = $this->transitions[$source][$state] ??= $this->transitions($source, $contexts);
            $count = count($choices) === 1 && $choices[0][1] === $contexts
                ? $this->minimumCharacters($choices[0][0], $i, $last, $widths, $ranges) : 1;
            $end = count($choices);
            if ($pending->count() >= MarginGlyphPairs::SEARCH_LIMIT && $start + 1 < $end) {
                $end = $start + 1;
                $pending->push([$i, $widths, $contexts, $end]);
            }
            for ($j = $start; $j < $end; ++$j) {
                [$increments, $next] = $choices[$j];
                $candidate = $widths;
                foreach ($increments as $id => $increment) {
                    $candidate[$id] += $count * $increment;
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
                if ($candidate !== $widths || $contexts !== $next) {
                    $pending->push([$i, $candidate, $next, 0]);
                }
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
                    $pending->push([$i + 1, $candidate, $steps[$i + 1][1], 0]);
                } elseif ($accept($candidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function minimumCharacters(array $increments, int $i, array $last, array $widths, array $ranges): int
    {
        $count = 1;
        foreach ($increments as $id => $increment) {
            $minimum = $ranges[$id][0];
            if ($last[$id] === $i && $minimum > $this->patterns[$id]['floor'] && $increment > 0) {
                $remaining = $minimum - $widths[$id] - max($this->patterns[$id]['endings']);
                $count = max($count, intdiv($remaining + $increment - 1, $increment));
            }
        }

        return $count;
    }

    private static function completeWidth(array $pattern, int $width, string $ending): ?int
    {
        $suffix = $pattern['endings'][0] ?? $pattern['endings'][$ending] ?? null;

        return $suffix === null || $width + $suffix > $pattern['limit'] ? null : max($pattern['floor'], $width + $suffix);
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
