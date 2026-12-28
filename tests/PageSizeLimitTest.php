<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthSum;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageSizeLimitTest extends TestCase
{
    #[TestWith(['width', 'auto', 4])]
    #[TestWith(['height', 'auto', 4])]
    #[TestWith(['min-width', 'auto', 11])]
    #[TestWith(['min-height', 'auto', 11])]
    #[TestWith(['max-width', 'none', 4])]
    #[TestWith(['max-height', 'none', 4])]
    public function testUpstreamParsingExamples(string $name, string $keyword, int $invalid): void
    {
        $font = ComputedFont::root([], Font::Courier);
        $expected = [$keyword => null, '0.5em' => 8, '10%' => 20, 'calc(10% - 0.5em)' => 12];
        if ($name !== 'width' && $name !== 'height') {
            $expected['0'] = 0;
        }
        foreach (['valid' => 10, 'invalid' => $invalid] as $kind => $count) {
            $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-sizing/parsing/'.$name.'-'.$kind.'.html');
            self::assertIsString($html);
            preg_match_all('/^test_'.$kind.'_value\("([^"]+)", "([^"]+)"/m', $html, $cases, PREG_SET_ORDER);
            self::assertCount($count, $cases);
            foreach ($cases as [, $property, $value]) {
                self::assertSame($name, $property);
                $css = $property.':'.$value;
                if ($kind === 'valid' && array_key_exists($value, $expected)) {
                    [[$key, $length]] = Declarations::parse($css, page: true);
                    self::assertSame($name, $key);
                    self::assertSame($expected[$value], match (true) {
                        $length instanceof Length => $length->resolve(percentOf: 200),
                        $length instanceof LengthSum => $length->pixels($font, $font, 200, null),
                        default => $length,
                    }, $css);
                    unset($expected[$value]);
                    continue;
                }
                try {
                    Declarations::parse($css, page: true);
                    self::fail($css);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString($css, $error->getMessage());
                }
            }
        }
        self::assertSame([], $expected);
    }

    #[TestWith(['80%', '80%', 635, 898])]
    #[TestWith(['160mm', '210mm', 605, 794])]
    #[TestWith(['calc(160 * 1mm)', 'calc(210 * 1mm)', 605, 794])]
    public function testGalleyCentersPageBoxesSizedInPercentagesOrMetricUnitsInBothA4Orientations(
        string $width, string $height, int $x, int $y,
    ): void {
        $render = static fn (string $w, string $h) => Pdf::html(
            '<style>@page{size:A4;width:'.$w.';height:'.$h.';margin:auto}'
            .'@page Report{size:A4 landscape;inline-size:'.$h.';block-size:'.$w.'}'
            .'p{background:yellow}p+p{page:Report}</style><p>A</p><p>B</p>',
        );
        $pdf = $render($width, $height);
        self::assertSame([$x, $y], array_column($pdf->papers, 'printableWidthPx'));
        self::assertSame([$y, $x], array_column($pdf->papers, 'printableHeightPx'));
        self::assertSame([595.275591, 841.889764], array_column($pdf->papers, 'widthPt'));
        self::assertSame([841.889764, 595.275591], array_column($pdf->papers, 'heightPt'));
        self::assertSame($render($x.'px', $y.'px')->output(), $pdf->output());
    }

    #[TestWith(['max-inline-size:25%;max-height:80%', 198, 898])]
    #[TestWith(['width:20%;min-width:25%;height:100px;min-block-size:80%', 198, 898])]
    #[TestWith(['max-width:10%;min-width:25%;max-block-size:50%;min-height:80%', 198, 898])]
    #[TestWith(['max-width:52.5mm;min-height:10mm;max-block-size:calc(100% - 59.4mm)', 198, 898])]
    public function testGalleyCalculatesPageBoxSizeLimitsFromExactSheetDimensions(string $rule, int $width, int $height): void
    {
        $paper = Pdf::html('<style>@page{size:A4;margin:auto;'.$rule.'}</style>X')->paper;
        self::assertSame([$width, $height], [$paper->printableWidthPx, $paper->printableHeightPx]);
    }

    public function testGalleyUsesSheetDimensionsForPercentagesAndInputDimensionsForViewportUnits(): void
    {
        $input = Pdf::html('<style>@page{size:199.75px 200.25px;margin:0}</style>X')->paper;
        $css = '@page{size:landscape;margin:auto;width:calc(10% + 10vw + .5px);height:calc(10% + 10vw + .5px)}';
        $paper = Pdf::html('<style>'.$css.'</style>X', $input)->paper;
        self::assertSame([41, 40], [$paper->printableWidthPx, $paper->printableHeightPx]);
        self::assertSame([150.1875, 149.8125], [$paper->widthPt, $paper->heightPt]);
    }

    public function testGalleyRoundsInheritedPageDimensionsAfterResolvingPercentages(): void
    {
        $css = 'html{width:50%;font-size:20px}'
            .'@page{size:203px 150px;margin:auto;width:inherit}';
        $paper = Pdf::html('<style>'.$css.'</style>X')->paper;
        self::assertSame([102, 51, 50], [$paper->printableWidthPx, $paper->marginLeftPx, $paper->marginRightPx]);

        $css = 'html{font-size:20px;max-width:calc(50% + 1em)}'
            .'@page{size:203px 150px;margin:auto;max-width:inherit;font-size:10px}';
        self::assertSame(122, Pdf::html('<style>'.$css.'</style>X')->paper->printableWidthPx);
    }

    public function testGalleyUsesTheFinalPixelCountOnlyForTheResizedPdfSheetAxis(): void
    {
        $pdf = Pdf::html('<style>@page{size:A4;margin:0;max-width:25%}</style>X');
        self::assertSame([198, 1123], [$pdf->paper->widthPx, $pdf->paper->heightPx]);
        self::assertStringContainsString('/MediaBox [0 0 148.50 841.889764]', $pdf->output());
    }

    #[TestWith(['content-box', 198, 898])]
    #[TestWith(['border-box', 174, 874])]
    public function testGalleyIncludesBordersAndPaddingInFractionalBorderBoxDimensions(string $sizing, int $width, int $height): void
    {
        $css = '@page{size:A4;width:25%;height:80%;padding:10px;border:2px solid;margin:auto;box-sizing:'.$sizing.'}';
        $paper = Pdf::html('<style>'.$css.'</style>X')->paper;
        self::assertSame([$width, $height], [$paper->printableWidthPx, $paper->printableHeightPx]);
    }

    #[TestWith(['max-width:50.1%;height:10px;min-height:50.1%', 100, 50])]
    #[TestWith(['min-block-size:50%;max-height:0.25%', 200, 50])]
    #[TestWith(['min-height:20vh', 200, 211])]
    #[TestWith(['max-block-size:calc(1vh + 20px)', 200, 31])]
    #[TestWith(['width:.1px;min-width:80px', 80, 100])]
    #[TestWith(['width:5.125em;height:2.525lh', 82, 51])]
    public function testGalleyRoundsFractionalWidthsAndSizeLimitsOnSmallSheets(string $rule, int $width, int $height): void
    {
        $paper = Pdf::html('<style>@page{size:200px 100px;margin:auto;'.$rule.'}</style>X')->paper;
        self::assertSame([$width, $height], [$paper->printableWidthPx, $paper->printableHeightPx]);
    }

    #[TestWith(['100.499999999999999px', 100])]
    #[TestWith(['calc(100px + .5px)', 101])]
    #[TestWith(['calc(50% + .499999999999999px)', 100])]
    #[TestWith(['min(100.5px, 51%)', 101])]
    public function testGalleyRoundsPageBoxDimensionsOnceAtTheHalfPixelBoundary(string $width, int $expected): void
    {
        $paper = Pdf::html('<style>@page{size:200px;margin:auto;width:'.$width.'}</style>X')->paper;
        self::assertSame($expected, $paper->printableWidthPx);
    }

    #[TestWith(['margin:10%', 'width:80%;height:80%'])]
    #[TestWith(['margin:10%;padding:5%', 'width:70%;height:70%'])]
    #[TestWith(['margin:10%;padding:5%;border:1px solid', 'width:calc(70% - 2px);height:calc(70% - 2px)'])]
    #[TestWith(['margin:10%;padding:5%;border:1px solid;box-sizing:border-box', 'width:80%;height:80%'])]
    #[TestWith(['margin:29.7mm 21mm', 'width:168mm;height:237.6mm'])]
    #[TestWith(['margin:5% 15% 10% 5%', 'width:80%;height:85%'])]
    public function testKeepsSheetSizeWhenBoxAndFixedMarginsFitExactly(string $edges, string $dimensions): void
    {
        $html = '<style>@page{size:A4;'.$edges.'}body{background:yellow}</style>A';
        $explicit = str_replace('size:A4;', 'size:A4;'.$dimensions.';', $html);
        $pdf = Pdf::html($explicit);
        self::assertSame([595.275591, 841.889764], [$pdf->paper->widthPt, $pdf->paper->heightPt]);
        self::assertSame(Pdf::html($html)->output(), $pdf->output());
    }

    #[TestWith(['79%', 785])]
    #[TestWith(['81%', 801])]
    public function testResizesSheetWhenSpecifiedWidthDiffersFromSpaceBetweenMargins(string $width, int $pixels): void
    {
        $paper = Pdf::html('<style>@page{size:A4;margin:10%;width:'.$width.'}</style>X')->paper;
        self::assertSame([$pixels, $pixels * Paper::POINTS_PER_PX, 841.889764],
            [$paper->widthPx, $paper->widthPt, $paper->heightPt]);
    }

    #[TestWith(['width:90%;max-width:80%'])]
    #[TestWith(['width:20%;min-width:80%'])]
    #[TestWith(['max-inline-size:80%'])]
    public function testKeepsSheetSizeWhenSizeLimitMatchesSpaceBetweenMargins(string $rule): void
    {
        $paper = Pdf::html('<style>@page{size:A4;margin:10%;'.$rule.'}</style>X')->paper;
        self::assertSame([794, 636, 595.275591], [$paper->widthPx, $paper->printableWidthPx, $paper->widthPt]);
    }

    public function testCalculatedWidthsUseThePageFontBeforeSharingSpace(): void
    {
        $html = '<style>@page {size:400px 200px; margin:20px auto; width:calc(80% - 2em); font-size:20px}'
            .'@page :first {font-size:30px} @page :left {max-inline-size:calc(50% + 2em)}</style>X';
        $flow = Flow::read($html, new Paper());
        foreach ([[260, 70], [240, 80], [280, 60]] as $index => [$width, $margin]) {
            $paper = $flow->paperFor('', $index);
            self::assertSame([$width, $margin, $margin],
                [$paper->printableWidthPx, $paper->marginLeftPx, $paper->marginRightPx]);
        }
    }

    public function testConflictingLimitsMoveTheFourthLineOntoTheSecondSheet(): void
    {
        $source = file_get_contents(__DIR__.'/../proof/fixtures/page-size-limits-print.html');
        self::assertIsString($source);
        $pdf = Pdf::html($source);
        self::assertCount(2, $pdf->papers);
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $streams);
        foreach ([[220, 132, 'A B C 1/2', '69.00'], [160, 108, 'D E2/2', '46.50']] as $i => [$width, $height, $text, $x]) {
            $paper = $pdf->papers[$i];
            self::assertSame([$width, $height, $width - 40, $height - 60],
                [$paper->widthPx, $paper->heightPx, $paper->printableWidthPx, $paper->printableHeightPx]);
            $stream = $streams[1][$i];
            preg_match_all('/<([0-9a-f]+)> Tj/', $stream, $lines);
            self::assertSame($text, hex2bin(implode('', $lines[1])));
            self::assertStringContainsString($x.' 6.75 Tm <'.bin2hex(($i + 1).'/2').'> Tj', $stream);
        }
    }

    #[TestWith(['width:calc(75% - 2em); max-inline-size:calc(50% + 24px)', 224, 160])]
    #[TestWith(['inline-size:calc(5% - 2rem); min-width:calc(40% + 2px)', 162, 160])]
    #[TestWith(['min-width:calc(60% + 1lh); max-width:calc(25% + 2px)', 260, 160])]
    #[TestWith(['height:calc(80% - 1lh); max-block-size:calc(50% + 1em)', 360, 116])]
    #[TestWith(['block-size:calc(5% - 2rem); min-height:calc(40% + 2px)', 360, 82])]
    #[TestWith(['min-height:calc(60% + 1lh); max-height:calc(25% + 2px)', 360, 140])]
    #[TestWith(['max-width:300px', 300, 160])]
    #[TestWith(['max-width:95%; min-height:50%', 360, 160])]
    #[TestWith(['min-inline-size:100%; min-block-size:120%', 400, 240])]
    #[TestWith(['width:50%; max-inline-size:40%; height:60px; min-height:50%', 160, 100])]
    #[TestWith(['width:10%; min-width:0; max-width:0; min-inline-size:25%', 100, 160])]
    #[TestWith(['max-height:0; min-block-size:48px; max-block-size:32px', 360, 48])]
    #[TestWith(['min-width:500px; max-height:40px; min-inline-size:AUTO; max-block-size:NONE', 360, 160])]
    #[TestWith(['min-width:400px !important; min-inline-size:auto; max-width:20px !important', 400, 160])]
    public function testLimitsApplyToBothAutoAndExplicitDimensions(string $css, int $width, int $height): void
    {
        $paper = Pdf::html('<style>@page {size:400px 200px; margin:20px;'.$css.'}</style>X')->paper;
        self::assertSame([$width, $height, $width + 40, $height + 40],
            [$paper->printableWidthPx, $paper->printableHeightPx, $paper->widthPx, $paper->heightPx]);
    }

    public function testPercentagesUseTheStartingDimensionsAfterOrientation(): void
    {
        $html = '<style>@page {size:landscape; margin:10%; padding:5%; border:2px solid;'
            .'max-width:50%; min-height:80%; page-orientation:rotate-right}</style>X';
        $paper = Pdf::html($html, new Paper(200, 400))->paper;
        self::assertSame([62, 32, 200, 160], [$paper->printableLeftPx, $paper->printableTopPx,
            $paper->printableWidthPx, $paper->printableHeightPx]);
        self::assertSame([324, 224, 224, 324],
            [$paper->widthPx, $paper->heightPx, $paper->displayWidthPx, $paper->displayHeightPx]);
    }

    public function testLimitsFollowThePageFontNameAndSide(): void
    {
        $css = '@page {font:16px/20px Courier; max-width:10em; max-height:3lh}'
            .'@page :first {font:24px/30px Courier} @page :left {font:20px/24px Courier}'
            .'@page Note {max-width:100px} @page Note:left {min-height:90px}';
        $flow = Flow::read('<style>'.$css.'</style>X', new Paper());
        foreach ([['', 0, 240, 90], ['', 1, 200, 72], ['', 2, 160, 60],
            ['Note', 2, 100, 60], ['Note', 3, 100, 90], ['', 3, 200, 72]] as [$name, $index, $width, $height]) {
            $paper = $flow->paperFor($name, $index);
            self::assertSame([$width, $height], [$paper->printableWidthPx, $paper->printableHeightPx]);
        }
    }

    public function testForcedBreaksAllowDifferentWidthLimitsOnFacingPages(): void
    {
        $pdf = Pdf::html('<style>@page {size:240px 160px; margin:20px} @page :left {max-inline-size:100px}'
            .'p + p {break-before:page}</style><p>A</p><p>B</p><p>C</p>');
        self::assertSame([200, 100, 200], array_map(static fn (Paper $paper) => $paper->printableWidthPx, $pdf->papers));
    }

    #[TestWith(['max-width:0'])]
    #[TestWith(['max-height:0'])]
    #[TestWith(['min-inline-size:19200px'])]
    #[TestWith(['min-block-size:50%; max-height:19200.01px'])]
    #[TestWith(['min-height:2000vh'])]
    #[TestWith(['max-inline-size:auto'])]
    public function testLimitsMustUseSupportedLengthsAndLeaveRoomOnTheSheet(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {size:400px 200px; margin:20px;'.$rule.'}</style>X');
    }
}
