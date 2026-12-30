<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class TextAlignTest extends TestCase
{
    public function testUpstreamLabelsMeetTheInnerEdgesOfTheBlueBox(): void
    {
        $paper = new Paper(480, 288, 48);
        foreach ([
            ['css/css-text/text-align/text-align-006', 'left', '36.75'],
            ['with-local-references/text-align/text-align-007', 'right', '272.25'],
        ] as [$path, $side, $x]) {
            foreach (['', '-ref'] as $suffix) {
                $html = file_get_contents(__DIR__.'/../proof/wpt/'.$path.$suffix.'.html');
                self::assertIsString($html);
                $pdf = Pdf::html($html, $paper, Font::TimesRoman);
                self::assertEquals([$paper], $pdf->papers);
                $bytes = $pdf->output();
                preg_match_all('/<([0-9a-f]*)> Tj/', $bytes, $text);
                self::assertSame('Test passes if the words "Filler Text" below are aligned to the '
                    .$side.', inside the blue box.Filler Text', hex2bin(implode('', $text[1])));
                self::assertStringContainsString($x.' 138.75 Tm <'.bin2hex('Filler Text').'> Tj', $bytes);
                self::assertStringContainsString('36.00 134.25 0.75 15.00 re f', $bytes);
                self::assertStringContainsString('323.25 134.25 0.75 15.00 re f', $bytes);
            }
        }
    }

    public function testNestedBlocksInheritAlignmentWithinTheirOwnContentWidths(): void
    {
        $html = '<style>html { font-size:10px; text-align:END !important }'
            .'div { margin-left:10px; border:1px solid; padding:0 3px; width:100px; text-align:Center !important }'
            .'p { width:50% } .reset { text-align:start }</style>'
            .'A<div style="text-align:left">B<span>C</span><p>D</p><p class="reset">E</p>'
            .'<p style="text-align:right">FG</p>H</div>I';
        $flow = Flow::read($html, new Paper(220, 140, 10));
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertCount(1, $pages);
        $lines = array_filter($pages[0], static fn ($item) => $item instanceof TextLine);
        self::assertSame(['A', 'BC', 'D', 'E', 'FG', 'H', 'I'], array_column($lines, 'text'));
        self::assertEquals([204, 68, 46, 24, 62, 71, 204], array_column($lines, 'leftPx'));
    }

    public function testRightAlignmentExcludesTrailingSpacesButKeepsThemForTextExtraction(): void
    {
        $html = '<body style="text-align:right"> A   B   CC<br>X</body>';
        $paper = new Paper(40, 60, 0);
        $lines = iterator_to_array(TextLayout::pages(Flow::read($html, $paper)))[0];
        self::assertSame(['A B', 'CC', 'X'], array_column($lines, 'text'));
        self::assertSame([true, true, false], array_column($lines, 'spaceAfter'));
        $bytes = Pdf::html($html, $paper)->output();
        self::assertStringContainsString('8.40 34.50 Tm <41204220> Tj', $bytes);
        self::assertStringContainsString('15.60 19.50 Tm <434320> Tj', $bytes);
        self::assertStringContainsString('22.80 4.50 Tm <58> Tj', $bytes);
    }

    public function testCenteringMeasuresOnlyTheGlyphsThatStayOnTheLine(): void
    {
        $html = '<style>html { font-size:20px } p { text-align:center }</style><p>Wi ii<br>WWi</p>';
        $flow = Flow::read($html, new Paper(36, 100, 0), Font::TimesRoman);
        $lines = iterator_to_array(TextLayout::pages($flow))[0];
        self::assertSame(['Wi', 'ii', 'W', 'Wi'], array_column($lines, 'text'));
        self::assertEqualsWithDelta([5.78, 12.44, 8.56, 5.78], array_column($lines, 'leftPx'), 0.00001);
    }

    public function testTheSameParagraphCentersEachLineAtTheNewPageWidth(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/text-align-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Order 17'], array_column($pages[0], 'text'));
        self::assertSame(['paid in full', 'Thank you'], array_column($pages[1], 'text'));
        self::assertEquals([24, 36, 54], array_column(array_merge(...$pages), 'leftPx'));
        self::assertSame(1, substr_count(Pdf::html($html)->output(), '/S /P '));
    }

    public function testEndAlignmentFollowsMirroredPageMargins(): void
    {
        $html = '<style>@page { size:100px 20px; margin:0 10px 0 20px } @page :left { margin:0 20px 0 10px }'
            .'html { font-size:10px } body { text-align:end } p { width:50% }</style><p>A<br>BB<br>CCC</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(3, $pages);
        self::assertEquals([49, 33, 37], array_column(array_merge(...$pages), 'leftPx'));
    }

    public function testHeadersAndFootersKeepTheirOwnAlignment(): void
    {
        $html = '<style>html { text-align:center } @page { size:120px 60px; margin:20px 10px;'
            .'@top-right { content:"T"; text-align:START } @bottom-left { content:"B"; text-align:end } }</style>A';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('41.40 19.50 Tm <41> Tj', $pdf);
        self::assertStringContainsString('7.50 34.50 Tm <54> Tj', $pdf);
        self::assertStringContainsString('75.30 4.50 Tm <42> Tj', $pdf);
        self::assertSame($pdf, Pdf::html(str_replace(['START', ':end'], ['left', ':right'], $html))->output());

        $defaults = '<style>@page { size:120px 60px; margin:20px 10px;'
            .'@top-left { content:"T" } @bottom-right { content:"B" } }</style>';
        $overridden = '<html style="text-align:end">'.$defaults.'<body style="text-align:left">A</body></html>';
        self::assertSame(Pdf::html($defaults.'A')->output(), Pdf::html($overridden)->output());
        self::assertSame($pdf, Pdf::html('<html style="text-align:center">'.$defaults.'A</html>')->output());
    }

    #[DataProvider('invalidRules')]
    public function testInvalidAlignmentIsRejectedEvenInInactiveRules(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen { '.$css.' }</style><p><span class="word">Text</span></p>');
    }

    public static function invalidRules(): iterable
    {
        yield ['p { text-align:auto }'];
        yield ['p { text-align-all:justify-all }'];
        yield ['p { text-align-last:justify-all }'];
        yield ['p { text-align-last:just/**/ify }'];
        yield ['p { text-justify:inter-letter }'];
        yield ['p { text-justify:inter-/**/character }'];
        yield ['span { text-justify:inter-character }'];
        yield ['@page { text-justify:normal }'];
        yield ['@page { @top-left { text-justify:normal } }'];
        yield ['span { text-align-last:center }'];
        yield ['span { text-align-all:right }'];
        yield ['@page { text-align-last:justify-all }'];
        yield ['@page { @top-left { text-align-last:justify-all } }'];
        yield ['p { text-align:right left }'];
        yield ['html { text-align:middle }'];
        yield ['.word { text-align:center }'];
        yield ['@page { text-align:auto }'];
        yield ['@page { @top-center { text-align:en/**/d } }'];
        yield ['p { direction:rtl; text-align:start }'];
    }
}
