<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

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
    private array $titles = [];
    private array $parts = [];
    private array $styles = [];
    private ?array $fixed = null;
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
            if ($part instanceof CounterReference) {
                if ($part->name === 'pages') {
                    $this->styles[] = $part->style;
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

    public function withTitles(array $titles): self
    {
        $label = clone $this;
        $label->titles = $titles;
        $label->fixed = null;
        $label->lastCounters = [];
        $label->counterNames = $this->ownCounterNames;
        foreach ($titles as $title) {
            $label->counterNames += $title->counterNames;
        }

        return $label;
    }

    private function fragments(): iterable
    {
        foreach ($this->parts as $part) {
            if (is_string($part)) {
                yield from $this->titles[$part]->parts;
            } else {
                yield $part;
            }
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
        foreach ($labels as $label) {
            foreach ($label->pageStyles() as $style) {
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
        $stable = !$this->dependsOnPageCount();
        if ($stable) {
            $values = array_intersect_key($counters, $this->counterNames);
            if ($this->fixed !== null && $this->lastCounters === $values) {
                return $this->fixed;
            }
        }
        $counters['pages'] = $pages;
        $width = $length = $spaces = 0;
        $space = false;
        $before = '';
        $letter = 1000 * $this->breaker->letterSpacingPx;
        foreach ($this->fragments() as $part) {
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

        $incomplete = $this->incomplete || array_any($this->titles, static fn (self $title) => $title->incomplete);
        $result = [max(0, $width), $length, $spaces, $incomplete];
        if ($stable) {
            $this->lastCounters = $values;
            $this->fixed = $result;
        }

        return $result;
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
