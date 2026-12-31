<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use PocketArc\Galley\Css\CounterStyle;
use PocketArc\Galley\Css\CounterSymbols;
use PocketArc\Galley\Css\MarginContent;

final class PdfPageLabels
{
    private array $ranges = [];
    private ?string $previousFormat = null;
    private ?int $previousNumber = null;
    private bool $needed = false;

    public function add(int $index, int $number, array $boxes): void
    {
        $style = self::style($boxes);
        [$format, $start] = self::format($style, $number);
        $continues = $format === $this->previousFormat && ($start === null || $start - 1 === $this->previousNumber);
        $this->previousFormat = $format;
        $this->previousNumber = $start;
        if ($continues) {
            return;
        }

        $this->needed = $index > 0 || ($style !== null && ($format !== '/S /D' || $start !== 1));
        $this->ranges[$index] = [$format, $start];
    }

    public function ranges(int $pageCount, int $capacity): array
    {
        if (!$this->needed) {
            return [];
        }

        $split = count($this->ranges) > $capacity;
        $pairs = [];
        foreach ($this->ranges as $index => [$format, $start]) {
            $pairs[$index] = self::pair($index, $format, $start);
            $next = $index + 1;
            // PDFKit shows the sheet number when the page index is outside a leaf's key range.
            if ($split && count($pairs) % $capacity === 0 && $next < $pageCount && !isset($this->ranges[$next])) {
                $pairs[$next] = self::pair($next, $format, $start === null ? null : $start + 1);
            }
        }
        if ($split) {
            $pairs[$pageCount - 1] ??= self::pair($pageCount - 1, $this->previousFormat, $this->previousNumber);
        }

        return $pairs;
    }

    private static function pair(int $index, string $format, ?int $start): string
    {
        $offset = $start === null || $start === 1 ? '' : " /St {$start}";

        return "{$index} << {$format}{$offset} >>";
    }

    private static function style(array $boxes): CounterStyle|CounterSymbols|null
    {
        $style = null;
        foreach ($boxes as $box) {
            foreach ($box['content']->pageStyles() as $candidate) {
                // PDF allows only one label per page, even when the margins show the same counter in different styles.
                if ($style !== null && $style !== $candidate
                    && !CounterSymbols::fromStyle($style)->matches(CounterSymbols::fromStyle($candidate))) {
                    return CounterStyle::Decimal;
                }
                if ($style === null || $candidate instanceof CounterStyle) {
                    $style = $candidate;
                }
            }
        }

        return $style;
    }

    private static function format(CounterStyle|CounterSymbols|null $style, int $number): array
    {
        if ($style === null) {
            return ['/P ()', null];
        }
        // PDF page labels have no built-in numbering style for custom symbols.
        if ($style instanceof CounterSymbols) {
            return ['/P <'.bin2hex(MarginContent::normalize($style->format($number))).'>', null];
        }
        // After Z, PDF page labels repeat letters (AA, BB) while CSS letter counters use base 26 (AA, AB).
        $letters = $style === CounterStyle::UpperAlpha || $style === CounterStyle::LowerAlpha;
        if ($number < 1 || $number > 2147483647 || ($letters && $number > 26)) {
            // PDF numbering ranges must start at a positive integer. Other labels rely on the prefix alone.
            return ['/P <'.bin2hex($style->format($number)).'>', null];
        }

        $format = match ($style) {
            CounterStyle::Decimal => '/S /D',
            CounterStyle::LeadingZero => $number < 10 ? '/S /D /P (0)' : '/S /D',
            CounterStyle::LowerRoman => $number <= 3999 ? '/S /r' : '/S /D',
            CounterStyle::UpperRoman => $number <= 3999 ? '/S /R' : '/S /D',
            CounterStyle::LowerAlpha => '/S /a',
            CounterStyle::UpperAlpha => '/S /A',
        };

        return [$format, $number];
    }
}
