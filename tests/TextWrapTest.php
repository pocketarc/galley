<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\Html\WrapContext;
use PocketArc\Galley\Layout\InlineBox;
use PocketArc\Galley\Layout\InlineText;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class TextWrapTest extends PaginationTestCase
{
    public function testTheGateNumberMovesToANarrowerSheetAndKeepsItsFont(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/text-wrap-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['Go to', 72, 30]], [['Gate 12', 24, 30], ['at 9 am', 24, 55], ['Row 5', 48, 80]]],
            $this->lines($pages));
        self::assertSame([5 => Font::CourierBold], $pages[1][0]->fontChanges);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        preg_match_all('/<([0-9a-f]+)> Tj/', $pdf->output(), $text);
        self::assertSame('Go to Gate 12 at 9 am Row 5', hex2bin(implode('', $text[1])));
    }

    #[TestWith(['white-space:NoWrAp'])]
    #[TestWith(['white-space:collapse nowrap'])]
    #[TestWith(['white-space:nowrap collapse'])]
    #[TestWith(['text-wrap:nowrap'])]
    #[TestWith(['text-wrap-mode:nowrap'])]
    #[TestWith(['text-wrap:nowrap!important;white-space:normal'])]
    #[TestWith(['white-space:nowrap;white-space-collapse:collapse'])]
    public function testASpanKeepsItsWordsTogether(string $css): void
    {
        $body = '<p>Go to <span>Gate   <b>12</b></span> now</p>';
        $pages = $this->pages($body, 'html {font-size:20px} p {width:10ch} span {'.$css.'}', '@page {margin:0}');
        self::assertSame(['Go to', 'Gate 12', 'now'], array_column($pages[0], 'text'));
    }

    #[TestWith(['white-space:preserve-breaks nowrap'])]
    #[TestWith(["white-space:nowrap\tPRESERVE-BREAKS"])]
    #[TestWith(['white-space:pre-line;text-wrap:nowrap'])]
    #[TestWith(['text-wrap-mode:nowrap;white-space-collapse:preserve-breaks'])]
    public function testOnlyForcedBreaksSurvive(string $css): void
    {
        $body = '<p>Go to <span>Gate&#10;A <wbr>1<br>B&#10;&#10;C</span></p>';
        $pages = $this->pages($body, 'html {font-size:20px} p {width:8ch} span {'.$css.'}', '@page {margin:0}');
        self::assertSame(['Go to', 'Gate', 'A 1', 'B', '', 'C'], array_column($pages[0], 'text'));
    }

    #[TestWith(['white-space:normal'])]
    #[TestWith(['white-space:collapse'])]
    #[TestWith(['white-space:initial'])]
    #[TestWith(['text-wrap:initial'])]
    #[TestWith(['text-wrap-mode:wrap'])]
    #[TestWith(['text-wrap:wrap'])]
    public function testAChildCanRestoreWrapping(string $rule): void
    {
        $body = '<div><p>A <span>ABC DEF</span> B</p></div>';
        $pages = $this->pages($body, 'html {font-size:20px;white-space:nowrap} p {width:5ch} span {'.$rule.'}',
            '@page {margin:0}');
        self::assertSame(['A ABC', 'DEF B'], array_column($pages[0], 'text'));
    }

    #[TestWith(['A<span>BCDE</span>F', ['A', 'BCDE', 'F']])]
    #[TestWith(['<span>ABC</span><span>DEF</span>', ['ABC', 'DEF']])]
    #[TestWith(['A<span>B<b>C</b>DE</span>F', ['A', 'BCDE', 'F']])]
    #[TestWith(['<span>AB </span>  <span>CD</span>', ['AB', 'CD']])]
    #[TestWith(['AB  <span> CD</span>', ['AB', 'CD']])]
    #[TestWith(['<span>AB<wbr style="text-wrap:wrap">CDX</span>', ['AB', 'CDX']])]
    #[TestWith(['<span>AB <wbr style="text-wrap:wrap">CD</span>', ['AB', 'CD']])]
    #[TestWith(['<span>AB<wbr style="text-wrap:wrap"> CD</span>', ['AB', 'CD']])]
    public function testWrappingAtInlineBoundaries(string $input, array $expected): void
    {
        foreach (['auto', 'anywhere'] as $mode) {
            $css = 'html {font-size:20px;line-break:'.$mode.'} p {width:4ch} span {text-wrap:nowrap}';
            $pages = $this->pages('<p>'.$input.'</p>', $css, '@page {margin:0}');
            self::assertSame($expected, array_column($pages[0], 'text'), $mode);
        }
    }

    public function testEmergencyWrapsStayInsideTheChildThatAllowsThem(): void
    {
        $css = 'p {font-size:20px;white-space:nowrap;width:4ch} span {text-wrap:wrap}';
        $pages = $this->pages('<p>A<span>BCD</span>E</p>', $css, '@page {margin:0}');
        self::assertSame(['ABC', 'DE'], array_column($pages[0], 'text'));
    }

    public function testAPhraseThatIsTooWideForTheCoverFitsTheNextPage(): void
    {
        $css = 'html {font-size:20px} span {text-wrap:nowrap}';
        $paper = '@page {size:96px 75px;margin:0} @page:first {size:60px 25px}';
        $pages = $this->pages('<p>Next <span>Gate 12</span> <span>Row 5</span></p>', $css, $paper);
        self::assertSame([[['Next', 0, 18]], [['Gate 12', 0, 18], ['Row 5', 0, 43]]], $this->lines($pages));
    }

    public function testRewrappingResumesAfterTheFinalNowrapSpan(): void
    {
        $html = '<p><span style="white-space:nowrap">AA BB</span> ABCDEFGHIJKLMNOPQRSTUVWXYZ</p>';
        $paper = '@page {size:96px 60px;margin:0} @page:first {size:30px 25px}';
        $pages = $this->pages($html, 'html {font-size:10px}', $paper);

        self::assertSame(['AA BB'], array_column($pages[0], 'text'));
        self::assertTrue($pages[0][0]->spaceAfter);
        self::assertSame(['ABCDEFGHIJKLMNOP', 'QRSTUVWXYZ'], array_column($pages[1], 'text'));
    }

    public function testUnrestrictedSuffixHasNoWrappingRules(): void
    {
        $box = new InlineBox(Font::Courier, 10, 12);
        $inline = new InlineText('#000000', null, $box);
        $nowrap = WrapContext::child(null, ['text-wrap-mode' => true]);
        $inline->append(new TextRun('AA BB', TextTransform::None, '#000000', wrapping: $nowrap));
        $inline->append(new TextRun(' ABCDEFGHIJ', TextTransform::None, '#000000'));

        self::assertSame([], $inline->slice(6)->wrapModes());
    }

    #[TestWith(['<p>ABC DEF</p>'])]
    #[TestWith(['<p>ABC<wbr>DEF</p>'])]
    #[TestWith(['<p style="line-break:anywhere">ABCDEF</p>'])]
    #[TestWith(['<p style="white-space:unset">ABCDEF</p>'])]
    #[TestWith(['<p style="text-wrap:inherit">ABCDEF</p>'])]
    #[TestWith(['<p style="text-wrap-mode:unset">ABCDEF</p>'])]
    #[TestWith(['<p style="text-indent:1ch">ABCD</p>'])]
    #[TestWith(['<p>AB<span style="text-wrap:wrap">C</span>DE</p>'])]
    #[TestWith(['<p><b>AB</b><i>CDE</i></p>'])]
    #[TestWith(['<p style="text-wrap:wrap"><b style="text-wrap:nowrap">AB </b><i style="text-wrap:nowrap">CD</i></p>'])]
    public function testOversizedPhrasesFailWithoutClippingOrSplitting(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nowrap');
        Pdf::html('<style>html {font-size:20px;white-space:nowrap} p {width:4ch}</style>'.$html);
    }

    #[TestWith(['white-space:pre-line nowrap'])]
    #[TestWith(['white-space:nowrap wrap'])]
    #[TestWith(['white-space:nowrap nowrap'])]
    #[TestWith(['white-space-collapse:nowrap'])]
    #[TestWith(['text-wrap:balance'])]
    #[TestWith(['text-wrap-mode:normal'])]
    #[TestWith(['text-wrap-mode:wrap nowrap'])]
    #[TestWith(['text-wrap-mode:no/**/wrap'])]
    public function testUnsupportedValuesFailInInactiveRules(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {p {'.$value.'}}</style><p>A</p>');
    }
}
