<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PreformattedTest extends PaginationTestCase
{
    public function testTabsBlankLinesAndTrailingSpacesAcrossSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/preformatted-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([
            [['  start', 12, 18], [' run', 12, 43], ['', 12, 68], ['  end', 12, 93]],
            [['AB   ', 60, 18], ['CD ', 48, 43], ['AB    ', 12, 68], [' X', 60, 93]],
        ], $this->lines($pages));
        self::assertEquals([0 => 84], $pages[0][1]->tabAdjustments);
        self::assertEquals(108, $pages[0][1]->decorations()['background'][0]->leftPx);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(3, substr_count($pdf->output(), '/S /P '));
        self::assertStringContainsString('[-4200.000000] TJ', $pdf->output());
        preg_match_all('/<([0-9a-f]*)> Tj/', $pdf->output(), $matches);
        self::assertSame('  start  run   end AB   CD AB     X', hex2bin(implode('', $matches[1])));
    }

    #[TestWith(["<pre>\r\n  A\r\n B\rC\n</pre>", ['  A', ' B', 'C']])]
    #[TestWith(['<pre>&#10;&#10;A&#13;&#13;B</pre>', ['', 'A  B']])]
    #[TestWith(['<pre><code>&#10;  A  </code></pre>', ['', '  A  ']])]
    #[TestWith(["<pre> \n \n  </pre>", [' ', ' ', '  ']])]
    #[TestWith(['<p style="white-space:pre">&#10;  A&#10;</p>', ['', '  A']])]
    #[TestWith(['<pre>A<wbr>B<br>C</pre>', ['AB', 'C']])]
    #[TestWith(['<pre>A<span hidden>  B</span> C</pre>', ['A C']])]
    public function testOnlyTheInitialHtmlNewlineIsRemoved(string $html, array $expected): void
    {
        [$lines] = $this->pages($html, '', '@page {margin:0}');
        self::assertSame($expected, array_column($lines, 'text'));
    }

    public function testDefaultsCanBeOverriddenIndividuallyAndAsAShorthand(): void
    {
        $html = '<body style="font-family:Helvetica;white-space:pre-line">'
            .'<pre>A  B</pre><pre style="font-family:inherit;white-space:inherit">C  D&#10;E</pre>'
            .'<pre style="white-space:initial">F  G&#10;H</pre>'
            .'<pre style="white-space-collapse:unset">I  J&#10;K</pre></body>';
        [$lines] = $this->pages($html, '', '@page {margin:0}');
        self::assertSame(['A  B', 'C D', 'E', 'F G H', 'I J', 'K'], array_column($lines, 'text'));
        self::assertSame([Font::Courier, Font::Helvetica, Font::Helvetica, Font::Courier, Font::Courier, Font::Courier],
            array_column($lines, 'font'));
    }

    public function testPreservedSpacesDoNotCollapseWithTheirNeighbors(): void
    {
        $html = '<p>  a   <span style="white-space:pre"> b  <b> c </b> </span>  d  </p>'
            .'<pre>  e <span style="white-space:normal">   f   </span> g  </pre>';
        [[$first, $second]] = $this->pages($html, 'html {text-transform:uppercase}', '@page {margin:0}');
        self::assertSame('A  B   C   D', $first->text);
        self::assertSame('a  b   c   d', $first->original);
        self::assertSame([6 => Font::CourierBold, 9 => Font::Courier], $first->fontChanges);
        self::assertSame('  E  F  G  ', $second->text);
        self::assertSame('  e  f  g  ', $second->original);
    }

    #[TestWith(['white-space:pre-wrap', ['AB     ', 'CD']])]
    #[TestWith(['white-space:preserve', ['AB     ', 'CD']])]
    #[TestWith(['white-space:WRAP preserve', ['AB     ', 'CD']])]
    #[TestWith(['white-space:pre;text-wrap:wrap', ['AB     ', 'CD']])]
    #[TestWith(['white-space:break-spaces', ['AB  ', '   ', 'CD']])]
    #[TestWith(['white-space:wrap break-spaces', ['AB  ', '   ', 'CD']])]
    #[TestWith(['white-space-collapse:break-spaces', ['AB  ', '   ', 'CD']])]
    public function testWrapsRetainEachSpaceAcrossSpans(string $rules, array $expected): void
    {
        $html = '<p>AB <span>   </span> CD</p>';
        [$lines] = $this->pages($html, 'p {font-size:20px;width:4ch;'.$rules.'}', '@page {margin:0}');
        self::assertSame($expected, array_column($lines, 'text'));
        self::assertNotContains(true, array_column($lines, 'spaceAfter'));
    }

    #[TestWith(['<pre>AB CD</pre>'])]
    #[TestWith(['<pre>AB   </pre>'])]
    #[TestWith(['<pre>AB<wbr> C D</pre>'])]
    #[TestWith(['<p style="white-space:nowrap preserve">  ABC</p>'])]
    #[TestWith(['<p style="white-space:break-spaces nowrap">  ABC</p>'])]
    #[TestWith(['<pre style="white-space:normal;white-space:pre!important">AB CD</pre>'])]
    public function testEverySpaceMustFitWithNoWrap(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nowrap');
        Pdf::html('<style>html {font-size:20px} pre,p {width:4ch;line-break:anywhere}</style>'.$html);
    }

    public function testTabStopsIncludeIndentAndUseTheBlockFontAcrossInlineChanges(): void
    {
        $html = '<pre>A<b style="font-size:10px">&#9;</b><mark>B</mark>&#9;<mark>C</mark></pre>';
        [[$line]] = $this->pages($html, 'pre {font-size:20px;text-indent:1ch}', '@page {margin:0}');
        self::assertSame('A B C', $line->text);
        self::assertEquals([1 => 66, 3 => 72], $line->tabAdjustments);
        self::assertEquals([96, 192], array_column($line->decorations()['background'], 'leftPx'));
    }

    #[TestWith([5, 96])]
    #[TestWith([6, 96])]
    #[TestWith([7, 192])]
    public function testTabsSkipStopsLessThanHalfACharacterAway(int $indent, int $expected): void
    {
        $html = '<pre>AAAAAAA&#9;<mark>B</mark></pre>';
        [[$line]] = $this->pages($html, 'pre {font-size:20px;text-indent:'.$indent.'px}', '@page {margin:0}');
        self::assertEquals($expected, $line->decorations()['background'][0]->leftPx);
    }

    public function testWordSpacingAndLetterSpacingContributeToTheStopInterval(): void
    {
        $css = 'pre {font-size:20px;letter-spacing:1px;word-spacing:2px;text-transform:uppercase}';
        $body = '<pre>a&#9;<mark>b</mark>&#9;<mark>c</mark></pre>';
        [[$line]] = $this->pages($body, $css, '@page {margin:0}');
        self::assertSame('A B C', $line->text);
        self::assertSame('a b c', $line->original);
        self::assertEquals([120, 240], array_column($line->decorations()['background'], 'leftPx'));
        $pdf = Pdf::html('<style>'.$css.'</style>'.$body)->output();
        self::assertSame(2, substr_count($pdf, '[-4600.000000] TJ'));
        self::assertStringContainsString('<43> Tj', $pdf);
    }

    #[TestWith(['inter-word', '', '   ', 48, 36, "9.000000 Tw <412042> Tj\n0 Tw\n<202020> Tj"])]
    #[TestWith(['inter-word', 'letter-spacing:1px;word-spacing:2px', '   ', 49, 44, "<412042> Tj\n1.500000 Tw\n<2020> Tj"])]
    #[TestWith(['inter-character', 'letter-spacing:1px;word-spacing:2px', '   ', 49, 44, "<4120> Tj\n0.750000 Tc\n<422020> Tj"])]
    #[TestWith(['inter-word', 'letter-spacing:1px;word-spacing:2px', '&#9;', 49, 79, "<20> Tj\n[-3200.000000] TJ"])]
    public function testJustificationStopsBeforeHangingSpaces(
        string $method, string $spacing, string $spaces, int $left, int $width, string $operators,
    ): void {
        $css = 'pre {font-size:20px;width:4ch;white-space:pre-wrap;text-align:justify;text-justify:'.$method.';'.$spacing.'}';
        $body = '<pre>A B<mark>'.$spaces.'</mark>CCCC</pre>';
        [[$line]] = $this->pages($body, $css, '@page {margin:0}');
        [$mark] = $line->decorations()['background'];
        self::assertEquals([$left, $width], [$mark->leftPx, $mark->widthPx]);
        self::assertEquals($left + $width, $line->textRightPx());
        self::assertStringContainsString($operators, Pdf::html('<style>'.$css.'</style>'.$body)->output());
    }

    #[TestWith(['&#9;', 120, "<4120> Tj\n[-4600.000000] TJ\n0 Tw\n0 Tc\n"])]
    #[TestWith([' ', 27, "<41> Tj\n0 Tc\n<20> Tj\n0 Tw\n"])]
    public function testWordSpacingAppliesOnlyToRealTrailingSpaces(string $space, int $width, string $operators): void
    {
        $css = 'pre {font-size:20px;letter-spacing:1px;word-spacing:2px}';
        $body = '<pre><mark>A'.$space.'</mark><br>B</pre>';
        [[$line]] = $this->pages($body, $css, '@page {margin:0}');
        self::assertEquals($width, $line->decorations()['background'][0]->widthPx);
        self::assertEquals($width, $line->textRightPx());
        $pdf = Pdf::html('<style>'.$css.'</style>'.$body)->output();
        self::assertStringContainsString('1.500000 Tw 0.750000 Tc '.$operators.'<20> Tj', $pdf);
    }

    #[TestWith([' '])]
    #[TestWith(['&#9;'])]
    public function testZeroWidthWhitespaceCannotMovePastTheRightEdge(string $space): void
    {
        $css = 'pre {font-size:20px;width:12px;letter-spacing:1px;word-spacing:-13px;text-align:right}';
        $body = '<pre><mark>'.$space.'</mark></pre>';
        [[$line]] = $this->pages($body, $css, '@page {margin:0}');
        self::assertEquals(12, $line->leftPx);
        self::assertEquals(12, $line->textRightPx());
        self::assertSame([], $line->decorations());
        $pdf = Pdf::html('<style>'.$css.'</style>'.$body)->output();
        self::assertStringContainsString('-9.750000 Tw 0.750000 Tc <20> Tj', $pdf);
    }

    public function testProportionalTabStopsUseTheSpaceWidthAndRestartOnEachLine(): void
    {
        $css = 'pre {font:20px serif;text-align:end;width:100px}';
        $body = '<pre>iii&#9;<mark>0</mark>&#10;W&#9;<mark>0</mark></pre>';
        [[$first, $second]] = $this->pages($body, $css, '@page {margin:0}');
        foreach ([$first, $second] as $line) {
            self::assertEquals(50, $line->leftPx);
            self::assertEquals(90, $line->decorations()['background'][0]->leftPx);
        }
    }

    public function testWrappedIndentCanHangWithoutAVisibleCharacter(): void
    {
        $css = 'pre {width:48px;font-size:20px;white-space:pre-wrap;text-align:right;letter-spacing:1px}';
        [[$first, $second]] = $this->pages('<pre>      A</pre>', $css, '@page {margin:0}');
        self::assertSame('      ', $first->text);
        self::assertEquals(48, $first->leftPx);
        self::assertEquals(36, $second->leftPx);
    }

    public function testAWhiteSpaceOnlyBlockDeterminesTheFirstViewport(): void
    {
        $html = '<style>@page stub {size:120px 50px;margin:0} @page note {size:240px 50px;margin:0}'
            .'html {white-space:pre} body {page:stub} p {page:note;margin-left:10vw}</style><body>  <p>X</p>';
        $flow = Flow::read($html, new Paper());
        self::assertSame('stub', $flow->firstPageName);
        [$first, $next] = iterator_to_array(TextLayout::pages($flow));
        self::assertSame(['  '], array_column($first, 'text'));
        self::assertEquals([12], array_column($next, 'leftPx'));
    }

    public function testRewrappingTrimsOnlyTheCollapsedSpaceAfterAPreservedRun(): void
    {
        $body = '<p><span style="white-space:break-spaces">ABCDE </span> </p>';
        $pages = $this->pages($body, 'p {font-size:20px}',
            '@page {size:96px 75px;margin:0} @page:first {size:48px 25px}');
        self::assertSame([[['ABCD', 0, 18]], [['E ', 0, 18]]], $this->lines($pages));
    }

    public function testWrappingResumesWithThePreservedSpacesOnAWiderSheet(): void
    {
        $pages = $this->pages('<pre>A      <b>BC</b></pre>', 'pre {font-size:20px;white-space:break-spaces}',
            '@page {size:96px 75px;margin:0} @page:first {size:48px 25px}');
        self::assertSame([[['A   ', 0, 18]], [['   BC', 0, 18]]], $this->lines($pages));
        self::assertSame([3 => Font::CourierBold], $pages[1][0]->fontChanges);
    }
}
