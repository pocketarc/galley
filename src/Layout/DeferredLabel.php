<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use InvalidArgumentException;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\CounterReference;
use PocketArc\Galley\Css\CounterStyle;
use PocketArc\Galley\Css\CounterSymbols;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Html\Language;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\PdfWriter;

final class DeferredLabel
{
    public const array CONTINUATIONS = [
        'empty' => [false, false, false, 0],
        'space' => [true, false, true, 0],
        'text' => [false, true, false, 0],
        'trailing' => [false, true, true, 0],
        'leading' => [true, true, false, 0],
        'both' => [true, true, true, 0],
    ];

    public private(set) array $counterNames = [];
    public private(set) array $references = [];
    public readonly int $minimumAdvance;
    private readonly array $ownCounterNames;
    public private(set) array $sources = [];
    private array $missing = [];
    private array $titles = [];
    private array $assignments = [];
    private array $parts = [];
    private array $styles = [];
    private ?array $fixed = null;
    private ?array $runs = null;
    private array $lastCounters = [];
    private readonly int $spaceWidth;
    private readonly bool $dutch;

    public function __construct(
        private readonly LineBreaker $breaker,
        private readonly TextTransform $transform,
        private readonly ?string $language,
        private readonly int $widthPx,
        iterable $fragments,
        private readonly int $limit = PHP_INT_MAX,
        bool $standalone = true,
    ) {
        $this->spaceWidth = $breaker->advanceIfFits(' ', PHP_INT_MAX >> 2);
        $this->dutch = $transform === TextTransform::Capitalize && Language::isDutch($language);
        $remaining = $this->limit;
        $minimum = 0;
        $hasText = false;
        foreach ($fragments as $part) {
            // A cyclic counter with one symbol can fall back to decimal if the symbol exceeds the length limit.
            if ($part instanceof CounterReference && $part->name === 'pages'
                && $part->style instanceof CounterSymbols && $part->style->isConstantCycle()) {
                $part = $part->format(['pages' => 1]);
            }
            if ($part instanceof CounterReference) {
                if ($part->name === 'pages') {
                    $this->styles[spl_object_id($part->style)] = $part->style;
                } else {
                    $this->counterNames[$part->name] = true;
                }
            } elseif ($part === null || (is_array($part) && isset($part['pending']))) {
                $this->missing[count($this->parts)] = $part['pending'] ?? null;
                $part = null;
            } elseif (is_array($part)) {
                $key = $part['string'].' '.$part['position'];
                $this->references[$key] = [$part['string'], $part['position']];
                $part = $key;
            } elseif ($part === '') {
                continue;
            } else {
                $part = $this->fragment($part, $remaining, null);
                $remaining -= $part['length'];
                if ($part['length'] > 0) {
                    $minimum += min($part['widths']) + ($hasText ? 1000 * $breaker->letterSpacingPx : 0);
                    $hasText = true;
                    if ($minimum > $widthPx * 1000) {
                        throw new InvalidArgumentException(MarginLayout::WIDTH_ERROR);
                    }
                }
            }
            $this->parts[] = $part;
        }
        $this->minimumAdvance = $minimum;
        $this->ownCounterNames = $this->counterNames;
        if ($standalone && $this->references === [] && $this->styles === [] && $this->counterNames === []) {
            $this->fixed = $this->measure(1);
            $this->parts = [];
        }
    }

    public function withTitles(array $titles, array $assignments = []): self
    {
        $label = clone $this;
        $label->titles = $titles;
        $label->assignments = $assignments;
        $label->fixed = null;
        $label->runs = null;
        $label->lastCounters = [];
        $label->counterNames = $this->ownCounterNames;
        $label->sources = [];
        $copies = [];
        foreach ($this->parts as $part) {
            if (is_string($part)) {
                $copies[$part] = ($copies[$part] ?? 0) + 1;
            }
        }
        // Each copy of a passage grows by the same amount, even within one string assignment.
        foreach ($titles as $reference => $title) {
            $label->counterNames += $title->counterNames;
            foreach ($title->missing as $source) {
                $id = $source ?? $assignments[$reference] ?? $reference;
                $label->sources[$id] = ($label->sources[$id] ?? 0) + $copies[$reference];
            }
        }

        return $label;
    }

    public static function adjacentSources(array $labels): array
    {
        if (!array_any($labels, static fn (self $label) => count($label->sources) > 1)) {
            return [];
        }
        $counts = $pairs = [];
        foreach ($labels as $label) {
            foreach ($label->sources as $source => $count) {
                $counts[$source] = ($counts[$source] ?? 0) + $count;
            }
            if (count($label->sources) < 2) {
                continue;
            }
            $previous = null;
            foreach ($label->parts as $part) {
                $title = is_string($part) ? $label->titles[$part] : null;
                if ($title === null || count($title->parts) !== 1 || $title->missing === []) {
                    $previous = null;
                    continue;
                }
                $source = $title->missing[array_key_first($title->missing)] ?? $label->assignments[$part] ?? $part;
                if ($previous !== null) {
                    $pairs[$previous][$source] = ($pairs[$previous][$source] ?? 0) + 1;
                }
                $previous = $source;
            }
        }

        // Only the combined text matters when two passages always appear together in the same order.
        $joined = [];
        foreach ($pairs as $previous => $following) {
            foreach ($following as $source => $count) {
                if ($counts[$previous] === $count && $counts[$source] === $count) {
                    $joined[$source] = true;
                }
            }
        }

        return $joined;
    }

    public function withoutSources(array $empty): self
    {
        if (array_intersect_key($this->sources, $empty) === []) {
            return $this;
        }
        $titles = $this->titles;
        foreach ($titles as $reference => $title) {
            $copy = clone $title;
            foreach ($title->missing as $index => $source) {
                $id = $source ?? $this->assignments[$reference] ?? $reference;
                if (isset($empty[$id])) {
                    unset($copy->parts[$index], $copy->missing[$index]);
                }
            }
            $titles[$reference] = $copy;
        }

        return $this->withTitles($titles, $this->assignments);
    }

    private function fixedParts(array $values, ?string $assignment): iterable
    {
        foreach ($this->parts as $index => $part) {
            if ($part === null && $assignment !== null) {
                yield ['pending' => $this->missing[$index] ?? $assignment];
                continue;
            }
            if ($part instanceof CounterReference && $part->name !== 'pages') {
                $text = $part->format($values);
                if ($text === '') {
                    continue;
                }
                $part = $this->fragment($text, $this->limit, null);
            }
            yield $part;
        }
    }

    private function pageStyles(): iterable
    {
        yield from $this->styles;
        foreach ($this->titles as $title) {
            yield from $title->styles;
        }
    }

    public function dependsOnPageCount(): bool
    {
        return $this->styles !== [] || array_any($this->titles, static fn (self $title) => $title->styles !== []);
    }

    public static function counts(array $labels, int $completedPages): iterable
    {
        $start = max(1, $completedPages);
        $period = 1;
        $decimal = false;
        $variableUntil = 1;
        $seen = [];
        foreach ($labels as $label) {
            foreach ($label->pageStyles() as $id => $style) {
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                if ($style === CounterStyle::Decimal || $style === CounterStyle::LeadingZero) {
                    $decimal = true;
                } elseif ($style === CounterStyle::LowerRoman || $style === CounterStyle::UpperRoman) {
                    $variableUntil = max($variableUntil, 4000);
                    $decimal = true;
                } elseif ($style instanceof CounterSymbols && ($from = $style->decimalFrom()) !== null) {
                    // Once all custom counters fall back to decimal, only the digit count affects their widths.
                    $variableUntil = max($variableUntil, $from);
                    $decimal = true;
                } elseif ($style instanceof CounterSymbols && ($cycle = $style->period()) !== null) {
                    $divisor = $period;
                    $remainder = $cycle;
                    while ($remainder !== 0) {
                        [$divisor, $remainder] = [$remainder, $divisor % $remainder];
                    }
                    $period = min(PdfWriter::MAX_PAGES, intdiv($period, $divisor) * $cycle);
                } else {
                    $variableUntil = PdfWriter::MAX_PAGES + 1;
                }
            }
        }
        while ($start < $variableUntil && $start <= PdfWriter::MAX_PAGES) {
            yield $start++;
        }
        // All decimal digits have equal width in each built-in font.
        while ($start <= PdfWriter::MAX_PAGES) {
            $next = $decimal ? 10 ** strlen(strval($start)) : PdfWriter::MAX_PAGES + 1;
            $end = min($start + $period, $next, PdfWriter::MAX_PAGES + 1);
            for ($count = $start; $count < $end; ++$count) {
                yield $count;
            }
            $start = $next;
        }
    }

    public function measure(int $pages, array $counters = []): array
    {
        if ($this->dependsOnPageCount()) {
            return $this->bindCounters($counters)($pages);
        }
        $values = array_intersect_key($counters, $this->counterNames);
        if ($this->fixed !== null && $this->lastCounters === $values) {
            return $this->fixed;
        }
        $parts = $this->titles === [] ? $this->parts : $this->bind($values);
        $measurement = $this->measureParts($parts, $values, $this->unfinished());
        $this->lastCounters = $values;

        return $this->fixed = $measurement;
    }

    private function measureParts(array $parts, array $values, bool $incomplete): array
    {
        $initial = [0, 0, 0, false, '', []];
        [$width, $length, $spaces, , , $case] = $this->append($parts, $values, $initial);
        $measurement = [max(0, $width), $length, $spaces, $incomplete];
        if ($incomplete) {
            $starts = $case['starts'] ?? [];
            $uniform = count($starts) <= 1 && !isset($starts['unknown']);
            $start = $uniform ? array_key_first($starts) ?? 'a' : 'a';
            $copies = count($this->sources) === 1 && $uniform ? $this->sources[array_key_first($this->sources)] : 1;
            $continuation = ['start' => $start, 'copies' => $copies];
            if ($uniform && isset($case['gap'])) {
                $continuation['repetitions'] = array_values(array_unique($this->sources));
                $spaces = $case['spaces'] ?? [];
                // Matching gaps between unfinished passages give both labels the same number of extra spaces.
                $continuation['gaps'] = [$case['head'] ?? null, $spaces, $case['gap']];
                $continuation['pieces'] = isset($case['pieces']) ? $case['pieces']->definitions() : [];
                if (trim($case['head'] ?? '') !== '' || trim($case['gap']) !== '') {
                    $spaces[] = 1;
                }
                $continuation['space-repetitions'] = array_values(array_unique($spaces));
            }
            if ($uniform && isset($case['joins'])) {
                $known = $case['joins']['empty'][3];
                $continuation['joins'] = array_map(static fn (array $join) => $join[3] - $known, $case['joins']);
            }
            if (isset($case['changes'])) {
                if ($uniform && $starts[$start] === $copies) {
                    $continuation['suffix'] = $this->suffixWidths($parts, $values, $initial, $width);
                    $continuation['dutch'] = $this->dutch;
                } else {
                    $continuation['changes'] = array_keys($case['changes']);
                    try {
                        $continuation['empty'] = $this->append($parts, $values, $initial, false)[0] - $width;
                    } catch (InvalidArgumentException) {
                        $continuation['empty'] = null;
                    }
                }
            }
            if (isset($case['context']) && (!$uniform || isset($continuation['changes']))) {
                $continuation['label'] = $case['context']->key($this->language);
            }
            $measurement[] = $continuation;
        }

        return $measurement;
    }

    private function suffixWidths(array $parts, array $values, array $initial, int $minimum): array
    {
        $widths = [];
        foreach ($this->dutch ? ['', 'a', "a'", 'i'] : ['', 'a', "a'"] as $ending) {
            try {
                $widths[$ending] = $this->append($parts, $values, $initial, $ending)[0] - $minimum;
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return $widths ?: throw new InvalidArgumentException(MarginLayout::WIDTH_ERROR);
    }

    private function unfinished(): bool
    {
        return $this->missing !== [] || $this->sources !== [];
    }

    public function titlePattern(array $case): ?array
    {
        if ($this->sources === []) {
            return null;
        }
        $pattern = ['sources' => $this->sources, 'language' => Language::primary($this->language), 'start' => $case['start']];
        if (isset($case['gaps']) && !isset($case['changes']) && !isset($case['suffix'])) {
            $pattern['gaps'] = [$case['start'], self::boundaries(...$case['gaps'])];
            $pattern['boundaries'] = $case['gaps'];
            $pattern['pieces'] = $case['pieces'];
        }
        if (!isset($case['joins']) || isset($case['changes'])) {
            if (!isset($pattern['gaps'])) {
                $pattern['label'] = $case['label'];
            }
            return $pattern + ['changes' => $case['changes'] ?? []];
        }

        // A fixed prefix changes the known width even when the title's width stays the same.
        $suffix = array_map(fn (int $width) => intdiv($width, $this->breaker->base->sizePx), $case['suffix'] ?? []);

        return $pattern + [
            'glyphs' => [array_key_first($this->sources), $case['start']],
            'suffix' => $suffix,
            'joins' => $case['joins'],
            'copies' => $case['copies'],
            'endings' => $case['suffix'] ?? [0],
        ];
    }

    private function fixedSpan(array $part, ?string $before): array
    {
        $effects = [];
        if ($before === null && !$part['leading'] && $part['length'] > 0) {
            // The known width includes the fixed text, so only capitalization can change the shared advance.
            $minimum = min($part['widths']);
            $variable = self::context(null, $part['suffix'], $this->dutch) === null;
            foreach ($part['widths'] as $context => $width) {
                $effects[$context] = [intdiv($width - $minimum, $this->breaker->base->sizePx),
                    $variable ? self::context($context, $part['suffix'], $this->dutch) : null];
            }
            if (!$variable && count($effects) === ($this->dutch ? 4 : 3) && max($part['widths']) === $minimum) {
                $effects = [];
            }
        }

        return [$part['leading'], $part['length'] > 0, $part['trailing'], $effects === [] ? '' : serialize($effects)];
    }

    public static function sourcesRequiringSpace(array $pattern): array
    {
        [$head, $inside, $tail] = $pattern['boundaries'];
        if ($head === null) {
            return [];
        }

        // A space between fixed text and a title adds width only when the title contains a glyph.
        $spaces = [];
        foreach ($pattern['pieces'] as $key => [$left, $right]) {
            $spaces[$key] = ($spaces[$left] ?? str_contains($left, ' ')) || ($spaces[$right] ?? str_contains($right, ' '));
        }
        $pending = [[$head, true, false], [$tail, false, true]];
        foreach ($inside as $gap => $_) {
            $pending[] = [$gap, false, false];
        }
        $seen = $required = [];
        while ($pending !== []) {
            [$gap, $before, $after] = array_pop($pending);
            if (isset($seen[$before][$after][$gap])) {
                continue;
            }
            $seen[$before][$after][$gap] = true;
            if (isset($pattern['pieces'][$gap])) {
                [$left, $right] = $pattern['pieces'][$gap];
                $pending[] = [$left, $before, $after || ($spaces[$right] ?? str_contains($right, ' '))];
                $pending[] = [$right, $before || ($spaces[$left] ?? str_contains($left, ' ')), $after];
                continue;
            }
            if (!$before) {
                $first = strpos($gap, ' ');
                if ($first === false) {
                    continue;
                }
                $gap = substr($gap, $first + 1);
            }
            if (!$after) {
                $last = strrpos($gap, ' ');
                if ($last === false) {
                    continue;
                }
                $gap = substr($gap, 0, $last);
            }
            $parts = explode('|', $gap);
            for ($i = 1; $i < count($parts); $i += 2) {
                $required[rawurldecode($parts[$i])] = true;
            }
        }

        return $required;
    }

    public static function enclosedSources(array $pattern, array $required): array
    {
        [$head, , $tail] = $pattern['boundaries'];
        if ($head === null) {
            return [];
        }

        $enclosed = [];
        foreach ([$head, $tail] as $reverse => $gap) {
            $pending = [$gap];
            $seen = [];
            $inside = false;
            while ($pending !== []) {
                $piece = array_pop($pending);
                if (isset($seen[$inside][$piece])) {
                    continue;
                }
                $seen[$inside][$piece] = true;
                if (isset($pattern['pieces'][$piece])) {
                    [$left, $right] = $pattern['pieces'][$piece];
                    $pending[] = $reverse ? $left : $right;
                    $pending[] = $reverse ? $right : $left;
                    continue;
                }
                $parts = explode('|', $piece);
                if ($reverse) {
                    $parts = array_reverse($parts);
                }
                for ($i = 1; $i < count($parts); $i += 2) {
                    $source = rawurldecode($parts[$i]);
                    if ($inside) {
                        $enclosed[$source] = true;
                    } elseif (isset($required[$source])) {
                        $inside = true;
                    }
                }
            }
        }

        return $enclosed;
    }

    public static function additionalSpaces(array $pattern, array $kinds, ?array &$pending = null): int
    {
        [$head, $inside, $tail] = $pattern['boundaries'];
        $cache = [];
        foreach ($pattern['pieces'] as $key => [$left, $right]) {
            $cache[$key] = self::joinGaps(self::gapJoins($left, $kinds, $cache), self::gapJoins($right, $kinds, $cache));
        }
        $fixed = [self::CONTINUATIONS['text'], self::CONTINUATIONS['text']];
        $spaces = static function (string $gap, bool $left, bool $right) use (&$cache, $fixed, $kinds, &$pending): int {
            $joins = self::gapJoins($gap, $kinds, $cache);
            if (isset($joins[2])) {
                $pending[] = $joins[2];
                unset($joins[2]);
            }
            if ($left) {
                $joins = self::join($fixed, $joins);
            }
            if ($right) {
                $joins = self::join($joins, $fixed);
            }

            return $joins[1][3] - $joins[0][3];
        };
        $total = $head === null ? 0 : $spaces($head, false, true);
        foreach ($inside as $gap => $count) {
            $total += $count * $spaces($gap, true, true);
        }

        return $total + $spaces($tail, $head !== null, false);
    }

    private static function gapJoins(string $gap, array $kinds, array &$cache): array
    {
        if (isset($cache[$gap])) {
            return $cache[$gap];
        }
        // Adjacent spaces can collapse into one where two unfinished passages meet.
        $joins = [self::CONTINUATIONS['empty'], self::CONTINUATIONS['empty']];
        foreach (explode('|', $gap) as $i => $part) {
            if ($i % 2 === 1) {
                $kind = $kinds[rawurldecode($part)] ?? null;
                $value = [self::CONTINUATIONS['empty'], self::CONTINUATIONS[$kind ?? 'empty']];
                if ($kind === null) {
                    // The same passages remain unfinished at each given search depth.
                    $value[] = [self::CONTINUATIONS['empty'], '', self::CONTINUATIONS['empty']];
                }
                $joins = self::joinGaps($joins, $value);
            } elseif ($part !== '') {
                $joins = self::joinGaps($joins, [self::CONTINUATIONS['space'], self::CONTINUATIONS['space']]);
            }
        }

        return $cache[$gap] = $joins;
    }

    private static function joinGaps(array $left, array $right): array
    {
        if (!isset($left[2]) && !isset($right[2])) {
            return self::join($left, $right);
        }
        // Spaces collapse the same way within a run regardless of the order in which titles resolve.
        $run = self::joinBoundary($left[2][2] ?? $left[1], $right[2][0] ?? $right[1]);
        if (!isset($left[2])) {
            $key = [$run, $right[2][1], $right[2][2]];
        } elseif (!isset($right[2])) {
            $key = [$left[2][0], $left[2][1], $run];
        } else {
            $middle = hash('sha256', serialize([$left[2][1], $run, $right[2][1]]), true);
            $key = [$left[2][0], $middle, $right[2][2]];
        }
        unset($left[2], $right[2]);

        return [...self::join($left, $right), $key];
    }

    private static function boundaries(?string $head, array $inside, string $tail): array
    {
        $groups = [];
        $record = static function (string $gap, int $count, bool $left, bool $right) use (&$groups): void {
            $key = trim($gap);
            if ($key === '') {
                return;
            }
            if (!str_contains($key, '|')) {
                $key .= ($left ? 'L' : '').($right ? 'R' : '');
            }
            // The measured width already includes fixed spaces between known words.
            $fixed = $left && $right && str_contains($gap, ' ') ? $count : 0;
            $widths = $groups[$key] ?? [0, 0, 0, 0, 0, 0];
            $widths[0] += $count;
            $widths[1] += ($left && $right ? $count : 0) - $fixed;
            foreach ([2 => [false, false], [true, false], [false, true], [true, true]] as $i => [$leading, $trailing]) {
                $before = $left && ($leading || str_starts_with($gap, ' ')) ? $count : 0;
                $after = $right && ($trailing || str_ends_with($gap, ' ')) ? $count : 0;
                $widths[$i] += $before + $after - $fixed;
            }
            $groups[$key] = $widths;
        };
        if ($head !== null) {
            $record($head, 1, false, true);
        }
        foreach ($inside as $gap => $count) {
            $record($gap, $count, true, true);
        }
        $record($tail, 1, $head !== null, false);
        ksort($groups);

        return $groups;
    }

    private static function join(array $left, array $right): array
    {
        if ($left === []) {
            return $right;
        }
        foreach ($right as $i => $boundary) {
            $left[$i] = self::joinBoundary($left[$i], $boundary);
        }

        return $left;
    }

    private static function joinBoundary(array $left, array $right): array
    {
        [$start, $before, $end, $count] = $left;
        [$leading, $text, $trailing, $spaces] = $right;
        // A space beside the unknown passage counts only if it falls inside the label.
        if ($before && $text && ($end || $leading)) {
            ++$count;
        }

        return [$start || (!$before && $leading), $before || $text, $trailing || (!$text && $end), $count + $spaces];
    }

    public function bindCounters(array $counters): Closure
    {
        if (!$this->dependsOnPageCount()) {
            $fixed = $this->measure(1, $counters);

            return static fn (int $pages) => $fixed;
        }
        $values = array_intersect_key($counters, $this->counterNames);
        if ($this->runs === null || $values !== $this->lastCounters) {
            $this->runs = $this->bind($values);
            $this->lastCounters = $values;
        }
        $runs = $this->runs;
        $incomplete = $this->unfinished();

        return fn (int $pages) => $this->measureParts($runs, ['pages' => $pages], $incomplete);
    }

    private function bind(array $values, ?string $assignment = null): array
    {
        // A fixed counter can be empty or separate repeated page counts.
        $titles = $styles = $groups = $fixed = [];
        $variable = null;
        foreach ($this->fixedParts($values, $assignment) as $part) {
            if (is_string($part)) {
                // Expanding the same title for each reference would duplicate its fragments.
                $title = $this->titles[$part];
                $depends = $title->dependsOnPageCount();
                $source = $this->assignments[$part] ?? $part;
                $key = $title->missing === [] ? spl_object_id($title) : $source;
                $part = $titles[$key] ??= self::run($title->bind($values, $source), $depends);
                if (!$depends) {
                    $fixed[] = $part;
                    continue;
                }
            } elseif ($part instanceof CounterReference) {
                $part = $styles[spl_object_id($part->style)] ??= $part;
            } else {
                $fixed[] = $part;
                continue;
            }
            $groups[] = [$variable, $fixed];
            $variable = $part;
            $fixed = [];
        }
        $groups[] = [$variable, $fixed];

        $runs = [];
        if ($groups[0][1] !== []) {
            $runs[] = self::run($groups[0][1]);
        }
        $sequence = $distinct = [];
        for ($i = 1; $i < count($groups); ++$i) {
            [$part, $separator] = $groups[$i];
            $key = spl_object_id($part).':'.serialize(array_map(
                static fn ($piece) => $piece instanceof Closure ? spl_object_id($piece) : $piece, $separator,
            ));
            $sequence[] = $distinct[$key] ??= $separator === [] ? $part : self::run([$part, self::run($separator)], true);
        }

        // Pairs of adjacent runs can repeat even when the separators alternate.
        while (count($distinct) < count($sequence)) {
            $pairs = $distinct = [];
            for ($i = 0; $i < count($sequence); $i += 2) {
                $first = $sequence[$i];
                $second = $sequence[$i + 1] ?? null;
                if ($second === null) {
                    $pairs[] = $first;
                    break;
                }
                $key = spl_object_id($first).':'.spl_object_id($second);
                $pairs[] = $distinct[$key] ??= self::run([$first, $second], true);
            }
            $sequence = $pairs;
        }

        return [...$runs, ...$sequence];
    }

    private static function run(array $parts, bool $variable = false): Closure
    {
        return static function (self $label, array $state, int $pages, string|false|null $ending) use ($parts, $variable): array {
            static $cache = [];
            static $last = null;
            // Running titles can depend on the page count, which is constant across the sheet.
            if ($variable && $last !== $pages) {
                $cache = [];
                $last = $pages;
            }
            [$width, $length, $spaces, $space, $before, $case] = $state;
            // The page count can affect the next word's capitalization and whether the first space is needed.
            $prefix = $length > 0 ? 1 : 0;
            $key = serialize([$prefix, $space, $before, $ending]);
            if (!isset($cache[$key])) {
                try {
                    $cache[$key] = $label->append($parts, ['pages' => $pages], [0, $prefix, 0, $space, $before, []], $ending);
                } catch (InvalidArgumentException $error) {
                    $cache[$key] = $error->getMessage();
                }
            }
            if (is_string($cache[$key])) {
                throw new InvalidArgumentException($cache[$key]);
            }
            [$advance, $size, $extra, $space, $before, $runCase] = $cache[$key];
            $width += $advance;
            $length += $size - $prefix;
            if ($width > $label->widthPx * 1000 || $length > $label->limit) {
                throw new InvalidArgumentException(MarginLayout::WIDTH_ERROR);
            }

            foreach ($runCase['starts'] ?? [] as $context => $count) {
                $case['starts'][$context] = ($case['starts'][$context] ?? 0) + $count;
            }
            if (isset($runCase['joins'])) {
                $case['joins'] = self::join($case['joins'] ?? [], $runCase['joins']);
            }
            if (isset($runCase['gap'])) {
                if (isset($runCase['pieces'])) {
                    $case['pieces'] ??= new MarginPieces();
                    $case['pieces']->append($runCase['pieces']);
                }
                self::mergeGaps($case, $runCase['head'] ?? null, $runCase['gap']);
                foreach ($runCase['spaces'] ?? [] as $key => $count) {
                    $case['spaces'][$key] = ($case['spaces'][$key] ?? 0) + $count;
                }
            }
            if (isset($runCase['context'])) {
                $case['context']->append($runCase['context']);
            }
            if (isset($runCase['changes'])) {
                $case['changes'] = ($case['changes'] ?? []) + $runCase['changes'];
            }

            return [$width, $length, $spaces + $extra, $space, $before, $case];
        };
    }

    private static function mergeGaps(array &$case, ?string $head, string $tail): void
    {
        // Each copy of a title can have different leading and trailing spaces.
        $gap = ($case['gap'] ?? '').($head ?? $tail);
        if (strlen($gap) > 64) {
            if (trim($gap) === '') {
                $gap = ' ';
            } else {
                $case['pieces'] ??= new MarginPieces();
                $gap = $case['pieces']->join($case['gap'] ?? '', $head ?? $tail);
            }
        }
        if ($head === null) {
            $case['gap'] = $gap;
            return;
        }
        if (!isset($case['head'])) {
            $case['head'] = $gap;
        } elseif (trim($gap) !== '') {
            $case['spaces'][$gap] = ($case['spaces'][$gap] ?? 0) + 1;
        }
        $case['gap'] = $tail;
    }

    private function append(iterable $parts, array $counters, array $state, string|false|null $ending = null): array
    {
        [$width, $length, $spaces, $space, $before, $case] = $state;
        $letter = 1000 * $this->breaker->letterSpacingPx;
        $track = $ending === null && count($this->sources) === 1;
        $multiple = $ending === null && count($this->sources) > 1;
        $capitalize = ($track || $multiple) && $this->transform === TextTransform::Capitalize
            && GlyphWidths::table($this->breaker->base->face) !== null;
        if ($capitalize) {
            $case['context'] = new MarginContext();
        }
        foreach ($parts as $part) {
            if ($part instanceof Closure) {
                [$width, $length, $spaces, $space, $before, $case] = $part($this,
                    [$width, $length, $spaces, $space, $before, $case], $counters['pages'] ?? 1, $ending);
                continue;
            }
            if ($part === null || (is_array($part) && isset($part['pending']))) {
                if ($ending === false) {
                    continue;
                }
                if ($track) {
                    $case['joins'] = self::join($case['joins'] ?? [], self::CONTINUATIONS);
                } elseif ($multiple) {
                    self::mergeGaps($case, null, '|'.rawurlencode($part['pending']).'|');
                }
                if ($capitalize) {
                    $context = $before === null ? 'unknown' : ($space ? '' : $before);
                    $case['starts'][$context] = ($case['starts'][$context] ?? 0) + 1;
                    $case['context']->pending(serialize([$part['pending'], $context]));
                }
                $before = null;
                continue;
            }
            if ($part instanceof CounterReference) {
                $value = $part->format($counters);
                if ($value === '') {
                    continue;
                }
                $part = $this->fragment($value, $this->limit - $length, $space && $before !== null ? '' : $before);
            }
            if ($capitalize) {
                // A missing title or an empty counter can bring two passages together.
                $case['context']->fixed($this->fixedSpan($part, $before));
            }
            // The page counter can determine whether a word boundary falls between copies of a title.
            if ($track) {
                $boundary = [$part['leading'], $part['length'] > 0, $part['trailing'], 0];
                $case['joins'] = self::join($case['joins'] ?? [], array_fill_keys(array_keys(self::CONTINUATIONS), $boundary));
            } elseif ($multiple) {
                self::mergeGaps($case, $part['length'] === 0 ? null : ($part['leading'] ? ' ' : ''), $part['trailing'] ? ' ' : '');
            }
            $join = $space || $part['leading'];
            $space = $part['trailing'];
            if ($part['leading'] || ($join && $before !== null)) {
                $before = '';
            }
            if ($part['length'] === 0) {
                continue;
            }
            if ($length > 0) {
                // Letter spacing applies across fragment boundaries within a label.
                $width += $letter;
                if ($join) {
                    ++$length;
                    ++$spaces;
                    $width += $this->spaceWidth + $letter;
                }
            }
            if (is_string($ending)) {
                $before ??= $ending;
            }
            $context = $this->transform === TextTransform::Capitalize ? $before : '';
            // Missing text can shift a word boundary and change which letter gets capitalized.
            if ($context === null) {
                $minimum = min($part['widths']);
                foreach ($part['widths'] as $advance) {
                    if ($advance > $minimum) {
                        $case['changes'][$advance - $minimum] = true;
                    }
                }
                $width += $minimum;
            } else {
                $width += $part['widths'][$context] ?? throw new InvalidArgumentException(MarginLayout::WIDTH_ERROR);
            }
            $length += $part['length'];
            $spaces += $part['spaces'];
            if ($width > $this->widthPx * 1000 || $length > $this->limit) {
                throw new InvalidArgumentException(MarginLayout::WIDTH_ERROR);
            }
            if ($this->transform === TextTransform::Capitalize) {
                $before = self::context($before, $part['suffix'], $this->dutch);
            }
        }

        return [$width, $length, $spaces, $space, $before, $case];
    }

    private function fragment(string $value, int $remaining, ?string $before): array
    {
        [$leading, $text, $trailing] = MarginContent::split($value, $remaining)
            ?? throw new InvalidArgumentException(sprintf(MarginLayout::LABEL_LENGTH_ERROR, $this->limit));
        // Only a word boundary before a fixed fragment can change its capitalization.
        $contexts = match (true) {
            $this->transform !== TextTransform::Capitalize || $leading => [''],
            $before !== null => [$before],
            $this->dutch => ['', 'a', "a'", 'i'],
            default => ['', 'a', "a'"],
        };
        $run = new TextRun($text, $this->transform, Color::BLACK);
        $widths = [];
        $error = null;
        foreach ($contexts as $context) {
            try {
                $display = $run->display($context, $this->language, $this->language);
                $width = $this->breaker->advanceIfFits($display, $this->widthPx * 1000);
                if ($width !== null) {
                    $widths[$context] = $width;
                }
            } catch (InvalidArgumentException $exception) {
                $error = $exception;
            }
        }
        if ($widths === []) {
            throw $error ?? new InvalidArgumentException(MarginLayout::WIDTH_ERROR);
        }

        return [
            'leading' => $leading, 'trailing' => $trailing, 'length' => strlen($text),
            'spaces' => substr_count($text, ' '), 'suffix' => substr($text, -3), 'widths' => $widths,
        ];
    }

    public static function context(?string $before, string $suffix, bool $dutch): ?string
    {
        if ($before === null && ($suffix === "'" || ($dutch && in_array(strtolower($suffix), ['i', "'i"], true)))) {
            return null;
        }
        $end = $before.$suffix;
        if ($dutch && preg_match("/(?<![a-z0-9_])(?<![a-z0-9_]')i$/i", $end)) {
            return 'i';
        }
        if (preg_match("/[a-z0-9_]'$/i", $end)) {
            return "a'";
        }

        return preg_match('/[a-z0-9_]$/i', $end) ? 'a' : '';
    }
}
