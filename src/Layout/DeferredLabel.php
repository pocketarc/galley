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
    public private(set) array $counterNames = [];
    public private(set) array $references = [];
    public readonly int $minimumAdvance;
    private readonly array $ownCounterNames;
    public private(set) ?string $titlePattern = null;
    private array $spaceCounts = [];
    private array $occurrences = [];
    private array $titles = [];
    private array $assignments = [];
    private array $parts = [];
    private array $styles = [];
    private ?array $fixed = null;
    private ?array $runs = null;
    private array $lastCounters = [];
    private readonly int $spaceWidth;
    private readonly bool $dutch;
    private bool $incomplete = false;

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
            } elseif (is_array($part)) {
                $key = $part['string'].' '.$part['position'];
                $this->references[$key] = [$part['string'], $part['position']];
                $part = $key;
            } elseif ($part === null) {
                $this->incomplete = true;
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
        $label->spaceCounts = $label->occurrences = [];
        foreach ($titles as $title) {
            $label->counterNames += $title->counterNames;
        }
        $label->titlePattern = $label->unfinished() && $this->ownCounterNames === [] ? $label->titlePattern() : null;

        return $label;
    }

    public function withFixedCounters(array $values): self
    {
        if ($this->ownCounterNames === [] || !$this->unfinished()) {
            return $this;
        }

        // Fixed counters can appear or disappear between copies of a running title.
        $label = clone $this;
        $label->fixed = $label->runs = null;
        $label->parts = iterator_to_array($this->fixedParts($values), false);
        $label->titlePattern = $label->titlePattern();

        return $label;
    }

    private function fixedParts(array $values): iterable
    {
        foreach ($this->parts as $part) {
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
            $start = count($starts) === 1 ? array_key_first($starts) : 'a';
            $continuation = ['start' => $start];
            if (isset($case['changes'])) {
                if (count($starts) === 1 && ($starts[$start] === 1 || $this->repetitions() === [$starts[$start]])) {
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
        return $this->incomplete || array_any($this->titles, static fn (self $title) => $title->incomplete);
    }

    private function titlePattern(): string
    {
        // A shared title has the same text in labels that collapse whitespace at the same boundaries.
        $pattern = hash_init('sha256');
        $copies = [];
        foreach ($this->parts as $i => $part) {
            if (is_array($part)) {
                $case = null;
                if ($this->transform === TextTransform::Capitalize) {
                    $minimum = min($part['widths']);
                    $case = [$part['suffix'], array_map(
                        fn (int $width) => intdiv($width - $minimum, $this->breaker->base->sizePx), $part['widths'],
                    )];
                }
                hash_update($pattern, serialize([$part['leading'], $part['length'] > 0, $part['trailing'],
                    $case]));
            } elseif ($part instanceof CounterReference) {
                hash_update($pattern, serialize([$part->name, spl_object_id($part->style)]));
            } elseif (is_string($part)) {
                $id = $this->assignments[$part] ?? $part;
                $copies[$id] = ($copies[$id] ?? 0) + 1;
                hash_update($pattern, serialize($id));
                $title = $this->titles[$part];
                if ($title->incomplete) {
                    $this->recordOccurrence($id, $i, $title);
                }
            } else {
                hash_update($pattern, serialize($part));
            }
        }
        if (count($copies) === 1 && reset($copies) > 1 && $this->styles === []
            && $this->repeatsWithSameCase(reset($this->titles))) {
            $this->spaceCounts = $this->repeatedSpaces(reset($this->titles), reset($copies));
        }

        return hash_final($pattern);
    }

    private function repeatsWithSameCase(self $title): bool
    {
        if ($this->transform !== TextTransform::Capitalize || GlyphWidths::table($this->breaker->base->face) === null) {
            return true;
        }

        $first = $title->parts[0] ?? null;

        return is_array($first) && ($first['leading']
            || ($first['length'] > 0 && $this->context(null, $first['suffix']) !== null));
    }

    private function repeatedSpaces(self $title, int $copies): array
    {
        // Adjacent copies of a title have spaces at every boundary or none at all.
        $first = $title->parts[0] ?? null;
        $last = $title->parts[array_key_last($title->parts)] ?? null;
        $leading = is_array($first) ? [$first['leading']] : [false, true];
        $trailing = is_array($last) ? [$last['trailing']] : [false, true];
        $counts = [];
        foreach ($leading as $left) {
            foreach ($trailing as $right) {
                $counts[] = $this->spacesWithTitle($left, $right, true);
            }
        }
        if ($title->minimumAdvance === 0) {
            $counts[] = $this->spacesWithTitle(false, false, false);
            $counts[] = $this->spacesWithTitle(true, true, false);
        }

        return [$copies, array_unique($counts)];
    }

    private function spacesWithTitle(bool $leading, bool $trailing, bool $nonempty): int
    {
        $spaces = 0;
        $text = $pending = false;
        foreach ($this->parts as $part) {
            $literal = is_array($part);
            $pending = $pending || ($literal ? $part['leading'] : $leading);
            if ($literal ? $part['length'] === 0 : !$nonempty) {
                continue;
            }
            if ($text && $pending) {
                ++$spaces;
            }
            $spaces += $literal ? $part['spaces'] : 0;
            $text = true;
            $pending = $literal ? $part['trailing'] : $trailing;
        }

        return $spaces;
    }

    public function spaceOffsets(int $known): array
    {
        if ($this->spaceCounts === []) {
            return [0];
        }
        [$copies, $counts] = $this->spaceCounts;

        return array_unique(array_map(static fn (int $n) => ($n + $copies - $known % $copies) % $copies, $counts));
    }

    private function recordOccurrence(string $reference, int $i, self $title): void
    {
        // Leading and trailing spaces in a title add no width at a label edge or next to a fixed space.
        $before = $this->parts[$i - 1] ?? null;
        $after = $this->parts[$i + 1] ?? null;
        if (($before !== null && !is_array($before)) || ($after !== null && !is_array($after))
            || ($title->minimumAdvance === 0 && (($before['length'] ?? null) === 0 || ($after['length'] ?? null) === 0))) {
            $this->occurrences[$reference]['unconstrained'] = 1;
            return;
        }
        $leading = $before['trailing'] ?? true;
        $case = '';
        if ($this->transform === TextTransform::Capitalize && !$leading) {
            $case = $this->context(null, $before['suffix']);
            if ($case === null) {
                $this->occurrences[$reference]['unconstrained'] = 1;
                return;
            }
        }
        $context = serialize([$leading, $after['leading'] ?? true, $case]);
        $this->occurrences[$reference][$context] = ($this->occurrences[$reference][$context] ?? 0) + 1;
    }

    public function repetitions(): array
    {
        if ($this->spaceCounts !== []) {
            return [$this->spaceCounts[0]];
        }
        $counts = [];
        foreach ($this->occurrences as $contexts) {
            foreach ($contexts as $count) {
                if ($count === 1) {
                    return [1];
                }
                $counts[$count] = true;
            }
        }

        return array_keys($counts);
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

    private function bind(array $values): array
    {
        // A fixed counter can be empty or separate repeated page counts.
        $titles = $styles = $groups = $fixed = [];
        $variable = null;
        foreach ($this->fixedParts($values) as $part) {
            if (is_string($part)) {
                // Expanding the same title for each reference would duplicate its fragments.
                $title = $this->titles[$part];
                $depends = $title->dependsOnPageCount();
                $part = $titles[spl_object_id($title)] ??= self::run($title->bind($values), $depends);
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
            if (isset($runCase['changes'])) {
                $case['changes'] = ($case['changes'] ?? []) + $runCase['changes'];
            }

            return [$width, $length, $spaces + $extra, $space, $before, $case];
        };
    }

    private function append(iterable $parts, array $counters, array $state, string|false|null $ending = null): array
    {
        [$width, $length, $spaces, $space, $before, $case] = $state;
        $letter = 1000 * $this->breaker->letterSpacingPx;
        foreach ($parts as $part) {
            if ($part instanceof Closure) {
                [$width, $length, $spaces, $space, $before, $case] = $part($this,
                    [$width, $length, $spaces, $space, $before, $case], $counters['pages'] ?? 1, $ending);
                continue;
            }
            if ($part === null) {
                if ($ending === false) {
                    continue;
                }
                if ($this->transform === TextTransform::Capitalize) {
                    $context = $space ? '' : ($before ?? 'a');
                    $case['starts'][$context] = ($case['starts'][$context] ?? 0) + 1;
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
                $before = $this->context($before, $part['suffix']);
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

    private function context(?string $before, string $suffix): ?string
    {
        if ($before === null && ($suffix === "'" || ($this->dutch && strtolower($suffix) === 'i'))) {
            return null;
        }
        $end = $before.$suffix;
        if ($this->dutch && preg_match("/(?<![a-z0-9_])(?<![a-z0-9_]')i$/i", $end)) {
            return 'i';
        }
        if (preg_match("/[a-z0-9_]'$/i", $end)) {
            return "a'";
        }

        return preg_match('/[a-z0-9_]$/i', $end) ? 'a' : '';
    }
}
