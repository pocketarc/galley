<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\CalculationParser;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthScale;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class DimensionRatioTest extends TestCase
{
    #[TestWith(['1in / 12pt', 6, 1])]
    #[TestWith(['2.54cm / 1in', 1, 1])]
    #[TestWith(['1mm / 3q', 4, 3])]
    #[TestWith(['(4px + 3pt) / 1pc', 1, 2])]
    #[TestWith(['1px / (1in - 70pt)', 3, 8])]
    #[TestWith(['1pt / 3px * 9', 4, 1])]
    #[TestWith(['(2 / 3 * 1em) / (4em / 3)', 1, 2])]
    #[TestWith(['min(2rem, 3rem) / max(3rem, 4rem)', 1, 2])]
    #[TestWith(['round(1.5ch, 1ch) / 5ch', 2, 5])]
    #[TestWith(['1e-18ex / .000000000000000003ex', 1, 3])]
    #[TestWith(['abs(-3rlh) / clamp(1rlh, 6rlh, 4rlh)', 3, 4])]
    #[TestWith(['10vi / 4cqw', 5, 2])]
    #[TestWith(['10svb / 20dvh', 1, 2])]
    #[TestWith(['-1khz / (250hz + 500hz)', -4, 3])]
    #[TestWith(['1s / -200ms', -5, 1])]
    #[TestWith(['-.25turn / -50grad', 2, 1])]
    #[TestWith(['2rad / (3rad * 2)', 1, 3])]
    #[TestWith(['50dpcm / 127dpi', 1, 1])]
    #[TestWith(['1x / 2dppx', 1, 2])]
    #[TestWith(['0px / -1pt', 0, 1])]
    #[TestWith(['2px / 3px * 6s / 4s', 1, 1])]
    #[TestWith(['sign(1em * (2ch / 3ch) - 1em)', -1, 1])]
    #[TestWith(['(1em + 2em) / (1em * sign(1in - 100px))', -3, 1])]
    public function testCompatibleUnitsProduceAnExactRatio(string $ratio, int $numerator, int $denominator): void
    {
        $result = CalculationParser::parse('calc('.$ratio.')', true);
        self::assertInstanceOf(LengthScale::class, $result);
        self::assertSame([$numerator, $denominator], [$result->sign * $result->numerator, $result->denominator]);
    }

    #[TestWith(['1px / 0px'])]
    #[TestWith(['1px / (1in - 96px)'])]
    #[TestWith(['(2em) / (1em + -1em)'])]
    #[TestWith(['1deg / -0turn'])]
    #[TestWith(['1dpi / min(1x, 0dpi)'])]
    #[TestWith(['1s / 0ms'])]
    #[TestWith(['1px / 1s'])]
    #[TestWith(['1 / 1px'])]
    #[TestWith(['1k / 1k'])]
    #[TestWith(['1deg / 1rad'])]
    #[TestWith(['2hz / 2s'])]
    #[TestWith(['1em / 1rem'])]
    #[TestWith(['1ch / 1px'])]
    #[TestWith(['1vw / 1vh'])]
    #[TestWith(['(1px + 1em) / 2px'])]
    #[TestWith(['2px / min(1em, 2px)'])]
    #[TestWith(['1% / 1%'])]
    #[TestWith(['0px / (1px + 0%)'])]
    #[TestWith(['2px / 1px / 1px'])]
    public function testDivisionRejectsIncompatibleOrUnknownUnits(string $ratio): void
    {
        self::assertNull(CalculationParser::parse('calc('.$ratio.')', true));
    }

    public function testCalculatedLineHeightMultiplierIsInheritedByChildren(): void
    {
        $html = '<style>html {font:20px/calc(24px / 16px) Courier} p {font-size:12px}</style><p>A<br>B</p>';
        $flow = Flow::read($html, new Paper());
        self::assertSame(30, $flow->lineHeightPx);
        [$page] = iterator_to_array(TextLayout::pages($flow));
        self::assertSame(18, $page[1]->baselinePx - $page[0]->baselinePx);
    }

    public function testRatiosPreserveAbsoluteLengthValidation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(Length::PIXEL_ERROR);
        Pdf::html('<style>@media screen {p {width:calc(1ch / 2ch * 1px)}}</style>X');
    }

    public function testBothRatioOperandsCountTowardTheLimit(): void
    {
        $terms = implode(' + ', array_fill(0, 16, '1pt / 2pt'));
        self::assertSame(8, CalculationParser::integer('calc('.$terms.')'));
        self::assertNull(CalculationParser::integer('calc('.$terms.' + 1)'));
    }

    public function testRatiosScaleLengthsAndAngles(): void
    {
        $html = '<style>html {font:oblique calc(30deg * (1s / 2s)) calc(1in / 12pt * 100) 16px Times}'
            .'p {width:calc(2em / 1em * 50px); text-indent:calc(50% * (1x / 2dppx))}</style><p>ABC</p>';
        $fixed = '<style>html {font:italic bold 16px Times} p {width:100px; text-indent:25px}</style><p>ABC</p>';
        self::assertSame(Pdf::html($fixed)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['(color: calc(1rem / 2px))'])]
    #[TestWith(['(monochrome: calc(1em / 16px - 1))'])]
    #[TestWith(['(width: calc(480px / 1em * 1rem))'])]
    #[TestWith(['(aspect-ratio: calc(5em / 16px) / calc(48px / 1rem))'])]
    public function testMediaQueryRatiosUseInitialFontMetrics(string $query): void
    {
        $html = '<style>html {font-size:20px} @media '.$query.' { @page {margin:0} }</style>X';
        self::assertEquals(new Paper(480, 288, 0), Pdf::html($html, new Paper(480, 288, 48))->paper);
    }
}
