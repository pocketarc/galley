<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthComparison;
use PocketArc\Galley\Css\LengthScale;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class NumberComparisonTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-values/';

    public function testChildrenInheritTheChosenMultiplierForLinesAndTabs(): void
    {
        $path = __DIR__.'/../proof/fixtures/number-comparisons-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $flow = Flow::read($html, new Paper());
        self::assertSame(24, $flow->marginsFor('', 0)['boxes']['top-left']['line-height']);
        [$lines] = iterator_to_array(TextLayout::pages($flow));
        self::assertSame([51, 81, 100, 115], array_column($lines, 'baselinePx'));
        self::assertEquals([[1 => 6], [1 => 6], [1 => 3], [1 => 3]], array_column($lines, 'tabAdjustments'));
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['minmax-number', 14, 4])]
    #[TestWith(['clamp-integer', 6, 6])]
    public function testUpstreamNumericComparisons(string $file, int $total, int $supported): void
    {
        $html = file_get_contents(self::WPT.$file.'-computed.html');
        self::assertIsString($html);
        preg_match_all("/^test_(?:math_used|computed_value)\\((?:'z-index', )?'([^']+)', '([^']+)'/m", $html, $cases, PREG_SET_ORDER);
        self::assertCount($total, $cases);
        $matched = 0;
        foreach ($cases as [, $value, $expected]) {
            $size = LengthComparison::lengthOrNumber($value, viewport: false, percentage: true);
            if (str_starts_with($value, 'calc(')) {
                self::assertNull($size, $value);
                continue;
            }
            self::assertInstanceOf(Length::class, $size);
            self::assertTrue($size->isNumber());
            $reference = Length::parse($expected, unitless: true);
            self::assertInstanceOf(Length::class, $reference);
            self::assertSame($reference->resolve(20), $size->resolve(20), $value);
            self::assertSame($reference->tabInterval(12000), $size->tabInterval(12000), $value);
            ++$matched;
        }
        self::assertSame($supported, $matched);
    }

    #[TestWith(['minmax-number', 48])]
    #[TestWith(['clamp-integer', 14])]
    public function testInvalidNumericComparisons(string $file, int $total): void
    {
        $html = file_get_contents(self::WPT.$file.'-invalid.html');
        self::assertIsString($html);
        preg_match_all("/^test_invalid_(?:number|value)\\((?:'z-index', )?'([^']+)'/m", $html, $cases);
        self::assertCount($total, $cases[1]);
        foreach ($cases[1] as $value) {
            $result = LengthComparison::lengthOrNumber(strtolower($value), viewport: true, percentage: false);
            if (in_array($value, ['min(0px)', 'max(0px)'], true)) {
                self::assertNotNull($result);
                self::assertNotInstanceOf(Length::class, $result);
            } else {
                self::assertNull($result, $value);
            }
        }
    }

    #[TestWith(['min(1.5, 1.500000000000000001)'])]
    #[TestWith(['max(1.499999999999999999, 3 / 2)'])]
    #[TestWith(['clamp(1.5, 3, 1)'])]
    #[TestWith(['max(1 / 3, 3 / 2, 2 / 3)'])]
    #[TestWith(['min(calc(1 + 1 / 2), max(2, 3))'])]
    #[TestWith(['calc(clamp(none, 1.5, none))'])]
    public function testOnlyTheChosenFractionMustGiveWholePixels(string $value): void
    {
        $flow = Flow::read('<html style="font:16px/'.$value.' Courier">A', new Paper());
        self::assertSame(24, $flow->lineHeightPx);
    }

    #[TestWith(['max(1.5, 1.500000000000000001)'])]
    #[TestWith(['min(1.499999999999999999, 3 / 2)'])]
    public function testOneDigitCanChangeTheWinningFraction(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html('<p style="line-height:'.$value.'">A</p>');
    }

    public function testNumericComparisonLimits(): void
    {
        $terms = str_repeat('1,', 31);
        $open = str_repeat('max(', 32);
        $close = str_repeat(')', 32);
        foreach (['min('.$terms.'2)', $open.'1'.$close] as $value) {
            self::assertInstanceOf(Length::class, LengthComparison::lengthOrNumber($value, false, true));
        }
        foreach (['min('.$terms.'2 / 3)', 'min('.$open.'1'.$close.')', 'min(1, 1 / 0)', 'min(1, max(1, 1em))'] as $value) {
            self::assertNull(LengthComparison::lengthOrNumber($value, false, true));
        }
        self::assertNull(LengthComparison::parse('min(1, 2)', viewport: true));
    }

    public function testFractionsWithLargeDenominators(): void
    {
        $a = new LengthScale(PHP_INT_MAX - 1, PHP_INT_MAX);
        $b = new LengthScale(PHP_INT_MAX - 2, PHP_INT_MAX - 1);
        self::assertSame(1, $a->compare($b));
        self::assertSame(-1, $b->compare($a));
        self::assertSame(0, $a->compare($a));
        self::assertSame(0, (new LengthScale(10, 6))->compare(new LengthScale(5, 3)));
    }

    public function testNumberComparisonsKeepTheSignUntilTheLastStep(): void
    {
        $negative = new LengthScale(5, 3, -1);
        $larger = new LengthScale(3, 2, -1);
        self::assertSame(-1, $negative->compare($larger));
        self::assertSame($negative, LengthScale::choose('min', [new LengthScale(0), $negative, $larger]));
        self::assertSame($larger, LengthScale::choose('clamp', [$negative, new LengthScale(1), $larger]));
    }
}
