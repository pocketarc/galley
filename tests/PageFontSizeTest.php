<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageFontSizeTest extends PaginationTestCase
{
    public function testMixedSizesAndBaselinesOnOneSheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/page-font-size-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertEquals([new Paper(288, 140, 0, 48, 40, 24, 40)], $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(6, substr_count($bytes, '/Type /Pagination'));
        foreach ([
            ['15.00', '30.00 53.25', 'Order 17'],
            ['18.00', '30.00 82.50', 'Orders'],
            ['7.50', '105.75 85.125000', '1'],
            ['9.00', '164.40 84.00', 'Paid'],
            ['9.00', '153.60 1.50', 'Page 1'],
            ['12.00', '11.40 24.00', 'B'],
            ['6.00', '13.20 63.00', 'A'],
        ] as [$size, $position, $text]) {
            self::assertStringContainsString("/F1 {$size} Tf 1 0 0 1 {$position} Tm <".bin2hex($text).'> Tj', $bytes);
        }
    }

    #[TestWith(['normal', 20, 15])]
    #[TestWith(['1.5', 24, 18])]
    #[TestWith(['150%', 30, 30])]
    #[TestWith(['1.5em', 30, 30])]
    #[TestWith(['30px', 30, 30])]
    public function testRootLineHeightInheritance(string $height, int $pageHeight, int $labelHeight): void
    {
        $html = '<style>html {font-size:20px;line-height:'.$height.'}'
            .'@page {font-size:80%;margin:1lh 1rlh; @top-left {content:"A"}'
            .'@top-right {content:"B";font-size:75%}}</style>X';
        $flow = Flow::read($html, new Paper());
        self::assertSame($pageHeight, $flow->paper->marginTopPx);
        self::assertSame($height === 'normal' ? 25 : 30, $flow->paper->marginLeftPx);
        $boxes = $flow->marginsFor('', 0)['boxes'];
        self::assertSame([16, 12], array_column($boxes, 'font-size'));
        self::assertSame([$pageHeight, $labelHeight], array_column($boxes, 'line-height'));
    }

    #[TestWith(['2em', '1em', 32, 32])]
    #[TestWith(['2rem', '1rem', 40, 20])]
    #[TestWith(['2ic', '1ic', 32, 32])]
    #[TestWith(['2ric', '1ric', 40, 20])]
    #[TestWith(['2ch', '2ch', 16, 16])]
    #[TestWith(['2rch', '2rch', 24, 24])]
    #[TestWith(['1lh', '1lh', 24, 24])]
    #[TestWith(['1rlh', '1rlh', 30, 30])]
    #[TestWith(['150%', '125%', 24, 30])]
    #[TestWith(['125%', '1ex', 20, 9])]
    #[TestWith(['125%', '25rex', 20, 213])]
    #[TestWith(['125%', '25rcap', 20, 281])]
    public function testPageAndRootBasesInAMarginBox(string $size, string $height, int $expectedSize, int $expectedHeight): void
    {
        $html = '<style>html {font-size:20px; line-height:30px}'
            .'@page {font-family:Times; font-size:16px; line-height:24px;'
            .'@top-right {content:"A"; font-size:'.$size.'; line-height:'.$height.'}}</style>X';
        $box = Flow::read($html, new Paper())->marginsFor('', 0)['boxes']['top-right'];
        self::assertSame($expectedSize, $box['font-size']);
        self::assertSame($expectedHeight, $box['line-height']);
    }

    public function testEachFontSizeUsesTheParentsFaceBeforeTheFamilyChange(): void
    {
        $html = '<style>html {font-size:20px} @page {font-size:5ch; font-family:Times;'
            .'@top-left {content:"A";font-family:Helvetica; font-size:2ch; line-height:25cap}}</style>X';
        $box = Flow::read($html, new Paper())->marginsFor('', 0)['boxes']['top-left'];
        self::assertSame(60, $box['font-size']);
        self::assertSame(1077, $box['line-height']);
    }

    public function testFontAndLineHeightChangesCanAlterGeometryWithoutChangingTheSizeRule(): void
    {
        $html = '<style>html {font-size:20px;line-height:30px} @page {size:10em 10lh; margin:1rem 1rlh;'
            .'font-size:80%; line-height:1.5; @top-right {content:"A";font-size:50%}}'
            .'@page :left {font-size:12px} @page :first {line-height:2}'
            .'@page Orders {line-height:1lh} p {break-before:page}</style>X<p>A</p>';
        $flow = Flow::read($html, new Paper());
        self::assertTrue($flow->needsSectionPlan());
        self::assertEquals(new Paper(160, 320, 0, 20, 30, 20, 30), $flow->paper);
        self::assertEquals(new Paper(120, 180, 0, 20, 30, 20, 30), $flow->paperFor('', 1));
        self::assertEquals(new Paper(160, 240, 0, 20, 30, 20, 30), $flow->paperFor('', 2));
        self::assertEquals(new Paper(120, 300, 0, 20, 30, 20, 30), $flow->paperFor('Orders', 1));
        self::assertSame(9, $flow->marginsFor('', 1)['boxes']['top-right']['line-height']);
        self::assertSame(30, $flow->marginsFor('Orders', 1)['boxes']['top-right']['line-height']);
    }

    public function testOneLabelCanResetTheLineHeightAfterAFontSizeOverride(): void
    {
        $html = '<style>html {line-height:42px} @page {font-size:12px;line-height:150%;'
            .'@bottom-right {content:"A";font-size:20px;line-height:normal !important}}'
            .'@page :first {@bottom-right {font-size:50%;line-height:2}}</style>X';
        $flow = Flow::read($html, new Paper());
        self::assertSame(8, $flow->marginsFor('', 0)['boxes']['bottom-right']['line-height']);
        self::assertSame(25, $flow->marginsFor('', 1)['boxes']['bottom-right']['line-height']);
    }

    public function testMixedWidthsAreComparedBeforeRounding(): void
    {
        $html = '<style>@page {margin:30px 0 0; @top-left {content:"A";font-size:11px}'
            .'@top-center {content:"B";font-size:10px} @top-right {content:"C";font-size:8px}}</style>X';
        self::assertCount(1, Pdf::html($html, new Paper(20, 60, 0))->papers);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, new Paper(19, 60, 0));
    }

    public function testSideLabelsShareHeightInProportionToTheirLineHeights(): void
    {
        $html = '<style>@page {margin:0 20px; @left-top {content:"A";line-height:10px;vertical-align:bottom}'
            .'@left-bottom {content:"B";line-height:30px;vertical-align:top}}</style>X';
        $pdf = Pdf::html($html, new Paper(120, 80, 0))->output();
        self::assertStringContainsString('1 0 0 1 3.90 45.75 Tm <41>', $pdf);
        self::assertStringContainsString('1 0 0 1 3.90 30.75 Tm <42>', $pdf);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, new Paper(120, 39, 0));
    }

    #[TestWith(['font-size:5vw', '', 20, 25])]
    #[TestWith(['line-height:12vh', '', 16, 24])]
    #[TestWith(['font-size:10vh', 'line-height:6vi', 20, 24])]
    #[TestWith(['', 'font:4vw/10vh Helvetica', 16, 20])]
    #[TestWith(['', 'font-size:5cqi;line-height:12dvb', 20, 24])]
    #[TestWith(['font:5vw/12vh Courier', 'font:inherit', 20, 24])]
    #[TestWith(['font:5vw/12vh Courier', 'font:initial', 16, 20])]
    #[TestWith(['font-size:5vw', 'font-size:calc(50% + 1vh);line-height:calc(1lh + 1vw)', 12, 29])]
    #[TestWith(['font:bold calc(1vw + 1em)/calc(100% + 2vh) Times', 'line-height:max(1lh, 5vh)', 20, 24])]
    #[TestWith(['font:5vw/12vh Courier', 'font:calc(1rem + 1vw)/calc(1rlh + 1vh) Times', 20, 22])]
    public function testPageAndMarginBoxFontsUseTheFullDefaultPaperSizeForViewportUnits(string $page, string $label, int $size, int $height): void
    {
        $html = '<style>@page {size:300px; margin:50px;'.$page.';@top-left {content:"A";'.$label.'}}</style>X';
        $flow = Flow::read($html, new Paper(400, 200, 20));
        $box = $flow->marginsFor('', 0)['boxes']['top-left'];
        self::assertSame([$size, $height], [$box['font-size'], $box['line-height']]);
    }

    #[TestWith(['12vh', 24, 24])]
    #[TestWith(['calc(100% + 1vw)', 24, 24])]
    #[TestWith(['1.5', 30, 18])]
    #[TestWith(['calc(3 / 2)', 30, 18])]
    #[TestWith(['normal', 25, 15])]
    public function testPageLabelsInheritLineHeightAsAComputedLengthOrAUnitlessMultiplier(string $height, int $page, int $label): void
    {
        $html = '<style>@page {size:300px; margin:1lh; font:5vw/'.$height.' Courier;'
            .'@top-left {content:"A";font-size:3vw}@bottom-left {content:"B"}}</style>X';
        $flow = Flow::read($html, new Paper(400, 200, 20));
        self::assertSame($page, $flow->paper->marginTopPx);
        $boxes = $flow->marginsFor('', 0)['boxes'];
        self::assertSame([12, 20], array_column($boxes, 'font-size'));
        self::assertSame([$label, $page], array_column($boxes, 'line-height'));
    }

    public function testFontRelativePageDimensionsUseThePageFontForEachSelector(): void
    {
        $html = '<style>@page {font:5vw/12vh Courier; size:15em 10lh; margin:1lh 1em;'
            .'@top-left {content:"A";font-size:50%}}'
            .'@page:first {line-height:15vh}@page:left {font-size:4vw}'
            .'@page Notes {font-size:6vw} p+p {break-before:page}</style><p>A</p><p>B</p><p>C</p>';
        $input = new Paper(400, 200, 20);
        $flow = Flow::read($html, $input);
        $expected = [
            new Paper(300, 300, 0, 30, 20, 30, 20),
            new Paper(240, 240, 0, 24, 16, 24, 16),
            new Paper(300, 240, 0, 24, 20, 24, 20),
        ];
        self::assertEquals($expected, Pdf::html($html, $input)->papers);
        self::assertEquals(new Paper(360, 240, 0, 24, 24, 24, 24), $flow->paperFor('Notes', 1));
        foreach ([10, 8, 10] as $index => $size) {
            self::assertSame($size, $flow->marginsFor('', $index)['boxes']['top-left']['font-size']);
        }
    }

    #[TestWith(['5vw', '12vh', '3vw', '10vh'])]
    #[TestWith(['max(5vi, 1em)', 'calc(100% + 1vw)', 'calc(50% + 1vh)', 'min(1lh, 5vw)'])]
    #[TestWith(['5cqmax', '12vmin', 'clamp(8px, 3dvi, 18px)', '5lvw'])]
    public function testViewportUnitsAndEquivalentFixedFontLengthsProduceIdenticalPdfs(string $size, string $height, string $box, string $line): void
    {
        $render = static function (string $size, string $height, string $box, string $line): string {
            $html = '<style>html {--page:bold '.$size.'/'.$height.' Courier;--label:'.$box.'}'
                .'@page {font:var(--page);size:15em 10lh;margin:2lh 2em;'
                .'@top-left {content:"A";font:italic var(--label)/'.$line.' Times;padding:0.5lh}'
                .'@bottom-right {content:counter(page)}}'
                .'@page:left {size:400px 300px} p+p {break-before:page}</style><p>A</p><p>B</p>';

            return Pdf::html($html, new Paper(400, 200, 20))->output();
        };
        self::assertSame($render('20px', '24px', '12px', '20px'), $render($size, $height, $box, $line));
    }

    #[TestWith(['font-size:1vw'])]
    #[TestWith(['font:5vh/1vw Times'])]
    #[TestWith(['line-height:calc(1vh - 2px)'])]
    #[TestWith(['font-size:calc(5vh - 11px)'])]
    #[TestWith(['@top-left {content:"A";font-size:1vw}'])]
    #[TestWith(['@top-left {content:"A";line-height:calc(1vw + 10px)}'])]
    #[TestWith(['@top-left {content:"A";font:0vi/10vh Courier}'])]
    public function testPageAndMarginBoxFontLengthsMustBePositiveWholePixels(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {margin:40px;'.$css.'}</style>X', new Paper(401, 200, 20));
    }

    #[TestWith(['html {font:5vw/12vh Courier}'])]
    #[TestWith(['body {font:16px/12vh Courier}'])]
    #[TestWith(['p {--s:5vw; font-size:var(--s)}'])]
    #[TestWith(['p {line-height:calc(1em + 2vh)}'])]
    public function testViewportUnitsAreInvalidForFontSizeAndLineHeightOnHtmlElements(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$rule.'</style><p>A</p>', new Paper(400, 200, 20));
    }

    #[TestWith(['font-size:0'])]
    #[TestWith(['font-size:0%'])]
    #[TestWith(['font-size:12'])]
    #[TestWith(['font-size:0.7em'])]
    #[TestWith(['font-size:19201px'])]
    #[TestWith(['line-height:0'])]
    #[TestWith(['line-height:1.2'])]
    #[TestWith(['line-height:1number'])]
    #[TestWith(['line-height:normal normal'])]
    #[TestWith(['@top-left {content:"A";font-size:0.7em}'])]
    #[TestWith(['@top-left {content:"A";font-size:12px;line-height:1.2}'])]
    #[TestWith(['@bottom-right {content:"A";font-size:40px}'])]
    public function testUnsupportedPageAndLabelMetricsFail(string $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {margin:30px;'.$declaration.'}</style>X');
    }
}
