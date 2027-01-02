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
    private array $groups = [];
    private array $pairs = [];
    private array $blankSpaces = [];
    private array $requiresSpace = [];
    private array $ignoreGaps = [];
    private readonly array $order;
    private array $transitions = [];
    private array $wordGaps = [];
    private bool $deferred = false;
    private ?int $limit = self::FIRST_PASS;

    public function __construct(private readonly array $patterns)
    {
        $metrics = [];
        foreach ($patterns as $id => $pattern) {
            // A space with zero advance can still affect capitalization or justification.
            if ($pattern['space'] === 0 && !$pattern['word-gap'] && $pattern['transform'] !== TextTransform::Capitalize) {
                $this->ignoreGaps[$id] = true;
            }
            if (isset($pattern['boundaries'])) {
                // A space can survive between fixed text fragments even when all pending titles are blank.
                $blank = array_fill_keys(array_keys($pattern['sources']), 'space');
                $this->blankSpaces[$id] = $pattern['length'] === 0 ? -1 : DeferredLabel::additionalSpaces($pattern, $blank);
                $this->requiresSpace[$id] = $pattern['space'] === 0 ? [] : DeferredLabel::sourcesRequiringSpace($pattern);
                $copies = MarginAdvances::commonStep(array_values($pattern['sources']));
                $sources = array_map(static fn (int $n) => intdiv($n, $copies), $pattern['sources']);
                ksort($sources);
                $this->groups[serialize($sources)][$id] = [
                    $copies * $pattern['advances']->narrowest, $copies * $pattern['advances']->widest,
                ];
                if ($pattern['transform'] !== TextTransform::Capitalize) {
                    $scale = $pattern['advances']->narrowest;
                    $key = 'courier';
                    if ($pattern['widths'] !== null) {
                        [$size, $letter] = $pattern['spacing'];
                        $scale = MarginAdvances::commonStep([$size, abs($letter)]);
                        $key = serialize([$pattern['widths'], $pattern['transform'],
                            intdiv($size, $scale), intdiv($letter, $scale)]);
                        $this->groups[serialize([$sources, $key])][$id] = [$copies * $scale, $copies * $scale];
                    }
                    foreach ($metrics[$key] ?? [] as $other => $otherScale) {
                        $this->compareCopies($id, $other, $scale, $otherScale);
                    }
                    $metrics[$key][$id] = $scale;
                }
            }
            foreach ($pattern['sources'] as $source => $copies) {
                $this->sources[$source][$id] = $copies;
                if ($pattern['word-gap']) {
                    $this->wordGaps[$source] = true;
                }
            }
        }
        $this->order = $this->sourceOrder();
    }

    private function compareCopies(int $id, int $other, int $unit, int $otherUnit): void
    {
        $left = $this->patterns[$id]['sources'];
        $right = $this->patterns[$other]['sources'];
        $increments = [];
        $units = [[$unit, $otherUnit], [$this->patterns[$id]['space'], $this->patterns[$other]['space']]];
        foreach ($left + $right as $source => $_) {
            // Equal widths do not guarantee the same spacing next to fixed text.
            $gaps = (isset($this->requiresSpace[$id][$source]) ? 1 : 0)
                | (isset($this->requiresSpace[$other][$source]) ? 2 : 0);
            foreach ($units as [$first, $second]) {
                $x = ($left[$source] ?? 0) * $first;
                $y = ($right[$source] ?? 0) * $second;
                if ($x === 0 && $y === 0) {
                    continue;
                }
                $key = $x.':'.$y.':'.$gaps;
                $increments[$key] ??= [$x, $y, [], $gaps];
                $increments[$key][2][$source] = true;
            }
        }
        foreach ($increments as $key => [, , $members]) {
            ksort($members);
            $increments[$key][2] = [serialize(array_keys($members)) => $members];
        }
        $this->pairs[] = [$id, $other, array_values($increments), $unit, $otherUnit];
    }

    private function spaceBudget(int $id, int $width, array $range, bool $required): int
    {
        [$minimum, $maximum] = $range;
        $pattern = $this->patterns[$id];
        $space = $pattern['space'];
        if ($space === 0) {
            return $width >= $minimum ? PHP_INT_MAX : -1;
        }
        // Each additional glyph can separate at most one more pair of ordinary spaces.
        $glyphs = intdiv($width, min($space, $pattern['advances']->narrowest));
        $count = min(max(0, $this->blankSpaces[$id] + $glyphs), intdiv($maximum - $width, $space));
        if ($required && $count === 0) {
            return -1;
        }

        return $width + $count * $space >= $minimum ? $count : -1;
    }

    private function sharedLimits(array $pair, array $growth): ?array
    {
        [$id, $other, $increments, $unit, $otherUnit] = $pair;
        // A space can collapse in one margin alone.
        $space = $this->patterns[$id]['space'];
        $otherSpace = $this->patterns[$other]['space'];
        $increments = array_filter($increments, static fn (array $increment) =>
            $increment[0] <= $growth[$id][1] && $increment[1] <= $growth[$other][1]);
        if ($growth[$id][0] === $growth[$id][1] && $growth[$other][0] === $growth[$other][1]) {
            $differences = [$space * $otherUnit, $otherSpace * $unit];
            foreach ($increments as [$x, $y]) {
                $differences[] = abs($x * $otherUnit - $y * $unit);
            }
            $step = MarginAdvances::commonStep($differences);
            $difference = $growth[$id][0] * $otherUnit - $growth[$other][0] * $unit;
            if ($step === 0 ? $difference !== 0 : $difference % $step !== 0) {
                return [-1, -1, []];
            }
        }

        $pending = [[0, 0, 0]];
        $seen[0][0][0] = [];
        $budget = MarginGlyphPairs::SEARCH_LIMIT;
        $limits = [-1, -1];
        $required = null;
        while ($pending !== []) {
            [$a, $b, $gaps] = array_pop($pending);
            $sources = $seen[$gaps][$a][$b];
            $first = $this->spaceBudget($id, $a, $growth[$id], ($gaps & 1) !== 0);
            $second = $this->spaceBudget($other, $b, $growth[$other], ($gaps & 2) !== 0);
            if (min($first, $second) >= 0) {
                $limits = [max($first, $limits[0]), max($second, $limits[1])];
                $required = $required === null ? $sources : array_intersect_key($required, $sources);
            }
            foreach ($increments as [$x, $y, $source, $added]) {
                if (--$budget === 0) {
                    return null;
                }
                $left = $a + $x;
                $right = $b + $y;
                $mask = $gaps | $added;
                if ($left + (($mask & 1) ? $space : 0) > $growth[$id][1]
                    || $right + (($mask & 2) ? $otherSpace : 0) > $growth[$other][1]) {
                    continue;
                }
                $next = $sources + $source;
                if (isset($seen[$mask][$left][$right])) {
                    $common = array_intersect_key($seen[$mask][$left][$right], $next);
                    if ($common === $seen[$mask][$left][$right]) {
                        continue;
                    }
                    $next = $common;
                }
                $seen[$mask][$left][$right] = $next;
                $pending[] = [$left, $right, $mask];
            }
        }

        return [...$limits, $required ?? []];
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

    public function spaceLimits(array $ranges, array &$required = []): ?array
    {
        $required = $limits = $growth = [];
        foreach ($this->groups as $group) {
            $bounds = [];
            foreach ($group as $id => [$narrow, $wide]) {
                $pattern = $this->patterns[$id];
                [$low, $high] = $ranges[$id];
                // A negative indent can hide characters without increasing the box's weight.
                $minimum = $low <= $pattern['floor'] ? 0 : max(0, $low - $pattern['base']);
                $maximum = max(0, min($high, $pattern['limit']) - $pattern['base']);
                $growth[$id] = [$minimum, $maximum];
                $bounds[$id] = [$minimum, $maximum, $narrow, $wide, $pattern['space']];
            }

            // Reordering passages can change which spaces collapse without changing the total width of the other glyphs.
            $units = 0;
            do {
                $previous = $units;
                foreach ($bounds as $id => [$minimum, $maximum, $narrow, $wide, $space]) {
                    $free = $maximum - $units * $narrow;
                    if ($free < 0) {
                        return null;
                    }
                    $spaces = min($limits[$id] ?? PHP_INT_MAX, $space > 0 ? intdiv($free, $space) : PHP_INT_MAX);
                    $limits[$id] = $spaces;
                    $needed = $minimum - $spaces * $space;
                    if ($needed > $units * $wide) {
                        $units = intdiv($needed + $wide - 1, $wide);
                    }
                }
            } while ($units > $previous);
        }

        foreach ($this->pairs as $pair) {
            [$id, $other] = $pair;
            $shared = $this->sharedLimits($pair, $growth);
            if ($shared === null) {
                continue;
            }
            [$left, $right, $sources] = $shared;
            if ($left < 0) {
                return null;
            }
            $limits[$id] = min($limits[$id], $left);
            $limits[$other] = min($limits[$other], $right);
            $required += $sources;
        }

        return $limits;
    }

    public function fits(array $ranges, array $constraints, Closure $fits): bool
    {
        $required = [];
        $spaceLimits = $this->spaceLimits($ranges, $required);
        if ($spaceLimits === null) {
            return false;
        }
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
        $accept = function (array $widths, array $gaps) use ($ratios, $fits): bool {
            $labels = [];
            foreach ($this->patterns as $id => $pattern) {
                [$length, $spaces] = $gaps[$id];
                $advance = $length === 0 ? 0 : $pattern['advance'] + $widths[$id] - $pattern['base'];
                $labels[$pattern['name']] = [$advance, $length, $spaces, false];
                $widths[$id] = max($pattern['floor'], $widths[$id]);
            }
            foreach ($ratios as [$a, $b, $x, $y]) {
                if ($widths[$a] * $y > $widths[$b] * $x) {
                    return false;
                }
            }

            return $fits($widths, $labels);
        };

        $checked = [];
        foreach ($this->boundaries($ceilings, $spaceLimits, $required) as $kinds) {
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
            [$steps, $widths, $last, $gaps] = $initial;
            if ($steps === [] ? $accept($widths, $gaps)
                : $this->search($steps, $widths, $last, $gaps, $ranges, $ceilings, $exact, $accept)) {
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
        $widths = $gaps = [];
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
            if (!$text) {
                $width = $pattern['empty'] ? $pattern['floor'] : self::completeWidth($pattern, $width, $ending);
                if ($width === null || max($pattern['floor'], $width) < $ranges[$id][0] || $width > $ranges[$id][1]) {
                    return null;
                }
            } elseif ($width > $ceilings[$id]) {
                return null;
            }
            // Only the first gap can make a label eligible for justification.
            $gaps[$id] = [min(2, $pattern['length'] + $spaces), min(1, ($pattern['spaces'] ?? 0) + $spaces)];
            $widths[$id] = $width;
        }

        return [$steps, $widths, $last, $gaps];
    }

    private function sourceOrder(): array
    {
        $order = array_keys($this->sources);
        if (count($order) < 3 || count($this->patterns) < 2) {
            return $order;
        }
        $best = PHP_INT_MAX;
        foreach ($this->patterns as $pattern) {
            $sequence = array_keys($pattern['sources'] + $this->sources);
            $positions = array_flip($sequence);
            $distance = 0;
            foreach ($this->patterns as $other) {
                $previous = null;
                foreach ($other['sources'] as $source => $_) {
                    $position = $positions[$source];
                    if ($previous !== null) {
                        $distance += abs($position - $previous);
                    }
                    $previous = $position;
                }
            }
            if ($distance < $best) {
                $order = $sequence;
                $best = $distance;
            }
        }

        return $order;
    }

    private function fixedGaps(array &$options, array $limits, array $required): array
    {
        $fixed = [];
        if (!in_array(0, $limits, true)) {
            return $fixed;
        }

        foreach ($limits as $id => $limit) {
            if ($limit === 0 && $required !== []) {
                foreach (DeferredLabel::enclosedSources($this->patterns[$id], $required) as $source => $_) {
                    $options[$source] = [['empty', null], ['text', null]];
                }
            }
        }

        $text = array_fill_keys(array_keys($this->sources), 'text');
        foreach ($limits as $id => $_) {
            $pattern = $this->patterns[$id];
            foreach ($pattern['sources'] as $source => $_) {
                foreach ($options[$source] as [$kind]) {
                    if ($kind !== 'empty' && $kind !== 'text') {
                        continue 3;
                    }
                }
            }
            if (DeferredLabel::additionalSpaces($pattern, $text) === 0) {
                $fixed[$id] = true;
            }
        }

        return $fixed;
    }

    private function boundaries(array $ceilings, array $spaceLimits, array $required): Generator
    {
        $options = [];
        foreach ($this->sources as $source => $labels) {
            // Even a zero-width space can change the capitalization of the next word.
            if (array_all(array_keys($labels), fn (int $id) => isset($this->ignoreGaps[$id])
                || (($spaceLimits[$id] ?? null) === 0 && $this->patterns[$id]['transform'] !== TextTransform::Capitalize))) {
                $options[$source] = [['empty', null], ['text', null]];
            } else {
                $options[$source] = $this->options[$source] ??= $this->boundaryOptions($source, $labels);
            }
        }
        $singletons = $memberships = $pending = $priority = [];
        foreach ($required as $key => $members) {
            if (count($members) === 1) {
                $singletons += $members;
                continue;
            }
            $pending[$key] = count($members);
            foreach ($members as $member => $_) {
                $memberships[$member][] = $key;
                $priority[$member] = min($priority[$member] ?? PHP_INT_MAX, count($members));
            }
        }
        $fixed = $this->fixedGaps($options, $spaceLimits, $singletons) + $this->ignoreGaps;
        $sources = $this->order;
        if ($priority !== []) {
            usort($sources, static fn ($left, $right) => ($priority[$left] ?? PHP_INT_MAX) <=> ($priority[$right] ?? PHP_INT_MAX));
        }
        // Each gap in a margin box needs at most one passage of ordinary spaces.
        $remaining = 0;
        foreach ($this->patterns as $id => $pattern) {
            if (isset($this->ignoreGaps[$id])) {
                continue;
            }
            if (!isset($spaceLimits[$id]) || $pattern['transform'] === TextTransform::Capitalize) {
                $remaining = count($sources);
                break;
            }
            $remaining += min(count($sources), $spaceLimits[$id]);
        }
        $kinds = $seen = [];
        $states = [[0, [], [], [], [], $remaining, $pending]];
        for ($i = 0; $i >= 0;) {
            $source = $sources[$i];
            [$index, $minimum, $spaces, $active, $coupled, $remaining, $pending] = $states[$i];
            $option = $options[$source][$index] ?? null;
            if ($option === null) {
                unset($states[$i], $kinds[$source]);
                --$i;
                continue;
            }
            ++$states[$i][0];
            [$kind, $extra] = $option;
            $kinds[$source] = $kind;
            [$leading, $text] = DeferredLabel::CONTINUATIONS[$kind];
            if (!$text && (isset($singletons[$source]) || ($kind === 'space' && --$remaining < 0))) {
                continue;
            }
            foreach ($memberships[$source] ?? [] as $group) {
                if ($text) {
                    unset($pending[$group]);
                } elseif (isset($pending[$group]) && --$pending[$group] === 0) {
                    continue 2;
                }
            }
            $capitalize = false;
            foreach ($this->sources[$source] as $id => $copies) {
                $pattern = $this->patterns[$id];
                if (isset($fixed[$id])) {
                    $spaces[$id] = 0;
                } elseif ($extra !== null) {
                    $spaces[$id] = ($spaces[$id] ?? 0) + $extra[$id];
                } elseif (isset($pattern['joins'])) {
                    $coupled[$id] = $kind;
                    $spaces[$id] = $pattern['joins'][$kind];
                } else {
                    $coupled[$id] = [];
                    $spaces[$id] = DeferredLabel::additionalSpaces($pattern, $kinds, $coupled[$id]);
                }
                if ($spaces[$id] > ($spaceLimits[$id] ?? PHP_INT_MAX)) {
                    continue 2;
                }
                $capitalize = $capitalize || $pattern['transform'] === TextTransform::Capitalize;
                $minimum[$id] = ($minimum[$id] ?? $pattern['base'])
                    + ($text ? $copies * min($pattern['advances']->narrowest, $pattern['space']) : 0);
                if (($text || !$pattern['empty']) && $minimum[$id] + $spaces[$id] * $pattern['space'] > $ceilings[$id]) {
                    continue 2;
                }
            }
            if ($text) {
                $profile = serialize([$this->sources[$source], $capitalize && $leading]);
                $active[$profile] = ($active[$profile] ?? 0) + 1;
            }
            $key = hash('sha256', serialize([$i, $spaces, $active, $coupled, $pending]), true);
            if (($seen[$key] ?? -1) >= $remaining) {
                continue;
            }
            if (count($seen) === MarginGlyphPairs::SEARCH_LIMIT) {
                $seen = [];
            }
            $seen[$key] = $remaining;
            if (isset($sources[$i + 1])) {
                $states[++$i] = [0, $minimum, $spaces, $active, $coupled, $remaining, $pending];
            } else {
                yield $kinds;
            }
        }
    }

    private function boundaryOptions(string|int $source, array $labels): array
    {
        $key = '|'.rawurlencode("$source").'|';
        $cases = [];
        foreach ($labels as $id => $copies) {
            $pattern = $this->patterns[$id];
            $gap = $pattern['gaps'][1][$key] ?? null;
            if ($pattern['transform'] === TextTransform::Capitalize || ($gap[0] ?? null) !== $copies) {
                return array_map(static fn (string $kind) => [$kind, null], array_keys(DeferredLabel::CONTINUATIONS));
            }
            foreach (['empty' => 0, 'space' => 1, 'text' => 2, 'leading' => 3, 'trailing' => 4, 'both' => 5] as $kind => $i) {
                $cases[$kind][$id] = $i === 0 ? 0 : $gap[$i];
            }
        }
        $distinct = [];
        foreach ($cases as $kind => $spaces) {
            $signature = serialize([DeferredLabel::CONTINUATIONS[$kind][1], $spaces]);
            $distinct[$signature] ??= [$kind, $spaces];
        }

        return array_values($distinct);
    }

    private function search(
        array $steps, array $widths, array $last, array $gaps, array $ranges, array $ceilings, array $exact, Closure $accept,
    ): bool {
        $pending = new SplStack();
        $pending->push([0, $widths, $steps[0][1], $gaps, 0]);
        $seen = $previous = [];
        while (!$pending->isEmpty()) {
            [$i, $widths, $contexts, $gaps, $start] = $pending->pop();
            [$source, , $trailing] = $steps[$i];
            $state = implode(':', $contexts);
            if ($start === 0) {
                $key = $i.':'.$state.'|'.implode(':', $widths).'|'.serialize($gaps);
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
                $pending->push([$i, $widths, $contexts, $gaps, $end]);
            }
            for ($j = $start; $j < $end; ++$j) {
                [$increments, $next, $space] = $choices[$j];
                $candidate = $widths;
                $updated = $gaps;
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
                    if ($gaps[$id][0] < 2) {
                        $updated[$id][0] = min(2, $gaps[$id][0] + $count * $this->sources[$source][$id]);
                    }
                    if ($space) {
                        $updated[$id][1] = 1;
                    }
                }
                if ($candidate !== $widths || $contexts !== $next || $updated !== $gaps) {
                    $pending->push([$i, $candidate, $next, $updated, 0]);
                }
                foreach ($next as $id => $context) {
                    if ($last[$id] !== $i) {
                        continue;
                    }
                    $width = self::completeWidth($this->patterns[$id], $candidate[$id], $trailing ? '' : $context);
                    if ($width === null || max($this->patterns[$id]['floor'], $width) < $ranges[$id][0] || $width > $ranges[$id][1]) {
                        continue 2;
                    }
                    $candidate[$id] = $width;
                }
                if (isset($steps[$i + 1])) {
                    $pending->push([$i + 1, $candidate, $steps[$i + 1][1], $updated, 0]);
                } elseif ($accept($candidate, $updated)) {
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

        return $suffix === null || $width + $suffix > $pattern['limit'] ? null : $width + $suffix;
    }

    private function transitions(string|int $source, array $contexts): array
    {
        $steps = [];
        // Both kinds of space have the same width inside a word. Only ordinary spaces can collapse at the boundaries.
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
            // A space can enable justification without changing the text width.
            $wordGap = $code === 32 && isset($this->wordGaps[$source]);
            $key = implode(':', $widths).'|'.implode(':', $next).($wordGap ? ' ' : '');
            $steps[$key] = [$widths, $next, $code === 32];
        }

        return array_values($steps);
    }
}
