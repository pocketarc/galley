<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageOutlineTest extends TestCase
{
    private static function streams(Pdf $pdf): array
    {
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $matches);
        self::assertCount(count($pdf->papers), $matches[1]);

        return $matches[1];
    }

    public function testUpstreamOutlineAndReferenceFrameTheSheetWithoutMovingTheSentence(): void
    {
        foreach (['' => 50, '-ref' => 0] as $suffix => $margin) {
            $path = __DIR__.'/../proof/wpt/css/css-page/page-box-010-print'.$suffix.'.html';
            $html = file_get_contents($path);
            self::assertIsString($html);
            $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
            self::assertEquals([new Paper(480, 288, $margin)], $pdf->papers);
            [$stream] = self::streams($pdf);
            self::assertSame(1, substr_count($stream, ' Tj'));
            $sentence = bin2hex('There should be a green outline.');
            self::assertStringContainsString("37.50 168.00 Tm <{$sentence}> Tj", $stream);
            self::assertSame(1, substr_count($pdf->output(), '/S /P '));
            self::assertSame($suffix === '' ? 1 : 4, substr_count($stream, "0.000000 0.501961 0.000000 rg\n"));
            preg_match_all('/^([\d. ]+) re f$/m', $stream, $rectangles);
            self::assertSame([
                [0.0, 208.5, 360.0, 7.5],
                [0.0, 0.0, 360.0, 7.5],
                [0.0, 7.5, 7.5, 201.0],
                [352.5, 7.5, 7.5, 201.0],
            ], array_map(static fn (string $rect) => array_map('floatval', explode(' ', $rect)), $rectangles[1]));
        }
    }

    #[TestWith(['width', 'valid', 7, 6])]
    #[TestWith(['width', 'invalid', 3, 0])]
    #[TestWith(['offset', 'valid', 5, 3])]
    #[TestWith(['offset', 'invalid', 5, 0])]
    public function testUpstreamWidthsAndOffsets(string $part, string $kind, int $total, int $supported): void
    {
        $name = 'outline-'.$part;
        $path = __DIR__.'/../proof/wpt/css/css-ui/parsing/'.$name.'-'.$kind.'.html';
        $html = file_get_contents($path);
        self::assertIsString($html);
        preg_match_all('/test_'.$kind.'_value\("'.$name.'", "([^"]+)"/', $html, $matches);
        self::assertCount($total, $matches[1]);

        $pixels = ['0' => 0, '1px' => 1, '2em' => 32, 'thin' => 1, 'medium' => 3, 'thick' => 5];
        $accepted = 0;
        foreach ($matches[1] as $value) {
            $css = $name.':'.$value;
            $source = '<style>@page {outline:solid; '.$css.'}</style>A';
            if ($kind === 'valid' && isset($pixels[$value])) {
                $flow = Flow::read($source, new Paper());
                $width = $part === 'width' ? $pixels[$value] : 3;
                $offset = $part === 'offset' ? $pixels[$value] : 0;
                self::assertSame($width === 0 ? null : ['000000', $width, $offset], $flow->pageOutlineFor('', 0));
                ++$accepted;
                continue;
            }
            try {
                Pdf::html($source);
                self::fail($css);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString($css, $error->getMessage());
            }
        }
        self::assertSame($supported, $accepted);
    }

    public function testNegativeOffsetOverlaysBodyContentBeforeTheMarginLabels(): void
    {
        $html = '<style>@page {size:120px 80px; margin:20px 12px 20px 8px; padding:4px;'
            .' outline:2px solid blue; outline-offset:-6px; @bottom-left {content:counter(page)}}'
            .'body {background:yellow}</style>A';
        [$stream] = self::streams(Pdf::html($html));
        self::assertStringContainsString("6.00 15.00 75.00 30.00 re f\nQ\nEMC\n/P ", $stream);
        self::assertStringContainsString("9.00 31.50 Tm <41> Tj\nET\nEMC\n/Artifact BMC\nq\n"
            ."0.000000 0.000000 1.000000 rg\n"
            ."9.000 40.500 69.000 1.500 re f\n9.000 18.000 69.000 1.500 re f\n"
            ."9.000 19.500 1.500 21.000 re f\n76.500 19.500 1.500 21.000 re f\nQ\nEMC\n"
            ."/Artifact << /Type /Pagination >> BDC\nBT\n", $stream);
        self::assertStringContainsString('6.00 4.50 Tm <31> Tj', $stream);
    }

    public function testEachEdgeClipsToTheActualSheetAfterSizing(): void
    {
        $html = '<style>@page {size:200px; width:94px; height:59px; margin:12px 0 9px 6px;'
            .' outline:5px solid red; outline-offset:+8px}</style>A';
        $pdf = Pdf::html($html);
        self::assertEquals([new Paper(100, 80, 0, 12, 0, 9, 6)], $pdf->papers);
        [$stream] = self::streams($pdf);
        self::assertSame(2, substr_count($stream, ' re f'));
        self::assertStringContainsString("0.000 57.000 75.000 3.000 re f\n0.000 0.000 75.000 0.750 re f", $stream);
    }

    #[TestWith(['101px 81px', '-24px', '30.750 28.125 14.250 4.500'])]
    #[TestWith(['81px 101px', '-24px', '28.125 30.750 4.500 14.250'])]
    #[TestWith(['101px 81px', '-100px', '35.625 28.125 4.500 4.500'])]
    public function testInsetStopsAtTheCenterOfEachAxis(string $size, string $offset, string $rect): void
    {
        $html = '<style>@page {size:'.$size.'; margin:20px; outline:3px solid; outline-offset:'.$offset.'}</style>A';
        [$stream] = self::streams(Pdf::html($html));
        self::assertSame(1, substr_count($stream, ' re f'));
        self::assertStringContainsString($rect.' re f', $stream);
    }

    public function testShorthandResetsTheLineButPreservesItsIndependentOffset(): void
    {
        $html = '<style>html {font-size:20px; line-height:1.5; color:navy} body {color:red}'
            .'@page {outline:thick solid red; outline-offset:-.5lh; outline:solid}'
            .'@page :left {outline-style:none} @page :right {outline-color:currentColor; color:blue}'
            .'@page :first {outline-width:.5rem !important; outline:rgb(0 128 0)solid thin}'
            .'@page Note {outline-style:solid; outline-offset:6pt; outline-width:thin}</style>A';
        $flow = Flow::read($html, new Paper());
        self::assertSame(['008000', 10, -15], $flow->pageOutlineFor('', 0));
        self::assertNull($flow->pageOutlineFor('', 1));
        self::assertSame(['0000ff', 3, -15], $flow->pageOutlineFor('', 2));
        self::assertSame(['000080', 1, 8], $flow->pageOutlineFor('Note', 1));
        self::assertSame(['008000', 10, 8], $flow->pageOutlineFor('Note', 0));
    }

    public function testAutomaticBreaksChooseTheOutlineWithoutChangingTheTextOrPaper(): void
    {
        $render = static fn (string $rules) => Pdf::html('<style>@page {size:80px 60px; margin:10px}'
            .$rules.'</style><p>ABCDEFGHIJKLMNOPQRSTUVWXYZ</p>');
        $plain = $render('');
        $outlined = $render('@page {outline-style:solid} @page :first {outline-color:red}'
            .'@page :right {outline-color:blue} @page :left {outline:none}');
        self::assertCount(3, $plain->papers);
        self::assertEquals($plain->papers, $outlined->papers);
        $expected = self::streams($plain);
        $streams = self::streams($outlined);
        foreach ([0 => '1.000000 0.000000 0.000000', 2 => '0.000000 0.000000 1.000000'] as $index => $rgb) {
            self::assertStringStartsWith($expected[$index]."/Artifact BMC\nq\n{$rgb} rg\n", $streams[$index]);
            self::assertSame(4, substr_count($streams[$index], ' re f'));
        }
        self::assertSame($expected[1], $streams[1]);
    }

    public function testOutlinesAloneSharePaperAndNeedNoSectionOrCounterPass(): void
    {
        $html = '<style>@page :first {outline:solid} @page :left {outline-offset:4px}'
            .'@page Note {outline:thick solid red} p {min-height:20px; break-before:page}</style><p>A</p><p>B</p>';
        $flow = Flow::read($html, new Paper());
        self::assertFalse($flow->needsSectionPlan());
        self::assertFalse($flow->needsPageNumbers());
        self::assertSame($flow->paper, $flow->paperFor('Note', 1));
        self::assertSame($flow->paper, $flow->paperFor('', 2));
    }

    public function testHiddenBodyLeavesAnOutlinedSheet(): void
    {
        $html = '<style>@page {margin:24px; outline:2px solid navy; outline-offset:6px}</style><body hidden>A</body>';
        [$stream] = self::streams(Pdf::html($html, new Paper(120, 80, 0)));
        self::assertStringStartsWith("/Artifact BMC\nq\n0.000000 0.000000 0.501961 rg\n", $stream);
        self::assertStringContainsString('12.000 46.500 66.000 1.500 re f', $stream);
        self::assertSame(4, substr_count($stream, ' re f'));
        self::assertStringNotContainsString(' Tj', $stream);
    }

    #[TestWith(['outline:solid 0'])]
    #[TestWith(['outline:4px red'])]
    #[TestWith(['outline:solid; outline:none'])]
    #[TestWith(['outline-color:blue; outline-width:thick'])]
    #[TestWith(['outline:solid; outline-offset:10px'])]
    #[TestWith(['outline:19200px solid; outline-offset:19200px'])]
    public function testInvisibleOutlinesLeaveThePdfUnchanged(string $css): void
    {
        $paper = new Paper(120, 80, 10);
        $html = '<style>@page {'.$css.'} @media screen {@page {outline:solid}} @page Other {outline:solid}</style>A';
        self::assertSame(Pdf::html('A', $paper)->output(), Pdf::html($html, $paper)->output());
    }

    #[TestWith(['@page {outline:dotted}'])]
    #[TestWith(['@page {outline:none solid}'])]
    #[TestWith(['@page {outline:solid thick thin}'])]
    #[TestWith(['@page {outline:solid red blue}'])]
    #[TestWith(['@page {outline:1vw solid}'])]
    #[TestWith(['@page {outline-width:-1px}'])]
    #[TestWith(['@page {outline-width:1vh}'])]
    #[TestWith(['@page {outline-width:1px 2px}'])]
    #[TestWith(['@page {outline-offset:-.5px}'])]
    #[TestWith(['@page {outline-offset:--2px}'])]
    #[TestWith(['@page {outline-offset:1vw}'])]
    #[TestWith(['@page {outline-offset:- 2px}'])]
    #[TestWith(['@page {outline-color:transparent}'])]
    #[TestWith(['@page {outline-style:auto}'])]
    #[TestWith(['@page {outline-top-width:4px}'])]
    #[TestWith(['@page {@top-left {outline:solid}}'])]
    #[TestWith(['p {outline:solid}'])]
    #[TestWith(['html {outline-offset:0}'])]
    public function testUnsupportedOutlinesAreRejectedInInactiveMedia(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$css.'}</style><p>A</p>');
    }
}
