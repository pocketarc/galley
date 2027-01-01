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

final readonly class DeferredLabel
{
    public function __construct(
        private LineBreaker $breaker,
        private TextTransform $transform,
        private ?string $language,
    ) {}

    public function narrowest(iterable $fragments, int $completedPages, int $limit): ?string
    {
        $parts = $styles = [];
        $remaining = $limit;
        foreach ($fragments as $part) {
            if ($part instanceof CounterReference) {
                $styles[] = $part->style;
            } elseif (is_string($part)) {
                if ($part === '') {
                    continue;
                }
                $remaining -= MarginContent::minimumCharacters($part);
                if ($remaining < 0) {
                    return null;
                }
            }
            $parts[] = $part;
        }

        $best = $error = null;
        $width = PHP_INT_MAX >> 2;
        foreach ($this->counts($styles, max(1, $completedPages)) as $count) {
            $label = MarginContent::join($parts, $limit, $count);
            if ($label === null) {
                continue;
            }
            try {
                $display = $this->display(...$label);
            } catch (InvalidArgumentException $exception) {
                $error = $exception;
                continue;
            }
            if ($display === '') {
                return '';
            }
            $advance = $this->breaker->advanceIfFits($display, $width);
            if ($advance !== null) {
                $best = $display;
                $width = $advance;
            }
        }
        if ($best === null && $error !== null) {
            throw $error;
        }

        return $best;
    }

    private function counts(array $styles, int $minimum): iterable
    {
        $roman = $alpha = false;
        $period = null;
        $last = PdfWriter::MAX_PAGES;
        foreach ($styles as $style) {
            if ($style instanceof CounterSymbols) {
                $cycle = $style->period();
                if ($cycle === null || ($period !== null && $period !== $cycle)) {
                    yield from self::range($minimum, $last);
                    return;
                }
                $period = $cycle;
            } elseif ($style === CounterStyle::UpperRoman || $style === CounterStyle::LowerRoman) {
                $roman = true;
            } elseif ($style === CounterStyle::UpperAlpha || $style === CounterStyle::LowerAlpha) {
                $alpha = true;
            }
        }

        if (!$roman && !$alpha) {
            yield from self::range($minimum, min($last, $minimum + ($period ?? 1) - 1));
            return;
        }
        $dutch = $this->transform === TextTransform::Capitalize && Language::isDutch($this->language);
        if ($period !== null || $alpha || $dutch) {
            if ($period === null && !$roman && !$dutch && $minimum === 1) {
                $last = 26;
            }
            yield from self::range($minimum, $last);
            return;
        }

        // Larger page counts can have narrower Roman numerals. Counts above 3999 use decimal digits.
        yield $minimum;
        if ($minimum < 4000) {
            // After the first differing decimal digit, each remaining nonzero digit adds to the Roman numeral.
            for ($place = 1; $place <= 1000; $place *= 10) {
                $next = (intdiv($minimum, $place) + 1) * $place;
                $end = min(4000, (intdiv($minimum, 10 * $place) + 1) * 10 * $place);
                for ($number = $next; $number < $end; $number += $place) {
                    yield $number;
                }
            }
            yield 4000;
        }
    }

    private static function range(int $first, int $last): iterable
    {
        for ($number = $first; $number <= $last; ++$number) {
            yield $number;
        }
    }

    private function display(string $text, array $gaps): string
    {
        if ($gaps === [] || $this->transform !== TextTransform::Capitalize) {
            return new TextRun($text, $this->transform, Color::BLACK)->display('', $this->language);
        }

        // The missing string may determine whether the next letter starts a word.
        $offset = array_shift($gaps);
        $display = new TextRun(substr($text, 0, $offset), $this->transform, Color::BLACK)->display('', $this->language);
        $gaps[] = strlen($text);
        foreach ($gaps as $end) {
            $run = new TextRun(substr($text, $offset, $end - $offset), $this->transform, Color::BLACK);
            $offset = $end;
            $part = $run->display('a', $this->language);
            try {
                $initial = $run->display('', $this->language);
            } catch (InvalidArgumentException) {
                $display .= $part;
                continue;
            }
            $width = $this->breaker->advanceIfFits($part, PHP_INT_MAX >> 2);
            $display .= $this->breaker->advanceIfFits($initial, $width) === null ? $part : $initial;
        }

        return $display;
    }
}
