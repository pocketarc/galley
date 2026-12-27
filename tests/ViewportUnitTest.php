<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthCalculation;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class ViewportUnitTest extends TestCase
{
    public function testAllUpstreamWidthUnitsUseThePrintableAxes(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-values/viewport-units-parsing.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('/const prefixes = (\[.*?\]);/', $html, $prefixes));
        self::assertSame(1, preg_match('/const suffixes = (\[.*?\]);/', $html, $suffixes));
        $variants = json_decode($prefixes[1], true, flags: JSON_THROW_ON_ERROR);
        $units = json_decode($suffixes[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['', 's', 'l', 'd'], $variants);
        self::assertSame(['vw', 'vh', 'vi', 'vb', 'vmin', 'vmax'], $units);

        $portrait = new Paper(300, 240, 0, 20, 110, 20, 90);
        $landscape = new Paper(260, 180, 0, 30, 20, 50, 40);
        foreach ($variants as $prefix) {
            foreach ($units as $unit) {
                $value = '1'.$prefix.$unit;
                [[$property, $length]] = Declarations::parse('width:'.$value);
                self::assertSame('width', $property);
                self::assertInstanceOf(Length::class, $length);
                self::assertSame(in_array($unit, ['vw', 'vi', 'vmin'], true) ? 1 : 2, $length->resolve(paper: $portrait), $value);
                self::assertSame(in_array($unit, ['vh', 'vb', 'vmin'], true) ? 1 : 2, $length->resolve(paper: $landscape), $value);
                self::assertSame(3, $length->resolve(paper: new Paper(300, 300, 0)), $value);
                self::assertNull(Length::parse($value), $value);
                $escaped = '1'.$prefix.'\76 '.substr($unit, 1);
                self::assertSame(Pdf::html('<p style="padding-left:'.$value.'">X</p>', $portrait)->output(),
                    Pdf::html('<p style="padding-left:'.$escaped.'">X</p>', $portrait)->output(), $value);
            }
        }
    }

    #[TestWith(['cqw', 'svw'])]
    #[TestWith(['cqi', 'svi'])]
    #[TestWith(['cqh', 'svh'])]
    #[TestWith(['cqb', 'svb'])]
    #[TestWith(['cqmin', 'svmin'])]
    #[TestWith(['cqmax', 'svmax'])]
    public function testContainerUnitsFallBackToTheFirstPrintableArea(string $unit, string $viewport): void
    {
        $value = Length::parse('12.5'.strtoupper($unit), viewport: true);
        self::assertInstanceOf(Length::class, $value);
        self::assertTrue($value->usesViewport());
        self::assertNull(Length::parse('1'.$unit));
        $expected = Length::parse('12.5'.$viewport, viewport: true);
        self::assertInstanceOf(Length::class, $expected);
        $papers = [
            new Paper(240, 360, 16, paddingLeftPx: 8, borderBottomPx: 8),
            new Paper(480, 256, 32),
            new Paper(120, 120, 20),
        ];
        foreach ($papers as $paper) {
            self::assertSame($expected->resolve(paper: $paper), $value->resolve(paper: $paper));
        }
        $css = 'calc(10px + 2px * sign(1'.$unit.' - 1'.$viewport.'))';
        [[$property, $length]] = Declarations::parse('width:'.$css);
        self::assertSame('width', $property);
        self::assertInstanceOf(LengthCalculation::class, $length);
        self::assertFalse($length->usesViewport());
        self::assertSame(10, $length->fontPixels(16, Font::Courier, 20, null));
    }

    public function testUpstreamContainerLengthsWithMatchingPrintableDimensions(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-conditional/container-queries/container-units-basic.html');
        self::assertIsString($html);
        preg_match_all("/assert_unit_equals\\(child, '([^']+)', '(\\d+px)'\\);/", $html, $cases, PREG_SET_ORDER);
        self::assertCount(12, $cases);
        // Keep the printable area's dimensions aligned with the Web Platform Tests because Galley has no size containers.
        $paper = new Paper(340, 440, 20);
        $render = static fn (string $padding) => Pdf::html('<p style="padding:'.$padding.'">A</p>', $paper)->output();
        foreach ($cases as [, $value, $expected]) {
            self::assertSame($render($expected), $render($value), $value);
        }
    }

    public function testContainerUnitsUseTheViewportInsideANarrowColumn(): void
    {
        $html = '<style>section {width:120px} p {height:10cqb; background:navy; width:50cqw}'
            .'p + p {width:50%}</style><section><p></p><p></p></section>';
        [$page] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(240, 140, 20))));
        self::assertEquals([
            new Rectangle('000080', 20, 20, 100, 10),
            new Rectangle('000080', 20, 30, 60, 10),
        ], $page);
    }

    #[TestWith(['<p style="width:1cqw">X</p>'])]
    #[TestWith(['<p style="width:1scqw">X</p>'])]
    #[TestWith(['<p style="width:1cq">X</p>'])]
    #[TestWith(['<p style="padding:10cqminimum">X</p>'])]
    #[TestWith(['<p style="font-size:10cqi">X</p>'])]
    #[TestWith(['<p style="line-height:calc(1cqb + 20px)">X</p>'])]
    #[TestWith(['<p style="container-type:inline-size">X</p>'])]
    #[TestWith(['<style>@page {size:100cqmax}</style>'])]
    #[TestWith(['<style>@page {margin:10cqmin}</style>'])]
    #[TestWith(['<style>@media (width:100cqw) {p {color:navy}}</style>'])]
    public function testContainerUnitsFollowViewportRestrictions(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, new Paper(251, 151, 20));
    }

    public function testUpstreamComputedHeightsInA200By100PrintableArea(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-values/viewport-units-compute.html');
        self::assertIsString($html);
        preg_match_all("/test_computed_value\\('([^']+)', '(\\d+)px'\\);/", $html, $cases, PREG_SET_ORDER);
        self::assertCount(34, $cases);

        $paper = new Paper(240, 140, 20);
        $font = ComputedFont::root([], Font::Courier);
        $plain = $calculated = 0;
        foreach ($cases as [, $value, $pixels]) {
            [[$property, $length]] = Declarations::parse('height:'.$value);
            self::assertSame('height', $property);
            if ($length instanceof LengthCalculation) {
                self::assertSame($pixels.'px', $length->pixels($font, $font, $paper->printableHeightPx, $paper).'px', $value);
                ++$calculated;
                continue;
            }
            self::assertInstanceOf(Length::class, $length);
            self::assertSame(intval($pixels), $length->resolve(paper: $paper), $value);
            ++$plain;
        }
        self::assertSame(28, $plain);
        self::assertSame(6, $calculated);
    }

    public function testUpstreamBorderFitsExactlyOnOneSheet(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-values/viewport-units-001-print.html';
        $html = file_get_contents($path);
        self::assertIsString($html);
        $paper = new Paper(480, 288, 48);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, $paper, Font::TimesRoman)));
        self::assertCount(1, $pages);
        self::assertCount(5, $pages[0]);
        self::assertEquals([
            new Rectangle('000000', 48, 48, 384, 1),
            new Rectangle('000000', 48, 239, 384, 1),
            new Rectangle('000000', 48, 49, 1, 190),
            new Rectangle('000000', 431, 49, 1, 190),
        ], array_slice($pages[0], 0, 4));
        $sentence = 'I should not overflow to the next page.';
        self::assertSame([$sentence], array_column($pages[0], 'text'));
        $pdf = Pdf::html($html, $paper, Font::TimesRoman);
        self::assertEquals([$paper], $pdf->papers);
        self::assertSame(1, substr_count($pdf->output(), '<'.bin2hex($sentence).'> Tj'));
    }

    public function testChangingSheetOrientationKeepsTheFirstPrintableDimensions(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/viewport-sides-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertEquals([new Paper(260, 160, 30), new Paper(200, 340, 20)], Pdf::html($html)->papers);
        self::assertCount(2, $pages);
        foreach ([30, 20] as $index => $margin) {
            $page = $pages[$index];
            self::assertEquals(new Rectangle('000080', $margin + 20, $margin, 114, 2), $page[0]);
            self::assertEquals(new Rectangle('000080', $margin + 20, $margin + 47, 114, 2), $page[1]);
            self::assertEquals(new Rectangle('eeeeff', $margin + 22, $margin + 2, 110, 45), $page[4]);
            self::assertSame([$index === 0 ? 'Books' : 'Paper'], array_column($page, 'text'));
            self::assertSame($margin + 32, $page[5]->leftPx);
            self::assertSame($margin + 21, $page[5]->baselinePx);
        }
    }

    public function testFirstVisiblePageSetsWidthLimitsInsideANarrowerParent(): void
    {
        $html = '<style>@page {size:1px} @page Ticket {size:300px 240px; margin:20px 100px}'
            .'section {page:Ticket; width:90px} p {background:green; width:100%; max-width:80Vmin; height:30sVB}'
            .'p + p {width:10px; min-width:25DVmax}</style><article hidden>Draft</article>'
            .'<section><p>One</p><p>Two</p></section>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(1, $pages);
        self::assertEquals(new Rectangle('008000', 100, 20, 80, 60), $pages[0][0]);
        self::assertEquals(new Rectangle('008000', 100, 80, 50, 60), $pages[0][2]);
    }

    public function testFractionalUnitsStayExactAcrossChangesToThePrintableArea(): void
    {
        $length = Length::parse('12.5dvmin', viewport: true);
        self::assertNotNull($length);
        self::assertSame(20, $length->resolve(paper: new Paper(320, 200, 20)));
        self::assertSame(24, $length->resolve(paper: new Paper(232, 360, 20)));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        $length->resolve(paper: new Paper(233, 360, 20));
    }

    #[TestWith(['vmin'])]
    #[TestWith(['dvmax'])]
    #[TestWith(['svi'])]
    #[TestWith(['lvb'])]
    public function testViewportResolutionRequiresAPaper(string $unit): void
    {
        $length = Length::parse('10'.$unit, viewport: true);
        self::assertNotNull($length);
        $this->expectException(InvalidArgumentException::class);
        $length->resolve();
    }

    #[TestWith(['<p style="width:1vmin">X</p>'])]
    #[TestWith(['<p style="padding-top:0.00001svmax">X</p>'])]
    #[TestWith(['<p style="height:20001dvb">X</p>'])]
    #[TestWith(['<p style="width:10sdvw">X</p>'])]
    #[TestWith(['<p style="width:10dvminimum">X</p>'])]
    #[TestWith(['<p style="width:10v">X</p>'])]
    #[TestWith(['<p style="width:10sv">X</p>'])]
    #[TestWith(['<style>html {font-size:10vi}</style>'])]
    #[TestWith(['<style>@page {size:100dvmax}</style>'])]
    #[TestWith(['<style>@page {margin:10svh}</style>'])]
    #[TestWith(['<style>@media (width:100lvw) {p {color:navy}}</style>'])]
    public function testInvalidUnitsContextsAndNonIntegralLengthsFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, new Paper(251, 151, 20));
    }
}
