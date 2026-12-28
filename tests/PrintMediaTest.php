<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PrintMediaTest extends TestCase
{
    public function testUpstreamMediaQueryUsesTheOriginalPaperBeforePageRules(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/media-queries-001-print.html');
        self::assertIsString($html);
        $paper = new Paper(480, 288, 48);
        $pdf = Pdf::html($html, $paper, Font::TimesRoman);
        self::assertEquals(new Paper(960, 960, 192), $pdf->paper);
        self::assertStringContainsString('/MediaBox [0 0 720.00 720.00]', $pdf->output());
        self::assertStringContainsString("0.000000 0.501961 0.000000 rg\n144.00 144.00 432.00 432.00 re f", $pdf->output());
        self::assertStringContainsString('144.00 565.50 Tm <'.bin2hex('This page should have a green background.').'> Tj',
            $pdf->output());
        self::assertStringContainsString("1.000000 0.000000 0.000000 rg\n144.00 144.00 432.00 432.00 re f",
            Pdf::html($html, font: Font::TimesRoman)->output());
        $courier = Pdf::html($html, $paper)->output();
        self::assertStringContainsString("0.000000 0.501961 0.000000 rg\n144.00 144.00 432.00 432.00 re f", $courier);
        self::assertStringContainsString('144.00 550.50 Tm <'.bin2hex('background.').'> Tj', $courier);
    }

    #[DataProvider('pageSizes')]
    public function testUpstreamPageSizesPlaceOneLabelOnEachSheet(string $number, Paper $paper, string $position): void
    {
        foreach (['-print', '-print-ref'] as $suffix) {
            $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/page-size-'.$number.$suffix.'.html');
            self::assertIsString($html);
            $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
            self::assertEquals($paper, $pdf->paper);
            preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
            self::assertCount(3, $streams[1]);
            foreach ($streams[1] as $index => $stream) {
                self::assertStringContainsString($position.' Tm <'.bin2hex('Page '.($index + 1)).'> Tj', $stream);
                self::assertSame(1, substr_count($stream, ' Tj'));
            }
        }
    }

    public static function pageSizes(): iterable
    {
        yield ['001', new Paper(300, 400, 48), '36.00 253.50'];
        yield ['002', new Paper(300, 50, 0), '0.00 27.00'];
        yield ['003', new Paper(300, 100, 25), '18.75 45.75'];
    }

    public function testDeprecatedMediaTypesLeaveTheUpstreamSquareGreen(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/mediaqueries/mq-deprecated-001.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString("0.000000 0.501961 0.000000 rg\n36.00 666.00 75.00 75.00 re f", $pdf);
        self::assertStringNotContainsString('1.000000 0.000000 0.000000 rg', $pdf);
    }

    public function testUnknownMediaTypesInUpstreamQueryLists(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/mediaqueries/test_media_queries.html');
        self::assertIsString($html);
        preg_match_all('/should_apply\("(all,badmedium|badmedium,all)"\);/', $html, $cases);
        self::assertCount(2, $cases[1]);
        foreach ($cases[1] as $query) {
            $style = '<style>@media '.$query.' { @page { margin: 0 } }</style>';
            self::assertSame(0, Pdf::html($style.'Text')->paper->marginPx, $query);
        }
    }

    #[DataProvider('queries')]
    public function testQueriesMatchTheFullSheetIncludingMargins(string $query, bool $matches): void
    {
        $paper = new Paper(480, 288, 48);
        $rule = '@page { margin: 0 }';
        foreach ([
            '<style>@media '.$query.' { '.$rule.' }</style>',
            '<style media="'.$query.'">'.$rule.'</style>',
        ] as $style) {
            self::assertSame($matches ? 0 : 48, Pdf::html($style.'Text', $paper)->paper->marginPx);
        }
    }

    public static function queries(): iterable
    {
        yield ['print', true];
        yield ['screen', false];
        yield ['ALL', true];
        yield ['\70 rint', true];
        yield ['\000050RINT', true];
        yield ['\p\r\i\n\t', true];
        yield ['\41 LL', true];
        yield ['\6e ot \73 creen', true];
        yield ['\6f nly print', true];
        yield ['not \70 rint', false];
        yield ['\70 rint \61 nd (\77 idth: 5in)', true];
        yield ['print an\64  (width: 5in)', true];
        yield ['print \61 nd ((\68 eight: 0) \6f r (width: 5in))', true];
        yield ['\6e ot (\68 eight: 0)', true];
        yield ['(orientation: \4c andscape)', true];
        yield ['(color-gamut: p\33)', false];
        yield ['(min\2d width: 480px)', true];
        yield ['(1in < \57 IDTH <= 5in)', true];
        yield ['(\64 evice-width = 5in)', true];
        yield ['(width: 0)\6f r (height)', true];
        yield ['screen\,print', false];
        yield ['screen\2c print', false];
        yield ['print\ and', false];
        yield ['print\(', false];
        yield ['\31 23', false];
        yield ['\7d \7b, \70 rint', true];
        yield ['not screen', true];
        yield ['only screen', false];
        foreach (['tty', 'tv', 'projection', 'handheld', 'braille', 'embossed', 'aural', 'speech',
            'badmedium', 'print-2', 'screen1', '-vendor', '--custom', '_test', '紙', 'printé', '-šíře'] as $type) {
            yield [$type, false];
            yield ['ONLY '.strtoupper($type), false];
            yield ['not '.$type, true];
            yield [$type.' and (width: 5in)', false];
            yield ['not '.$type.' and (width: 5in)', true];
            yield ['not '.$type.' and (width: 0)', true];
            yield [$type.', print', true];
            yield ['screen, '.$type, false];
        }
        yield ['handheld/**/and/**/(width:5in), only print', true];
        yield ['not/**/speech and ((height) or (width))', true];
        yield ['not print and (min-width: 481px)', true];
        yield ['screen, print and (orientation: landscape)', true];
        yield ['screen, (orientation: portrait)', false];
        yield ['ONLY print AND (width: 5IN) and (height: 288px)', true];
        yield ['(width: 384px)', false];
        yield ['(height: 192px)', false];
        yield ['(min-width: 480px) and (max-height: 3in)', true];
        yield ['(min-height: 3in) and (max-width: 5in)', true];
        yield ['(min-height: 289px), (max-width: 479px)', false];
        yield ['(max-height: 287px) and (width: 480px)', false];
        yield ['(min-width: 0) and (height: 3in)', true];
    }

    public function testNestedRulesPreserveSourceOrderAndImportance(): void
    {
        $html = '<style media="screen">@media print { #label { break-before: page !important } }</style>'
            .'<style>p { margin-left: 1px } @MEDIA print {'
            .'@media(orientation:portrait) { p { margin-left: 2px } #label { padding-left: 3px !important } }'
            .'@media screen { p { break-before: page } } p { margin-left: 4px } }'
            .'p { margin-left: 8px } </style>Start<p id="label" style="padding-left: 12px">End</p>';
        $pdf = Pdf::html($html, new Paper(200, 200, 0))->output();
        self::assertStringContainsString('/Count 1 ', $pdf);
        self::assertStringContainsString('8.25 124.50 Tm <456e64> Tj', $pdf);
    }

    public function testNestedIdSelectorBeatsALaterTypeSelector(): void
    {
        $html = '<style>@media print { @media (width: 200px) { #label { margin-left: 12px } } }'
            .'p { margin-left: 4px }</style><p id="label">A</p><p>B</p>';
        $pdf = Pdf::html($html, new Paper(200, 200, 0))->output();
        self::assertStringContainsString('9.00 139.50 Tm <41> Tj', $pdf);
        self::assertStringContainsString('3.00 124.50 Tm <42> Tj', $pdf);
    }

    #[DataProvider('pageSizeQueries')]
    public function testQueryListsCanResizeTheSheetOnlyWhenATypeMatchesOnItsOwn(string $query, Paper $expected): void
    {
        $rule = '@page { size: 4in; margin: 0 }';
        foreach ([
            '<style>@media '.$query.' { '.$rule.' }</style>',
            '<style media="'.$query.'">'.$rule.'</style>',
        ] as $style) {
            self::assertEquals($expected, Pdf::html($style.'Text')->paper);
        }
    }

    public static function pageSizeQueries(): iterable
    {
        yield ['print, (width: 8.5in)', new Paper(384, 384, 0)];
        yield ['(width: 8.5in), print', new Paper(384, 384, 0)];
        yield ['screen, (width: 8.5in)', new Paper(816, 1056, 0)];
        yield ['(width: 8.5in), screen', new Paper(816, 1056, 0)];
        yield ['tty, (width: 8.5in)', new Paper(816, 1056, 0)];
        yield ['(width: 8.5in), projection', new Paper(816, 1056, 0)];
        yield ['not speech and (width: 0)', new Paper(816, 1056, 0)];
        yield ['not speech, (width: 8.5in)', new Paper(384, 384, 0)];
        yield ['print, unknown', new Paper(384, 384, 0)];
    }

    public function testPaperDependentRulesCanSetMarginsButCannotResizeTheSheet(): void
    {
        $html = '<style>@media print { @page { size: 4in 6in } }'
            .'@media (width: 8.5in) { @media all { @page { size: 3in !important; margin: .5in } } }'
            .'@media (width: 4in) { @page { margin: 0 } }</style>'
            .'<style media="(orientation: portrait)">@page { size: 1in; margin: .25in }</style>Text';
        self::assertEquals(new Paper(384, 576, 24), Pdf::html($html)->paper);
    }

    public function testInchesAndPixelsProduceIdenticalPageAndBlockGeometry(): void
    {
        $inches = '<style>@page { size: 8.5in 11in; margin: .50in }</style>'
            .'<div style="width: 1in; margin: 0 .25in; border: .031250in solid green; padding: 0 .125in; '
            .'min-height: .5in"><p style="height: .25in">1234567890</p></div>End';
        $pixels = '<div style="width: 96px; margin: 0 24px; border: 3px solid green; padding: 0 12px; '
            .'min-height: 48px"><p style="height: 24px">1234567890</p></div>End';
        self::assertSame(Pdf::html($pixels)->output(), Pdf::html($inches)->output());
    }

    #[DataProvider('invalidStyles')]
    public function testMalformedAndUnsupportedStylesAreRejectedEvenInInactiveGroups(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html.'Text');
    }

    public static function invalidStyles(): iterable
    {
        yield ['<style>@media print { p { width: 10px } </style>'];
        yield ['<style>@media print { } }</style>'];
        yield ['<style>@media print { @media screen { } </style>'];
        yield ['<style>@media print { width: 10px }</style>'];
        yield ['<style>@media screen { p { display: grid } }</style>'];
        yield ['<style media="screen">head { border: 1px solid red }</style>'];
        yield ['<style>@media screen { p > + div { margin: 0 } }</style>'];
        yield ['<style>@media screen { @page { size: 1vvw } }</style>'];
        yield ['<style>@media print, (unknown) { }</style>'];
        foreach (['\61 nd', '\6f r', '\6e ot', '\4f nly', 'l\61 yer', 'only \6e ot', 'print an\64 (width)',
            '(width\3a 480px)', '(width \3e 0)', '(\77 idth: \34 80px)', '(grid:\30)', '(color: 1\65 1)',
            '(\6f rientation: land\20 scape)', '(width) \61 nd (height) \6f r (color)',
            'and', 'or', 'not', 'only', 'layer', 'NOT only', 'only Layer', 'not and and (width)',
            "not\u{a0}print", "print\u{2003}and (width)", "r\u{202e}tl",
            '9pin', '-2d', '-', 'pri/**/nt', 'tv screen', 'tv and', 'speech or (width)', 'tty and (width: 1%)',
            'projection and (unknown)', 'unknown and (color: blue)', 'not print and (width) or (height)'] as $query) {
            yield ['<style>@media print, '.$query.' { }</style>'];
            yield ['<style media="'.$query.'"></style>'];
        }
        yield ['<style>@media speech { p { display: grid } }</style>'];
        yield ['<style media="unknown">@media print { @page {size: 1vminmax} }</style>'];
        yield ['<style>@media screen and (width: 1%) { }</style>'];
        yield ['<style>@media print and(width: 5in) { }</style>'];
        yield ['<style>@media print and screen { }</style>'];
        yield ['<style>@media print, { }</style>'];
        yield ['<style>@media (min-orientation: portrait) { }</style>'];
        yield ['<style media="(height: .01/**/in)"></style>'];
        yield ['<style>@media (width: 5/**/in) { }</style>'];
        yield ['<style>@page { size: 200.03125in }</style>'];
        yield ['<style>@page { size: 200.00000000000001in }</style>'];
        yield ['<p style="margin-left: 0.1in"></p>'];
        yield ['<p style="margin-left: 1/**/.5in"></p>'];
        yield ['<p style="margin-left: ./**/5in"></p>'];
        yield ['<p style="margin-left: 0.1px"></p>'];
        yield ['<p style="margin-left: .in"></p>'];
        yield ['<p style="margin-left: 99999999999999999999999in"></p>'];
    }
}
