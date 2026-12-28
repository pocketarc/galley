<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Pdf;

final class TextWrapBalanceTest extends PaginationTestCase
{
    private const string CSS = 'html {font:20px/24px Courier} p {width:14ch;text-wrap:balance}';
    private const string TEXT = '<p>Next stop Main St</p>';

    #[TestWith(['html {text-wrap:balance}'])]
    #[TestWith(['body {text-wrap-style:balance}'])]
    #[TestWith(['p {text-wrap:wrap BALANCE}'])]
    #[TestWith(['p {text-wrap:balance wrap}'])]
    #[TestWith(['p {text-wrap:nowrap balance;white-space:normal}'])]
    #[TestWith(['p {text-wrap:balance nowrap;text-wrap-mode:wrap}'])]
    #[TestWith(['p {text-wrap:balance;white-space:initial}'])]
    #[TestWith(['p {text-wrap-style:balance!important;text-wrap:wrap}'])]
    #[TestWith(['html {text-wrap:balance} p {text-wrap:inherit}'])]
    #[TestWith(['body {text-wrap:balance} p {text-wrap:unset}'])]
    #[TestWith(['body {text-wrap:balance} p {text-wrap-style:inherit}'])]
    #[TestWith(['body {text-wrap:balance} p {text-wrap-style:unset}'])]
    #[TestWith(['p {--style:balance;text-wrap:var(--style) wrap}'])]
    #[TestWith(['p {--style:balance;text-wrap-style:var(--style)}'])]
    #[TestWith(['html {white-space:nowrap} @supports (text-wrap:balance) {p {text-wrap:balance}}'])]
    #[TestWith(['@supports (text-wrap-style:balance) and (not (text-wrap-mode:balance)) {p {text-wrap:balance}}'])]
    public function testTheWrappingStyleFollowsTheCascade(string $rule): void
    {
        $css = 'html {font-size:20px} p {width:14ch}'.$rule;
        [$lines] = $this->pages(self::TEXT, $css, '');
        self::assertSame(['Next stop', 'Main St'], array_column($lines, 'text'));
    }

    #[TestWith(['text-wrap:wrap'])]
    #[TestWith(['text-wrap:auto'])]
    #[TestWith(['text-wrap:auto wrap'])]
    #[TestWith(['text-wrap:wrap auto'])]
    #[TestWith(['text-wrap:initial'])]
    #[TestWith(['text-wrap-style:initial'])]
    #[TestWith(['text-wrap-style:auto'])]
    #[TestWith(['text-wrap:nowrap;white-space:normal'])]
    #[TestWith(['text-wrap:nowrap auto;text-wrap-mode:wrap'])]
    #[TestWith(['text-wrap:auto nowrap;text-wrap-mode:wrap'])]
    #[TestWith(['text-wrap:var(--missing,wrap)'])]
    public function testTheShorthandResetsOmittedProperties(string $rule): void
    {
        [$lines] = $this->pages(self::TEXT, self::CSS.'p {'.$rule.'}', '');
        self::assertSame(['Next stop Main', 'St'], array_column($lines, 'text'));
    }

    public function testTheBalancedHeadingMatchesTheReference(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/text-wrap-balance-print.html');
        self::assertIsString($html);
        self::assertSame([[['Next stop', 42, 30], ['Main St', 54, 54], ['A B C', 12, 78], ['D E', 12, 102], ['F G', 12, 126]]],
            $this->lines($this->pages($html, '', '')));
    }

    #[TestWith(['<br>', 'normal'])]
    #[TestWith(['&#10;', 'pre-line'])]
    public function testEachGroupBetweenForcedBreaksKeepsItsLineCount(string $break, string $whiteSpace): void
    {
        $body = '<p>Next stop Main St'.$break.'OK'.$break.'Next stop Main St</p>';
        [$lines] = $this->pages($body, self::CSS.'p {white-space:'.$whiteSpace.'}', '');
        self::assertSame(['Next stop', 'Main St', 'OK', 'Next stop', 'Main St'], array_column($lines, 'text'));
    }

    public function testJustificationFollowsBalancing(): void
    {
        [[$first, $last]] = $this->pages(self::TEXT, self::CSS.'p {text-align:justify}', '');
        self::assertSame(['Next stop', 60.0, 'Main St', 0.0],
            [$first->text, $first->wordSpacingPx, $last->text, $last->wordSpacingPx]);
    }

    public function testBalancingAccountsForTheFirstLineIndent(): void
    {
        $pages = $this->pages(self::TEXT, self::CSS.'p {text-indent:4ch}', '@page {margin:0}');
        self::assertSame([[['Next', 48, 18], ['stop Main St', 0, 42]]], $this->lines($pages));
    }

    public function testBalancingUsesExactGlyphWidths(): void
    {
        $css = self::CSS.'p {font:15px Helvetica;width:101px;text-align:right}';
        $pages = $this->pages(self::TEXT, $css, '@page {margin:0}');
        self::assertSame([[['Next stop', 37.64, 13], ['Main St', 50.15, 32]]], $this->lines($pages));
    }

    public function testTheListMarkerCountsTowardTheFirstLineWidth(): void
    {
        $css = self::CSS.'ol {padding:0;list-style:"123 " inside} li {width:14ch;text-wrap:balance}';
        $pages = $this->pages('<ol><li>Next stop Main St</ol>', $css, '@page {margin:0}');
        self::assertSame([[['Next', 48, 18], ['stop Main St', 0, 42]]], $this->lines($pages));
        self::assertSame([], $pages[0][1]->markers);

        $css = 'html {font:15px Helvetica;text-wrap:balance} ol {padding:0;list-style:decimal inside}';
        foreach ([42 => ['acF'], 41 => ['', 'acF']] as $width => $expected) {
            [$lines] = $this->pages('<ol><li>acF</ol>', $css.'li {width:'.$width.'px}', '@page {margin:0}');
            self::assertSame($expected, array_column($lines, 'text'));
            self::assertSame(16.68, $lines[0]->leftPx);
        }
    }

    #[TestWith(['ABCDEFGH AB', ['ABCDEFGH', 'AB']])]
    #[TestWith(['ABCDEFGHIJKLM', ['ABCDEFGHI', 'JKLM']])]
    #[TestWith(['A BCDEFGHI', ['A', 'BCDEFGHI']])]
    public function testNarrowerTrialsCannotForceAWordToSplit(string $text, array $expected): void
    {
        [$lines] = $this->pages('<p>'.$text.'</p>', self::CSS.'p {width:9ch}', '');
        self::assertSame($expected, array_column($lines, 'text'));
    }

    #[TestWith(['<wbr>', '12ch', 'AAAABBBB'])]
    #[TestWith(['&shy;', '13ch', 'AAAABBBB-'])]
    #[TestWith(['&#8203;', '12ch', 'AAAABBBB'])]
    public function testOptionalBreaksCanBalanceALine(string $break, string $width, string $first): void
    {
        $body = '<p>'.implode($break, ['AAAA', 'BBBB', 'CCCC', 'DD']).'</p>';
        [$lines] = $this->pages($body, self::CSS.'p {width:'.$width.'}', '');
        self::assertSame([$first, 'CCCCDD'], array_column($lines, 'text'));
    }

    public function testBalancingRespectsInlineWrappingAndFontChanges(): void
    {
        $body = '<p>Next stop <b>Main</b> St</p><p>Next <span>Gate 12</span> now</p>';
        [$lines] = $this->pages($body, self::CSS.'span {white-space:nowrap} p + p {width:12ch}', '');
        self::assertSame(['Next stop', 'Main St', 'Next', 'Gate 12 now'], array_column($lines, 'text'));
        self::assertSame(Font::CourierBold, $lines[1]->font);
        self::assertSame([4 => Font::Courier], $lines[1]->fontChanges);
    }

    public function testBalancingStopsAfterTenLines(): void
    {
        foreach ([28 => ['A A', 'A A'], 31 => ['A A A', 'A']] as $count => $expected) {
            $body = '<p>'.rtrim(str_repeat('A ', $count)).'</p>';
            [$lines] = $this->pages($body, self::CSS.'p {width:6ch}', '');
            self::assertSame($expected, array_slice(array_column($lines, 'text'), -2));
        }
    }

    public function testTheNextPageCanFitAPhraseThatIsTooWideForTheCover(): void
    {
        $paper = '@page {size:96px 72px;margin:0} @page:first {size:60px 24px}';
        $css = 'html {font:20px/24px Courier;text-wrap:balance} span {white-space:nowrap}';
        $body = '<p>Next <span>Gate 12</span> <span>Row 5</span></p>';
        self::assertSame([[['Next', 0, 18]], [['Gate 12', 0, 18], ['Row 5', 0, 42]]],
            $this->lines($this->pages($body, $css, $paper)));
    }

    public function testBalancingKeepsTheOriginalTextInThePdf(): void
    {
        $paper = '@page {size:120px 120px;margin:0} @page:first {size:168px 24px}';
        $css = 'html {font:20px/24px Courier;text-wrap:balance}';
        $body = '<p>Next stop Main St and back again</p>';
        self::assertSame([[['Next stop', 0, 18]], [['Main St', 0, 18], ['and back', 0, 42], ['again', 0, 66]]],
            $this->lines($this->pages($body, $css, $paper)));
        preg_match_all('/<([0-9a-f]+)> Tj/', Pdf::html('<style>'.$paper.$css.'</style>'.$body)->output(), $text);
        self::assertSame('Next stop Main St and back again', hex2bin(implode('', $text[1])));
    }

    #[TestWith(['white-space:nowrap;overflow:hidden;text-overflow:ellipsis'])]
    #[TestWith(['text-wrap-mode:nowrap;overflow:hidden'])]
    #[TestWith(['white-space:pre;overflow:hidden'])]
    #[TestWith(['white-space:preserve-spaces nowrap;overflow:hidden'])]
    public function testBalancingPreservesOverflowHandling(string $rule): void
    {
        $css = '<style>'.self::CSS.'p {'.$rule.';text-wrap-style:';
        self::assertSame(Pdf::html($css.'auto}</style>'.self::TEXT)->output(),
            Pdf::html($css.'balance}</style>'.self::TEXT)->output());
    }

    public function testBalancingKeepsTheOriginalFitError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nowrap');
        Pdf::html('<style>'.self::CSS.'p {text-wrap:nowrap balance}</style>'.self::TEXT);
    }

    #[TestWith(['pre-wrap'])]
    #[TestWith(['preserve-spaces'])]
    public function testBalancingPreservesEverySpaceAtASoftBreak(string $mode): void
    {
        $css = self::CSS.'p {width:16ch;white-space:'.$mode.';text-align:center}';
        [$lines] = $this->pages('<p>Next  stop  Main St</p>', $css, '@page {margin:0}');
        self::assertSame(['Next  stop  ', 'Main St'], array_column($lines, 'text'));
        self::assertSame([36, 54], array_column($lines, 'leftPx'));
        self::assertSame([false, false], array_column($lines, 'spaceAfter'));
    }

    #[TestWith(['<br>'])]
    #[TestWith(['&#10;'])]
    public function testSpacesBeforeAForcedBreakUseTheFullLineWidth(string $break): void
    {
        $css = self::CSS.'p {white-space:pre-wrap;text-align:right}';
        $pages = $this->pages('<p>Next stop Main St    '.$break.'X</p>', $css, '@page {margin:0}');
        self::assertSame([[['Next stop ', 60, 18], ['Main St    ', 36, 42], ['X', 156, 66]]], $this->lines($pages));
    }

    public function testTheBalancedLinesMatchTheReference(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/balanced-spaces-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([[
            ['Next  stop  ', 72, 18], ['Main St', 108, 42],
            ['AA    BB  ', 48, 66], ['  CC    DD', 48, 90],
            ['Next stop ', 72, 114], ['Main St', 60, 138],
        ]], $this->lines($pages));
        self::assertSame([4 => 36], $pages[0][5]->tabAdjustments);
        preg_match_all('/<([0-9a-f]*)> Tj/', Pdf::html($html)->output(), $text);
        self::assertSame('Next  stop  Main StAA    BB    CC    DDNext stop Main St', hex2bin(implode('', $text[1])));
    }

    #[TestWith(['<p>Go&#9;to Gate 12</p>', 'text-indent:2ch', 24, 36])]
    #[TestWith(['<ol><li>Go&#9;to Gate 12</ol>', 'list-style:decimal inside', 36, 24])]
    public function testTabsIncludeTheIndentAndTheListMarker(string $body, string $rule, int $left, int $extra): void
    {
        $css = self::CSS.'ol {padding:0} p,li {text-wrap:balance;white-space:pre-wrap;tab-size:4;width:15ch;'.$rule.'}';
        $pages = $this->pages($body, $css, '@page {margin:0}');
        self::assertSame([[['Go to ', $left, 18], ['Gate 12', 0, 42]]], $this->lines($pages));
        self::assertSame([2 => $extra], $pages[0][0]->tabAdjustments);
    }

    public function testTabStopsMoveWithThePageWidth(): void
    {
        $paper = '@page {size:156px 72px;margin:0} @page :first {size:180px 24px}';
        $css = self::CSS.'p {width:auto;white-space:pre-wrap;text-align:right;tab-size:4}';
        $pages = $this->pages('<p>Next stop Main&#9;St</p>', $css, $paper);
        self::assertSame([[['Next stop ', 72, 18]], [['Main St', 36, 18]]], $this->lines($pages));
        self::assertSame([], $pages[0][0]->tabAdjustments);
        self::assertSame([4 => 36], $pages[1][0]->tabAdjustments);
    }

    public function testTabsFollowTheStopsOnTheNewLine(): void
    {
        $css = self::CSS.'p {width:15ch;white-space:pre-wrap;text-align:right;tab-size:4;text-indent:2ch hanging}';
        $pages = $this->pages('<p>Next stop Main&#9;St</p>', $css, '@page {margin:0}');
        self::assertSame([[['Next stop ', 72, 18], ['Main St', 84, 42]]], $this->lines($pages));
        self::assertSame([4 => 12], $pages[0][1]->tabAdjustments);
    }

    public function testBalancingRespectsPreservedAndCollapsedSpacesInTheSameBlock(): void
    {
        $css = self::CSS.'p {width:15ch;text-align:right} span {white-space:pre-wrap}';
        $pages = $this->pages('<p>Next   <span>stop  Main </span>St</p>', $css, '@page {margin:0}');
        self::assertSame([[['Next stop  ', 72, 18], ['Main St', 96, 42]]], $this->lines($pages));
    }

    public function testTheFirstLineCanContainOnlyHangingSpaces(): void
    {
        $css = self::CSS.'p {width:10ch;letter-spacing:1px;text-align:right;white-space:pre-wrap}';
        $pages = $this->pages('<p>          AAA BBB CCC D</p>', $css, '@page {margin:0}');
        self::assertSame([[['          ', 120, 18], ['AAA BBB ', 30, 42], ['CCC D', 56, 66]]], $this->lines($pages));
    }

    public function testLongParagraphsStillStream(): void
    {
        $text = str_repeat('ABC ', 100000).'Z';
        $lines = (new LineBreaker(Font::Courier, 20))->wrap($text, 48, false, wrapStyle: 'balance');
        memory_reset_peak_usage();
        $before = memory_get_usage();
        self::assertSame('ABC', $lines->current()[0]);
        self::assertLessThan(1024 * 1024, memory_get_peak_usage() - $before);
    }
}
