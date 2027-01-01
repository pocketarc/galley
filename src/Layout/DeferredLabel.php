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
use PocketArc\Galley\Html\Language;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\PdfWriter;

final class DeferredLabel
{
    public private(set) array $counterNames = [];
    public private(set) array $references = [];
    public readonly int $minimumAdvance;
    private readonly array $ownCounterNames;
    public readonly ?string $titlePattern;
    private array $occurrences = [];
    private array $spaceSeparators = [];
    private array $titles = [];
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
        $this->titlePattern = $this->references === [] ? null : $this->titlePattern();
        if ($standalone && $this->references === [] && $this->styles === [] && $this->counterNames === []) {
            $this->fixed = $this->measure(1);
            $this->parts = [];
        }
    }

    public function withTitles(array $titles): self
    {
        $label = clone $this;
        $label->titles = $titles;
        $label->fixed = null;
        $label->runs = null;
        $label->lastCounters = [];
        $label->counterNames = $this->ownCounterNames;
        foreach ($titles as $title) {
            $label->counterNames += $title->counterNames;
        }

        return $label;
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
        [$width, $length, $spaces] = $this->append($parts, $values, [0, 0, 0, false, '']);
        $this->lastCounters = $values;

        return $this->fixed = [max(0, $width), $length, $spaces, $this->unfinished()];
    }

    private function unfinished(): bool
    {
        return $this->incomplete || array_any($this->titles, static fn (self $title) => $title->incomplete);
    }

    private function titlePattern(): string
    {
        // A shared title has the same text in labels that collapse whitespace at the same boundaries.
        $pattern = hash_init('sha256');
        foreach ($this->parts as $i => $part) {
            if (is_array($part)) {
                hash_update($pattern, serialize([$part['leading'], $part['length'] > 0, $part['trailing'],
                    $this->transform === TextTransform::Capitalize ? [$part['suffix'], $part['widths']] : null]));
            } elseif ($part instanceof CounterReference) {
                hash_update($pattern, serialize([$part->name, spl_object_id($part->style)]));
            } else {
                hash_update($pattern, serialize($part));
                if (is_string($part)) {
                    $this->recordOccurrence($part, $i);
                }
            }
        }

        return hash_final($pattern);
    }

    private function recordOccurrence(string $reference, int $i): void
    {
        // Leading and trailing spaces in a title add no width at a label edge or next to a fixed space.
        $before = $this->parts[$i - 1] ?? null;
        $after = $this->parts[$i + 1] ?? null;
        if (($before !== null && !is_array($before)) || ($after !== null && !is_array($after))) {
            $this->occurrences[$reference]['unconstrained'] = 1;
            return;
        }
        if (($before['length'] ?? null) === 0 || ($after['length'] ?? null) === 0) {
            $this->spaceSeparators[$reference] = true;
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
        $counts = [];
        foreach ($this->titles as $reference => $title) {
            if (!$title->incomplete) {
                continue;
            }
            if (isset($this->spaceSeparators[$reference]) && $title->minimumAdvance === 0) {
                return [1];
            }
            foreach ($this->occurrences[$reference] as $count) {
                if ($count === 1) {
                    return [1];
                }
                $counts[$count] = true;
            }
        }

        return array_keys($counts);
    }

    public function hasVariableCase(bool $unknown = false): bool
    {
        if ($this->transform !== TextTransform::Capitalize) {
            return false;
        }

        // Missing text can shift a word boundary and change which letter gets capitalized.
        $titles = [];
        foreach ($this->parts as $part) {
            if (is_string($part)) {
                $title = $this->titles[$part];
                if ($titles[$part][$unknown] ??= $title->hasVariableCase($unknown)) {
                    return true;
                }
                $unknown = $unknown || $title->incomplete;
            } elseif ($part === null) {
                $unknown = true;
            } elseif ($unknown) {
                if ($part instanceof CounterReference) {
                    if (in_array($part->style, [CounterStyle::LowerRoman, CounterStyle::LowerAlpha], true)
                        || $part->style instanceof CounterSymbols) {
                        return true;
                    }
                    $unknown = false;
                    continue;
                }
                if (min($part['widths']) !== max($part['widths'])) {
                    return true;
                }
                $unknown = !$part['leading'] && $this->context(null, $part['suffix']) === null;
            }
        }

        return false;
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

        return function (int $pages) use ($runs, $incomplete): array {
            [$width, $length, $spaces] = $this->append($runs, ['pages' => $pages], [0, 0, 0, false, '']);

            return [max(0, $width), $length, $spaces, $incomplete];
        };
    }

    private function bind(array $values): array
    {
        // Ordinary counter values on this sheet are independent of the total page count.
        $runs = $parts = $titles = [];
        for ($i = 0; $i < count($this->parts); ++$i) {
            $part = $this->parts[$i];
            $variable = false;
            if (is_string($part)) {
                // Expanding the same title for each reference would duplicate its fragments.
                $title = $this->titles[$part];
                $variable = $title->dependsOnPageCount();
                $part = $titles[spl_object_id($title)] ??= self::run($title->bind($values), $variable);
            } elseif ($part instanceof CounterReference) {
                $variable = $part->name === 'pages';
                if (!$variable) {
                    $text = $part->format($values);
                    if ($text === '') {
                        continue;
                    }
                    $part = $this->fragment($text, $this->limit, null);
                }
            }
            if ($variable) {
                if ($parts !== []) {
                    $runs[] = self::run($parts);
                    $parts = [];
                }
                $runs[] = $this->variableRun($i, $part);
            } else {
                $parts[] = $part;
            }
        }
        if ($parts !== []) {
            $runs[] = self::run($parts);
        }

        return $runs;
    }

    private function variableRun(int &$i, CounterReference|Closure $part): CounterReference|Closure
    {
        $reference = $this->parts[$i];
        $separator = $this->parts[$i + 1] ?? null;
        $stride = is_array($separator) ? 2 : 1;
        $count = 1;
        while (isset($this->parts[$i + $stride])) {
            $next = $this->parts[$i + $stride];
            $same = $reference instanceof CounterReference
                ? $next instanceof CounterReference && $next->name === 'pages' && $next->style === $reference->style
                : $next === $reference;
            if (!$same || ($stride === 2 && ($this->parts[$i + $stride + 1] ?? null) !== $separator)) {
                break;
            }
            $i += $stride;
            ++$count;
        }
        if ($count === 1) {
            return $part;
        }
        $i += $stride - 1;

        // The last character of one page counter can determine whether the next starts a word.
        $run = self::run($stride === 1 ? [$part] : [$part, $separator], true);
        $runs = [];
        while ($count > 1) {
            if ($count % 2 === 1) {
                $runs[] = $run;
            }
            $run = self::run([$run, $run], true);
            $count = intdiv($count, 2);
        }

        return $runs === [] ? $run : self::run([...$runs, $run], true);
    }

    private static function run(array $parts, bool $variable = false): Closure
    {
        return static function (self $label, array $state, int $pages) use ($parts, $variable): array {
            static $cache = [];
            static $last = null;
            // Running titles can depend on the page count, which is constant across the sheet.
            if ($variable && $last !== $pages) {
                $cache = [];
                $last = $pages;
            }
            [$width, $length, $spaces, $space, $before] = $state;
            // The page count can affect the next word's capitalization and whether the first space is needed.
            $prefix = $length > 0 ? 1 : 0;
            $key = serialize([$prefix, $space, $before]);
            if (!isset($cache[$key])) {
                try {
                    $cache[$key] = $label->append($parts, ['pages' => $pages], [0, $prefix, 0, $space, $before]);
                } catch (InvalidArgumentException $error) {
                    $cache[$key] = $error->getMessage();
                }
            }
            if (is_string($cache[$key])) {
                throw new InvalidArgumentException($cache[$key]);
            }
            [$advance, $size, $extra, $space, $before] = $cache[$key];
            $width += $advance;
            $length += $size - $prefix;
            if ($width > $label->widthPx * 1000 || $length > $label->limit) {
                throw new InvalidArgumentException(MarginLayout::WIDTH_ERROR);
            }

            return [$width, $length, $spaces + $extra, $space, $before];
        };
    }

    private function append(iterable $parts, array $counters, array $state): array
    {
        [$width, $length, $spaces, $space, $before] = $state;
        $letter = 1000 * $this->breaker->letterSpacingPx;
        foreach ($parts as $part) {
            if ($part instanceof Closure) {
                [$width, $length, $spaces, $space, $before] = $part($this,
                    [$width, $length, $spaces, $space, $before], $counters['pages'] ?? 1);
                continue;
            }
            if ($part === null) {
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
            $context = $this->transform === TextTransform::Capitalize ? $before : '';
            $width += $context === null ? min($part['widths'])
                : ($part['widths'][$context] ?? throw new InvalidArgumentException(MarginLayout::WIDTH_ERROR));
            $length += $part['length'];
            $spaces += $part['spaces'];
            if ($width > $this->widthPx * 1000 || $length > $this->limit) {
                throw new InvalidArgumentException(MarginLayout::WIDTH_ERROR);
            }
            if ($this->transform === TextTransform::Capitalize) {
                $before = $this->context($before, $part['suffix']);
            }
        }

        return [$width, $length, $spaces, $space, $before];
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
