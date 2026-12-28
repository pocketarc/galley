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
use PocketArc\Galley\Layout\MarginLayout;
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

                $pixels = in_array($unit, ['vw', 'vi', 'vmax'], true) ? 4 : 2;
                $flow = Flow::read('<style>@page {size:300px; margin:'.$value.';'
                    .'@top-left {content:""; width:'.$escaped.'}}</style>A', new Paper(400, 200, 20));
                self::assertSame($pixels, $flow->paper->marginPx, $value);
                self::assertSame($pixels, $flow->marginsFor('', 0)['boxes']['top-left']['width'], $value);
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
            $render = static fn (string $suffix) => Pdf::html('<style>@page {size:100'.$suffix.'; margin:0}</style>A', $paper);
            self::assertEquals($render($viewport)->papers, $render($unit)->papers);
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
    #[TestWith(['<style>@media (width:100scqw) {p {color:navy}}</style>'])]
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
    #[TestWith(['<style>@media (width:100llvw) {p {color:navy}}</style>'])]
    public function testInvalidUnitsContextsAndNonIntegralLengthsFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, new Paper(251, 151, 20));
    }

    #[TestWith(['page-size-015', 720, 576, 0, 0])]
    #[TestWith(['page-size-016', 720, 672, 0, 96])]
    #[TestWith(['page-size-017', 576, 480, 48, 48])]
    #[TestWith(['margin-boxes/dimensions-015', 720, 768, 0, 192])]
    public function testPageViewportUnitsAreRelativeToTheFullDefaultPaperSize(
        string $name, int $width, int $height, int $margin, int $top,
    ): void {
        $path = __DIR__.'/../proof/wpt/css/css-page/'.$name.'-print.tentative.html';
        $html = file_get_contents($path);
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        self::assertEquals([new Paper($width, $height, $margin, marginTopPx: $top)], $pdf->papers);
        if ($name === 'margin-boxes/dimensions-015') {
            self::assertStringContainsString('7.50 468.00 72.00 108.00 re f', $pdf->output());
            self::assertStringContainsString('7.50 316.50 72.00 108.00 re f', $pdf->output());
        }
    }

    public function testViewportUnitsOnHtmlElementsAreRelativeToTheFirstSheetsPrintableArea(): void
    {
        $paper = new Paper(480, 288, 48);
        $html = '<style>@page {size:200vh 100vw; margin:10vw}'
            .'p {width:100vw; height:50vh; background:navy}</style><p>A</p>';
        [$page] = iterator_to_array(TextLayout::pages(Flow::read($html, $paper)));
        self::assertEquals(new Rectangle('000080', 48, 48, 480, 192), $page[0]);
        self::assertEquals([new Paper(576, 480, 48)], Pdf::html($html, $paper)->papers);
    }

    public function testNamedPagesShareOneViewport(): void
    {
        $paper = new Paper(400, 200, 20, paddingLeftPx: 10, borderRightPx: 2);
        $html = '<style>@page {margin:10vh; padding:0; border:none; @top-left {content:"";width:20vw}}'
            .'@page Cover {size:75vw 100vh} @page Note {size:100vw 150vh}'
            .'p {page:Cover; background:navy; width:50vw; height:25vh} p + p {page:Note}</style><p>A</p><p>B</p>';
        $flow = Flow::read($html, $paper);
        self::assertEquals([new Paper(300, 200, 20), new Paper(400, 300, 20)], Pdf::html($html, $paper)->papers);
        $pages = iterator_to_array(TextLayout::pages($flow));
        foreach (['Cover', 'Note'] as $index => $name) {
            self::assertSame(80, $flow->marginsFor($name, $index)['boxes']['top-left']['width']);
            self::assertEquals(new Rectangle('000080', 20, 20, 130, 40), $pages[$index][0]);
        }
    }

    public function testMarginBoxesInheritLengthsFromThePage(): void
    {
        $css = '@page {size:300px; margin:40px; font-size:20px; padding-left:calc(1em + 1vw);'
            .'border:1vh solid navy; outline:1vw solid; outline-offset:calc(1vh + 1em);'
            .'@top-left {content:"A"; font-size:10px; padding-left:inherit;'
            .'border:inherit; outline:inherit; outline-offset:inherit}}';
        $flow = Flow::read('<style>'.$css.'</style>A', new Paper(400, 200, 20));
        $box = $flow->marginsFor('', 0)['boxes']['top-left'];
        self::assertSame(24, $flow->paper->paddingLeftPx);
        self::assertSame(24, $box['padding'][3]->pixels(200));
        self::assertSame([2, 2, 2, 2], $box['border-width']);
        self::assertSame(['000000', 4, 22, 'solid'], $box['outline']);
    }

    public function testGalleyPreserves14MetricPaperSizesWithViewportUnits(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/page-size-011-print.html');
        self::assertIsString($html);
        $papers = Pdf::html($html)->papers;
        self::assertCount(14, $papers);
        foreach ($papers as $paper) {
            $fixed = Pdf::html('X', $paper);
            foreach (['100vw 100vh', '100dvi 100svb', '100cqw 100cqh', 'calc(25vw * 4) calc(50vh + 50vh)'] as $size) {
                $pdf = Pdf::html('<style>@page {size:'.$size.'}</style>X', $paper);
                self::assertEquals($fixed->paper, $pdf->paper, $size);
                self::assertSame($fixed->output(), $pdf->output(), $size);
            }
        }
    }

    #[TestWith(['100vmin 100vmax', '199.75px 200.25px', '1vw', '2.0025px'])]
    #[TestWith(['100cqmax 100cqmin', '200.25px 199.75px', '2svb', '3.995px'])]
    #[TestWith(['calc(50vw + 50vh) 100vi', '200px 200.25px', 'calc(1vmax - 1vmin)', '.005px'])]
    #[TestWith(['max(100vi, 200px) min(200px, 100vb)', '200.25px 199.75px', '1dvh', '1.9975px'])]
    #[TestWith(['calc(100vw - 1em) calc(100vh + 1lh)', '184.25px 219.75px', '1cqmin', '1.9975px'])]
    public function testGalleyUsesFractionalInputDimensionsForPageSizeAndBleed(
        string $size, string $fixedSize, string $bleed, string $fixedBleed,
    ): void {
        $paper = Pdf::html('<style>@page {size:200.25px 199.75px;margin:10px}</style>X')->paper;
        $render = static fn (string $dimensions, string $extension) => Pdf::html(
            '<style>@page {size:'.$dimensions.';bleed:'.$extension.';background:navy}</style>X', $paper,
        );
        $expected = $render($fixedSize, $fixedBleed);
        $actual = $render($size, $bleed);
        self::assertEquals($expected->paper, $actual->paper);
        self::assertSame($expected->output(), $actual->output());
    }

    public function testGalleyRoundsPageMarginsAndPaddingAfterResolvingViewportUnits(): void
    {
        $paper = Pdf::html('<style>@page {size:200.25px 199.75px;margin:0}</style>X')->paper;
        $css = '@page {size:240px;margin:calc(10vw + .48px) 0;padding:0 calc(10vh + .51px)}';
        $sheet = Pdf::html('<style>'.$css.'</style>X', $paper)->paper;
        self::assertEquals(new Paper(240, 240, 0, marginTopPx: 21, marginBottomPx: 21,
            paddingRightPx: 20, paddingLeftPx: 20), $sheet);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {margin:calc(100vh - 200px)}</style>X', $paper);
    }

    public function testGalleyUsesWholePixelsForLayoutAndPageLabels(): void
    {
        $paper = Pdf::html('<style>@page {size:200.25px 199.75px;margin:0}</style>X')->paper;
        $style = '@page {size:100vw 100vh;margin:10%;@top-left {content:"A";font:5vw/10vh Courier}}'
            .'p {width:100vw;height:50vh;background:navy}';
        $fixed = '@page {size:200.25px 199.75px;margin:20px;@top-left {content:"A";font:10px/20px Courier}}'
            .'p {width:160px;height:80px;background:navy}';
        $render = static fn (string $css) => Pdf::html('<style>'.$css.'</style><p>X</p>', $paper)->output();
        self::assertSame($render($fixed), $render($style));
    }

    public function testGalleyUsesExactInputDimensionsForNamedSheetsAfterTheFirstPage(): void
    {
        // Both sheets round to the same pixel dimensions for layout, but the PDF must preserve each sheet's original size.
        $paper = Pdf::html('<style>@page {size:200.25px 199.75px;margin:0}</style>X')->paper;
        $html = '<style>@page {size:200.1px 200.2px}@page Notes {--w:100vw;size:100vh var(--w)}'
            .'p + p {page:Notes}</style><p>A</p><p>B</p>';
        $fixed = str_replace('100vh var(--w)', '199.75px 200.25px', $html);
        self::assertSame(Pdf::html($fixed, $paper)->output(), Pdf::html($html, $paper)->output());
    }

    public function testPageLengthsRetainFractionalValuesUntilLayout(): void
    {
        $css = '@page {size:50vw calc(50vh + 1px); margin:0 10vw; padding:10vh; bleed:calc(1vw / 2)}';
        $sheet = Pdf::html('<style>'.$css.'</style>A', new Paper(405, 205, 10))->paper;
        self::assertSame([203, 104, 41, 21], [$sheet->widthPx, $sheet->heightPx, $sheet->marginRightPx, $sheet->paddingTopPx]);
        self::assertSame([151.875, 77.625, 1.51875], [$sheet->widthPt, $sheet->heightPt, $sheet->bleedPt]);
    }

    #[TestWith(['size:calc(3vw + 10%)'])]
    #[TestWith(['size:0vw'])]
    #[TestWith(['size:calc(1vh - 2vh)'])]
    #[TestWith(['size:20000vmax'])]
    #[TestWith(['margin:calc(0px - .01vw)'])]
    #[TestWith(['margin:50vh'])]
    #[TestWith(['padding:1vvh'])]
    #[TestWith(['width:1vw'])]
    #[TestWith(['@top-left {content:"A"; min-width:1vw}'])]
    #[TestWith(['@top-left {content:"A"; padding:1vh}'])]
    public function testGalleyRejectsInvalidPageLengths(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {'.$rule.'}</style>A', new Paper(251, 150, 20));
    }

    #[TestWith(['size:calc(1em + 1vw) 10dvh; margin:0', 'size:20px 20px; margin:0'])]
    #[TestWith(['size:max(1vw, 2in); margin:0', 'size:192px; margin:0'])]
    #[TestWith(['size:calc(0vw + 20px) calc(1dvh + 20px); margin:0', 'size:20px 22px; margin:0'])]
    #[TestWith(['size:100cqmax; margin:10cqmin', 'size:400px; margin:20px'])]
    #[TestWith(['size:100dvmax; margin:10svh', 'size:400px; margin:20px'])]
    #[TestWith(['size:300px; width:calc(100% - 1vw)', 'size:300px; width:296px'])]
    #[TestWith(['inline-size:50lvw; block-size:50svb', 'width:200px; height:100px'])]
    #[TestWith(['min-inline-size:100vw; max-block-size:40vh', 'min-width:400px; max-height:80px'])]
    #[TestWith(['width:min(20vw, 100px); min-height:100vh', 'width:80px; min-height:200px'])]
    #[TestWith(['margin:calc(1vw + 2px); padding-inline:1vw', 'margin:6px; padding-inline:4px'])]
    #[TestWith(['margin:calc(10% + 1vh); padding:min(1vh, 1em)', 'margin:22px 42px; padding:2px'])]
    #[TestWith(['--a:10vw; margin:var(--a); padding:calc(1vh + 2px)', 'margin:40px; padding:4px'])]
    #[TestWith(['size:100vh 100vw; margin:5vmin 5vmax', 'size:200px 400px; margin:10px 20px'])]
    #[TestWith(['size:300px; margin:10% auto; width:50vw', 'size:300px; margin:30px 50px; width:200px'])]
    #[TestWith(['width:min(90vw, 100%); max-width:70vw', 'width:280px'])]
    #[TestWith(['width:80vw; min-height:20vh; max-height:30vh', 'width:320px; height:60px'])]
    #[TestWith(['padding:calc(10% - 1vw); margin:1vw', 'padding:16px 36px; margin:4px'])]
    #[TestWith(['bleed:2vw', 'bleed:8px'])]
    #[TestWith(['bleed:-1vh', 'bleed:-2px'])]
    public function testPageViewportUnitsMatchEquivalentFixedLengths(string $css, string $reference): void
    {
        $render = static fn (string $rule) => Pdf::html('<style>@page {'.$rule.'}</style>A', new Paper(400, 200, 20));
        $actual = $render($css);
        $expected = $render($reference);
        self::assertEquals($expected->papers, $actual->papers);
        self::assertSame($expected->output(), $actual->output());
    }

    #[TestWith(['border:1vw solid', 'border:4px solid'])]
    #[TestWith(['border:solid; border-width:0 1vh', 'border:solid; border-width:0 2px'])]
    #[TestWith(['border-block-end:1vi solid', 'border-bottom:4px solid'])]
    #[TestWith(['border-left:min(1vw, 10px) solid', 'border-left:4px solid'])]
    #[TestWith(['border-block:calc(1vi + 2px) solid', 'border-block:6px solid'])]
    #[TestWith(['border:solid clamp(4px, 1vh, 6px)', 'border:solid 4px'])]
    #[TestWith(['border:solid; border-inline-width:calc(2px + 1vh)', 'border:solid; border-inline-width:4px'])]
    #[TestWith(['outline:1vw solid; outline-offset:min(1vw, 2px)', 'outline:4px solid; outline-offset:2px'])]
    #[TestWith(['outline:solid clamp(3px, .5vh, 4px)', 'outline:solid 3px'])]
    #[TestWith(['outline:solid; outline-width:calc(.2em + 1vw)', 'outline:solid 7px'])]
    #[TestWith(['outline:solid 1vh; outline-offset:calc(1vh - 2px)', 'outline:solid 2px'])]
    #[TestWith(['outline:solid; outline-offset:max(-2px, 1vw)', 'outline:solid; outline-offset:4px'])]
    public function testPageBordersAndOutlinesUseTheFullDefaultPaperSize(string $css, string $reference): void
    {
        $render = static fn (string $rule) => Pdf::html('<style>@page {size:300px; margin:60px; '.$rule.';'
            .'@top-center {content:"A";width:90px;height:24px;'.$rule.'}}</style>B', new Paper(400, 200, 20))->output();
        self::assertSame($render($reference), $render($css));
    }

    #[TestWith(['width:10vw; height:10vh', 'width:40px; height:20px'])]
    #[TestWith(['min-width:10vw; max-block-size:max(1vh, 20px)', 'min-width:40px; max-height:20px'])]
    #[TestWith(['min-block-size:calc(10px + 2vh); max-inline-size:calc(1vw + 10px)', 'min-height:14px; max-width:14px'])]
    #[TestWith(['margin-left:calc(1vw - 2px); margin-right:1vw', 'margin-left:2px; margin-right:4px'])]
    #[TestWith(['margin-inline:min(5%, 1vh); padding-block-start:1vw', 'margin-inline:2px; padding-top:4px'])]
    #[TestWith(['margin:0 -2vw; padding:max(10px, 1vw)', 'margin:0 -8px; padding:10px'])]
    #[TestWith(['padding:calc(1px + 1vw); padding-left:1vw', 'padding:5px; padding-left:4px'])]
    #[TestWith(['width:calc(50% - 2vw); height:calc(50% - 1vh)', 'width:92px; height:23px'])]
    #[TestWith(['width:150px; max-width:10vw; max-height:10vh', 'width:40px; height:20px'])]
    #[TestWith(['width:1vw; min-inline-size:20vw; min-block-size:1vw', 'width:80px; min-height:4px'])]
    #[TestWith(['--a:10vw; width:var(--a)', 'width:40px'])]
    public function testMarginBoxSpacingUsesTheFullDefaultPaperSize(string $css, string $reference): void
    {
        $render = static fn (string $rule) => Pdf::html('<style>@page {size:300px; margin:50px;'
            .'@top-center {content:""; background:navy;'.$rule.'}}</style>A', new Paper(400, 200, 20))->output();
        self::assertSame($render($reference), $render($css));
    }

    #[TestWith(['word-spacing:1vw', '', 4, 0])]
    #[TestWith(['letter-spacing:min(1vw, 1em)', '', 0, 4])]
    #[TestWith(['word-spacing:calc(5vw + 1px)', 'letter-spacing:1vh', 21, 2])]
    #[TestWith(['--a:2vw; word-spacing:var(--a)', 'letter-spacing:1dvb', 8, 2])]
    #[TestWith(['letter-spacing:calc(10% + 1cqi)', 'word-spacing:calc(2vh + 10%)', 6, 6])]
    #[TestWith(['word-spacing:10vi', 'word-spacing:1cqmin;letter-spacing:1svmax', 2, 4])]
    public function testPageLabelSpacingIsRelativeToTheFullDefaultPaperSize(string $page, string $box, int $word, int $letter): void
    {
        $html = '<style>@page {size:300px 200px; margin:50px;'.$page.';'
            .'@top-left {content:"A B";font-size:20px;'.$box.'}}</style>A';
        $label = Flow::read($html, new Paper(400, 200, 20))->marginsFor('', 0)['boxes']['top-left'];
        self::assertSame([$word, $letter], [$label['word-spacing'], $label['letter-spacing']]);
    }

    public function testEachLabelPropertyUsesTheViewportWhereItWasDeclared(): void
    {
        $html = '<style>html {--space:1vw; word-spacing:var(--space); letter-spacing:var(--space);'
            .'text-indent:5vw; text-underline-offset:1vw}'
            .'@page {size:300px 200px; margin:50px; word-spacing:var(--space);'
            .'@top-left {content:"A B";letter-spacing:inherit; text-decoration:underline 1vw}'
            .'@bottom-left {content:"A B";word-spacing:initial; letter-spacing:var(--space);'
            .'text-indent:5vw; text-decoration:underline 1vw; text-underline-offset:1vw}}</style>A';
        $flow = Flow::read($html, new Paper(400, 200, 20));
        $boxes = $flow->marginsFor('', 0)['boxes'];
        self::assertSame([4, 0], array_column($boxes, 'word-spacing'));
        self::assertSame([2, 4], array_column($boxes, 'letter-spacing'));
        self::assertSame(10, $boxes['top-left']['text-indent']->pixels(200));
        self::assertSame(20, $boxes['bottom-left']['text-indent']->pixels(200));
        $reference = '<style>html {word-spacing:2px; letter-spacing:2px; text-indent:10px; text-underline-offset:2px}'
            .'@page {size:300px 200px; margin:50px; word-spacing:4px;'
            .'@top-left {content:"A B"; text-decoration:underline 4px}'
            .'@bottom-left {content:"A B"; word-spacing:0; letter-spacing:4px;'
            .'text-indent:20px; text-decoration:underline 4px; text-underline-offset:4px}}</style>A';
        $sheet = new Paper(400, 200, 20);
        self::assertSame(Pdf::html($reference, $sheet)->output(), Pdf::html($html, $sheet)->output());
    }

    #[TestWith(['', '', 'calc(20% + 1vw)', 6])]
    #[TestWith(['text-underline-offset:1vi', 'inherit', '1vw', 4])]
    #[TestWith(['text-underline-offset:1vw', 'calc(20% + 5vi)', '1vw', 24])]
    #[TestWith(['text-underline-offset:inherit', 'unset', '1vw', 2])]
    #[TestWith(['text-underline-offset:1vh', '1vh', '1vw', 2])]
    public function testPageLabelDecorationsAreRelativeToTheDefaultPaperSize(string $page, string $box, string $root, int $offset): void
    {
        $label = $box === '' ? '' : 'text-underline-offset:'.$box;
        $html = '<style>html {text-underline-offset:'.$root.'} @page {size:300px 200px; margin:50px;'.$page.';'
            .'@top-left {font:20px/24px Courier;content:"A";text-decoration:underline navy 1vw;'.$label.'}}</style>A';
        $flow = Flow::read($html, new Paper(400, 200, 20));
        $boxes = $flow->marginsFor('', 0)['boxes'];
        [$line] = iterator_to_array((new MarginLayout(null))->lines($flow->paper, $boxes, 1, 1));
        self::assertEquals([new Rectangle('000080', 50, $line->baselinePx + $offset, 12, 4)],
            $line->decorations()['underline']);
    }

    #[TestWith(['', '', 60])]
    #[TestWith(['text-indent:5vw', '', 70])]
    #[TestWith(['text-indent:5vw', 'text-indent:inherit', 70])]
    #[TestWith(['text-indent:5vw', 'text-indent:initial', 50])]
    #[TestWith(['text-indent:2vw', 'text-indent:max(1vh, 3px)', 53])]
    #[TestWith(['text-indent:calc(1em + 1vw + 10%)', 'font-size:10px', 90])]
    #[TestWith(['', '--a:1vw;text-indent:var(--a)', 54])]
    public function testPageLabelIndentationIsRelativeToTheDefaultPaperSize(string $page, string $box, int $expected): void
    {
        $html = '<style>html {text-indent:5vw} @page {size:300px 200px; margin:50px;'.$page.';'
            .'@top-left {content:"A";width:200px;'.$box.'}}</style>B';
        $flow = Flow::read($html, new Paper(400, 200, 20));
        [$line] = iterator_to_array((new MarginLayout(null))->lines($flow->paper, $flow->marginsFor('', 0)['boxes'], 1, 1));
        self::assertEquals($expected, $line->leftPx);
    }

    public function testPageLabelLengthsStayFixedWhenTheSheetSizeChanges(): void
    {
        $html = '<style>html {letter-spacing:1vw} @page {size:400px 300px; margin:50px;'
            .'word-spacing:1vw; @top-left {content:"A B";text-indent:5vw}}'
            .'@page:first {size:300px 200px} p + p {break-before:page}</style><p>A</p><p>B</p>';
        $paper = new Paper(500, 400, 20);
        $pdf = Pdf::html($html, $paper);
        self::assertEquals([new Paper(300, 200, 50), new Paper(400, 300, 50)], $pdf->papers);
        $flow = Flow::read($html, $paper);
        foreach ($pdf->papers as $index => $sheet) {
            $boxes = $flow->marginsFor('', $index)['boxes'];
            [$line] = iterator_to_array((new MarginLayout(null))->lines($sheet, $boxes, $index + 1, 2));
            self::assertEquals([75, 5, 2], [$line->leftPx, $line->wordSpacingPx, $line->letterSpacingPx]);
        }
    }

    #[TestWith(['text-decoration:underline min(1vw, 3px)', 'text-decoration:underline 3px'])]
    #[TestWith(['text-decoration:underline calc(5vw - 2px)', 'text-decoration:underline 18px'])]
    #[TestWith(['text-decoration:underline; text-decoration-thickness:calc(1vh + 1px)', 'text-decoration:underline 3px'])]
    #[TestWith(['text-underline-offset:calc(1vh + 10%)', 'text-underline-offset:4px'])]
    #[TestWith(['word-spacing:1vi; letter-spacing:1vb', 'word-spacing:4px; letter-spacing:2px'])]
    #[TestWith(['letter-spacing:calc(1vw - 10%)', 'letter-spacing:2px'])]
    #[TestWith(['text-indent:calc(1vi + 10%)', 'text-indent:24px'])]
    #[TestWith(['text-indent:2vh', 'text-indent:4px'])]
    public function testPageLabelsMatchWithViewportUnitsAndEquivalentFixedLengths(string $rule, string $fixed): void
    {
        $render = static fn (string $css) => Pdf::html('<style>@page {size:300px 200px; margin:50px;'
            .'@top-left {content:"A B"; font:20px/24px Courier; width:200px;'
            .'text-decoration:underline;'.$css.'}}</style>B', new Paper(400, 200, 20))->output();
        self::assertSame($render($fixed), $render($rule));
    }

    #[TestWith(['text-indent:1vw'])]
    #[TestWith(['word-spacing:1vw'])]
    #[TestWith(['letter-spacing:1vw'])]
    #[TestWith(['text-underline-offset:1vw'])]
    #[TestWith(['text-decoration-thickness:1vw'])]
    public function testPageLabelsRejectFractionalLengths(string $css): void
    {
        $html = '<style>@page {size:300px; margin:50px; @top-left {content:"A B";text-decoration:underline;'.$css.'}}</style>A';
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, new Paper(401, 200, 10));
    }
}
