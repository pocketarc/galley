<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\DeferredLabel;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class SharedMarginTitleTest extends OpeningMarginTestCase
{
    #[TestWith(['1.5%', '1.5%', ''])]
    #[TestWith(['2%', '2%', ''])]
    #[TestWith(['2%', '5%', ''])]
    #[TestWith(['2%', '2%', 'Cover', 'max-width:50px'])]
    #[TestWith(['10%', '10%', ''])]
    #[TestWith(['20%', '20%', 'Cover'])]
    #[TestWith(['1.5%', '1.5%', '', '', 'center'])]
    #[TestWith(['5%', '5%', '', '', 'center'])]
    #[TestWith(['10%', '10%', '', '', 'center'])]
    #[TestWith(['30%', '30%', 'Cover', '', 'center', ''])]
    public function testNeighboringIndentsNeedCompatibleWidths(
        string $left, string $other, string $page, string $style = '', string $position = 'right',
        ?string $longer = null,
    ): void {
        $rules = '@top-left {content:"X" string(title);text-indent:'.$left.';'.$style.'}'
            .'@top-'.$position.' {content:"X" string(title);text-indent:'.$other.';'.$style.'}';
        $this->assertOpeningMargins($rules, $page, section: self::SHORT_TITLE);
        $this->assertOpeningMargins($rules, $longer ?? $page);
    }

    #[TestWith(['2.5%', '20px', ''])]
    #[TestWith(['2%', '20px', 'Cover'])]
    #[TestWith(['2.5%', '40px', 'Cover'])]
    public function testTheWiderSideDeterminesTheSpaceForTheCenter(string $indent, string $cap, string $page): void
    {
        $this->assertOpeningMargins('@top-left {width:30px;content:"X"} @top-center {content:"X";text-indent:'.$indent.'}'
            .'@top-right {content:string(title);max-width:'.$cap.';font-size:2px}', $page);
    }

    #[TestWith(['5.0000000001%', ''])]
    #[TestWith(['4.9999999999%', ''])]
    #[TestWith(['5.000000000000001%', ''])]
    #[TestWith(['5%', 'Cover'])]
    public function testBothIndentsMustResolveExactly(string $indent, string $page): void
    {
        $this->assertOpeningMargins('@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:"Y" string(title);font:10px Courier;text-indent:'.$indent.'}', $page);
    }

    #[TestWith(['left', 'XX', 'X', ''])]
    #[TestWith(['right', 'XX', 'X', ''])]
    #[TestWith(['left', 'XX', 'X', '', 'Helvetica'])]
    #[TestWith(['left', 'X', 'XX', 'Cover'])]
    #[TestWith(['right', 'X', 'XX', 'Cover'])]
    public function testBothLabelsIncludeTheSameUnfinishedTitle(
        string $side, string $first, string $second, string $page, string $font = 'Courier',
    ): void {
        $other = $side === 'left' ? 'right' : 'left';
        $this->assertOpeningMargins('@top-'.$side.' {content:"'.$first.'" string(title);font:10px '.$font.';text-indent:2%}'
            .'@top-'.$other.' {content:"'.$second.'" string(title);font:10px '.$font.';text-indent:5%}', $page);
    }

    #[TestWith(['left', '2.5%', '10%', ''])]
    #[TestWith(['right', '2.5%', '10%', ''])]
    #[TestWith(['left', '2%', '5%', '', 'letter-spacing:1px'])]
    #[TestWith(['left', '2%', '45%', ''])]
    #[TestWith(['left', '2%', '5%', 'Cover'])]
    #[TestWith(['right', '2%', '5%', 'Cover'])]
    public function testAProportionalSplitNeedsAWholeNumberOfGlyphs(
        string $side, string $first, string $second, string $page, string $style = '',
    ): void {
        $other = $side === 'left' ? 'right' : 'left';
        $rules = '@top-'.$side.' {content:"XXXXX";font:10px Courier;text-indent:'.$first.'}'
            .'@top-'.$other.' {content:"Y" string(title);font:10px Courier;text-indent:'.$second.';'.$style.'}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    public function testAWidthLimitCanOverrideTheOrderOfLabelsWithASharedTitle(): void
    {
        $rules = '@top-left {content:"XX" string(title);font:10px Courier;text-indent:2%;max-width:50px}'
            .'@top-right {content:"X" string(title);font:10px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, 'Cover');
        $this->assertOpeningMargins($rules, 'Cover', complete: true);
    }

    #[TestWith(['"XXXXX"', '2.5%', '"Y" string(title)', '10%', ''])]
    #[TestWith(['"XXX"', '10%', 'string(title)', '2%', 'Cover'])]
    public function testACenteredTitleNeedsAnAttainableShare(
        string $side, string $first, string $center, string $second, string $page,
    ): void {
        $rules = '@top-left {content:'.$side.';font:10px Courier;text-indent:'.$first.'}'
            .'@top-center {content:'.$center.';font:10px Courier;text-indent:'.$second.'}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith(['left', 'XXXXX', ''])]
    #[TestWith(['right', 'XXXXX', ''])]
    #[TestWith(['left', 'XXX', 'Cover'])]
    #[TestWith(['right', 'XXXX', 'Cover'])]
    public function testTheHeavierSideLimitsTheCenterWidth(string $side, string $text, string $page): void
    {
        $other = $side === 'left' ? 'right' : 'left';
        $rules = '@top-'.$side.' {content:"XXXX";font:10px Courier;text-indent:2.5%}'
            .'@top-center {content:"Y" string(title);font:5px Courier;text-indent:10%}'
            .'@top-'.$other.' {content:"'.$text.'";font:10px Courier}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith(['YY', '10px', ''])]
    #[TestWith(['Y', '5px', 'Cover'])]
    public function testTheCenterAndTheOtherSideNeedTheSameTitleLength(string $prefix, string $size, string $page): void
    {
        $rules = '@top-left {content:"XXXX";font:10px Courier;text-indent:2.5%}'
            .'@top-center {content:"'.$prefix.'" string(title);font:5px Courier;text-indent:10%}'
            .'@top-right {content:"X" string(title);font:'.$size.' Courier}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith(['"X" string(title) "X" string(title) "X"', 'font:5px Courier', ''])]
    #[TestWith(['counter(page) string(title) "X" string(title) "X"', 'font:5px Courier', ''])]
    #[TestWith(['counter(page) string(title) "X" string(title)', 'font:5px Courier', 'Cover'])]
    #[TestWith(['"X" string(title) counter(page) string(title) "X"', 'font:5px Courier', ''])]
    #[TestWith(['counter(pages, symbols(cyclic "X" "Y")) string(title) "X" string(title) "X"', 'font:5px Courier', ''])]
    #[TestWith(['"X" string(title) counter(pages, symbols(cyclic "X" "Y")) string(title) "X"', 'font:5px Courier', ''])]
    #[TestWith(['counter(pages, symbols(cyclic "X" "")) string(title) "X" string(title) "X"', 'font:5px Courier', 'Cover'])]
    #[TestWith(['string(title) counter(pages, symbols(cyclic " " "  ")) string(title)', 'font:5px Courier', ''])]
    #[TestWith(['string(title) counter(pages, symbols(cyclic " " "")) string(title) "XX"', 'font:5px Courier', 'Cover'])]
    #[TestWith(['string(title) " X " string(title)', 'font:5px Courier', ''])]
    #[TestWith(['string(title) " " string(title)', 'font:5px Courier', ''])]
    #[TestWith(['string(title) "XX" string(title)', 'font:5px Courier', 'Cover'])]
    #[TestWith(['"XX " string(title) string(title) string(title) string(title)', 'font:5px Courier', ''])]
    #[TestWith(['"XX " string(title, first) string(title, start) string(title, last) string(title)', 'font:5px Courier', ''])]
    #[TestWith(['"X " string(title) string(title)', 'font:5px Courier', 'Cover'])]
    #[TestWith(['"X" string(title) "X" string(title) "X"', 'font:5px Courier;word-spacing:1px', ''])]
    #[TestWith(['"XX" string(title) "X" string(title) "XXX"', 'font:5px Courier;word-spacing:-3px', 'Cover'])]
    #[TestWith(['"X" string(title) "X" string(title)', 'font:5px Courier', 'Cover'])]
    #[TestWith(['"X" string(title)', 'font:10px Courier;letter-spacing:2px;word-spacing:1px', ''])]
    #[TestWith(['"X" string(title)', 'font:10px Courier;letter-spacing:2px;word-spacing:-5px', 'Cover'])]
    public function testTheTitleMustContributeAnAttainableWidth(string $content, string $style, string $page): void
    {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:'.$content.';'.$style.';text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith(['"X" content() "X" content() "X"', ''])]
    #[TestWith(['"X" content() "X" content()', 'Cover'])]
    #[TestWith(['content() " " content()', ''])]
    #[TestWith(['content() " " content() "X"', 'Cover'])]
    #[TestWith(['"X" content() content() "X"', 'Cover'])]
    #[TestWith(['counter(pages, symbols(cyclic "X" "Y")) content() "X" content() "X"', ''])]
    #[TestWith(['"X" content() counter(pages, symbols(cyclic "X" "")) content() "X"', 'Cover'])]
    #[TestWith(['content(), other content()', '', '"X" string(title) "X" string(other) "X"'])]
    public function testRepeatedPassagesInRunningTitles(string $title, string $page, string $content = 'string(title)'): void
    {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:'.$content.';font:5px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page, title: $title);
        $this->assertOpeningMargins($rules, $page, complete: true, title: $title);
    }

    #[TestWith(['"X" string(title)', 'string(title)', ''])]
    #[TestWith(['string(title) "X"', 'string(title)', ''])]
    #[TestWith(['string(title)', '"X" string(title)', 'Cover'])]
    public function testOnlyOneCopyHasFixedText(string $left, string $right, string $page): void
    {
        $rules = '@top-left {content:'.$left.';font:10px Courier;text-indent:2%}'
            .'@top-right {content:'.$right.';font:10px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith([5, ''])]
    #[TestWith([3, 'Cover'])]
    public function testBothLabelsNeedTheSameNumberOfSpaces(int $spacing, string $page): void
    {
        $rules = '@top-left {content:string(title);font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%;word-spacing:'.$spacing.'px}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    public function testOnlyOneCopyChangesTheCapitalizationOfItsSuffix(): void
    {
        $label = 'content:string(title) "i " string(title) "X";text-transform:capitalize;';
        $rules = '@top-left {'.$label.'font:5px Times;word-spacing:2px;text-indent:2%}'
            .'@top-right {'.$label.'font:6px Times;letter-spacing:1px;text-indent:5%}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">.</p></section>';
        $this->assertOpeningMargins($rules, 'Cover', section: $section);
        $this->assertOpeningMargins($rules, 'Cover', complete: true, section: $section);
    }

    #[TestWith(['"0000"', '11px Times', '" "', '4px Courier', 'Cover'])]
    #[TestWith(['"XXXXX"', '10px Helvetica', '" X "', '10px Helvetica', ''])]
    public function testRepeatedTitlesShareWordBoundariesAtBothEndsOfALabel(
        string $text, string $left, string $separator, string $right, string $page,
    ): void {
        $rules = '@top-left {content:'.$text.';font:'.$left.';text-indent:2%}'
            .'@top-right {content:string(title) '.$separator.' string(title);font:'.$right.';'
            .'text-transform:capitalize;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith([5, ''])]
    #[TestWith([12, 'Cover'])]
    #[TestWith([5, '', 2, 1])]
    #[TestWith([5, '', 1, 1])]
    #[TestWith([11, '', 1, 1])]
    #[TestWith([12, 'Cover', 1, 1, ''])]
    #[TestWith([12, 'Cover', 5, 6])]
    public function testTheSameTitleScalesWithTheFont(
        int $size, string $page, int $leftSpacing = 0, int $rightSpacing = 0, ?string $complete = null,
    ): void {
        $rules = '@top-left {content:string(title);font:10px Helvetica;text-indent:2%;letter-spacing:'.$leftSpacing.'px}'
            .'@top-right {content:string(title);font:'.$size.'px Helvetica;text-indent:5%;letter-spacing:'.$rightSpacing.'px}';
        $this->assertOpeningMargins($rules, $page, section: self::SHORT_TITLE);
        $this->assertOpeningMargins($rules, $complete ?? $page);
        $this->assertOpeningMargins($rules, $complete ?? $page, complete: true);
    }

    #[TestWith(['XXXXi..', ''])]
    #[TestWith(['XXXX...', 'Cover'])]
    #[TestWith(['XXXX.i', 'Cover'])]
    public function testAChangedSuffixNeedsAnAttainableContinuation(string $prefix, string $page): void
    {
        $rules = '@top-left {content:"XXXXX";font:10px Helvetica;text-indent:2%}'
            .'@top-right {content:"'.$prefix.'" string(title) "i";font:10px Helvetica;text-transform:capitalize;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page, section: self::SHORT_TITLE);
        $this->assertOpeningMargins($rules, '');
        $this->assertOpeningMargins($rules, '', complete: true);
    }

    public function testFirstAndLastShareTheOnlyUnseenAssignment(): void
    {
        $html = <<<'HTML'
            <style>
                @page {size:120px 140px;margin:40px 0 0}
                @page Cover {
                    size:110px 140px;
                    @top-left {content:"X" string(title, first);font:10px Courier;text-indent:2%}
                    @top-right {content:"X" string(title, last);font:10px Courier;text-indent:5%}
                }
                div {page:Cover;border-top:solid calc(12px - 10vw)}
                p {string-set:title content();padding-left:5vw}
            </style>
            <div></div><p>A</p>
            HTML;

        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['first', 'last'])]
    #[TestWith(['start', 'last'])]
    #[TestWith(['first', 'start'])]
    public function testReferencesToTheSameAssignmentHaveEqualWidths(string $left, string $right): void
    {
        $rules = '@top-left {content:"X" string(title, '.$left.');font:10px Courier;text-indent:2%}'
            .'@top-right {content:"X" string(title, '.$right.');font:10px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, '');
        $this->assertOpeningMargins($rules, '', complete: true);
    }

    #[TestWith([10, ''])]
    #[TestWith([6, 'Cover'])]
    public function testLabelsCanUseDifferentNumbersOfCopies(int $size, string $page): void
    {
        $rules = '@top-left {content:string(title);font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title) string(title);font:'.$size.'px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith(['string(title)', 5, ''])]
    #[TestWith(['string(title)', 10, 'Cover'])]
    #[TestWith(['string(title) string(title)', 5, 'Cover'])]
    #[TestWith(['"X" string(title)', 10, ''])]
    public function testBothEdgesNeedTheSameTitle(string $bottom, int $size, string $page): void
    {
        $left = ' {content:"XXXXX";font:10px Courier;text-indent:2%}';
        $rules = '@top-left'.$left.'@bottom-left'.$left
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%}'
            .'@bottom-right {content:'.$bottom.';font:'.$size.'px Courier;text-indent:5%}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">AA</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    #[TestWith(['width:30px;text-align:right;text-indent:-6px', ''])]
    #[TestWith(['width:30px;text-align:right;text-indent:-36px', ''])]
    #[TestWith(['width:30px;text-align:right;text-indent:-100px', ''])]
    #[TestWith(['width:36px;text-align:right;text-indent:-100px', 'Cover'])]
    #[TestWith(['width:30px;text-align:right;text-indent:-6px;margin-right:-30px', ''])]
    #[TestWith(['width:36px;text-align:right;text-indent:-6px;margin-right:-36px', 'Cover'])]
    #[TestWith(['width:30px;text-align:right;text-indent:-6px;padding-left:3px;border-left:2px solid', ''])]
    #[TestWith(['width:30px;text-align:right;text-indent:-6px;padding-left:3px;border-left:3px solid', 'Cover'])]
    #[TestWith(['width:30px;text-align:right;text-indent:-20%', ''])]
    #[TestWith(['width:30px;text-align:center;text-indent:-6px', ''])]
    #[TestWith(['width:36px;text-align:center;text-indent:-6px', ''])]
    #[TestWith(['width:42px;text-align:center;text-indent:-6px', 'Cover'])]
    #[TestWith(['width:36px;text-align:right;text-indent:-6px', 'Cover'])]
    #[TestWith(['width:30px;text-align:right;text-indent:-6px;padding-left:6px', 'Cover'])]
    #[TestWith(['width:30px;text-align:right;text-indent:-6px;margin-left:5px', ''])]
    #[TestWith(['width:30px;text-align:right;text-indent:-6px;margin-left:6px', 'Cover'])]
    #[TestWith(['width:30px;text-align:right;text-align-last:center;text-indent:-6px', ''])]
    #[TestWith(['width:30px;text-align:right;text-indent:calc(-10% - 3px)', ''])]
    #[TestWith(['width:20px', ''])]
    #[TestWith(['max-width:35px', ''])]
    #[TestWith(['width:36px', 'Cover'])]
    #[TestWith(['width:20px', '', '20px Helvetica'])]
    #[TestWith(['width:40px', 'Cover', '20px Helvetica', '', '', ''])]
    #[TestWith(['width:50px', 'Cover', '20px Helvetica'])]
    #[TestWith(['width:20px', '', '10px Courier', 'min-width:50px'])]
    #[TestWith(['width:35px', '', '10px Courier', 'min-width:50px'])]
    #[TestWith(['width:36px', 'Cover', '10px Courier', 'min-width:50px'])]
    #[TestWith(['width:20px', '', '10px Courier', '', 'max-width:60px'])]
    #[TestWith(['width:20px', 'Cover', '10px Courier', 'max-width:50px', '', ''])]
    #[TestWith(['width:20px', 'Cover', '10px Courier', '', 'min-width:60px', ''])]
    public function testTheSameTitleMustFitAFixedBoxOnAnotherEdge(
        string $width, string $page, string $font = '10px Courier', string $left = '', string $right = '', ?string $complete = null,
    ): void {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%;'.$left.'}'
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%;'.$right.'}'
            .'@bottom-left {content:string(title);font:'.$font.';'.$width.'}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">AA</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $complete ?? $page, complete: true, section: $section);
    }

    #[TestWith(['right', '"XXXXXXXXXX"', 20, ''])]
    #[TestWith(['right', '"XXXXXXXXXX"', 14, ''])]
    #[TestWith(['right', '"XXXXXXXXXX"', 13, 'Cover'])]
    #[TestWith(['center', '"XXXXX"', 14, ''])]
    #[TestWith(['center', '"XXXXX"', 13, 'Cover'])]
    #[TestWith(['right', 'string(title)', 21, ''])]
    #[TestWith(['right', 'string(title)', 20, 'Cover'])]
    public function testTheTitleMustFitAlongsideAnUnindentedNeighbor(
        string $position, string $neighbor, int $size, string $page,
    ): void {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%}'
            .'@bottom-left {content:'.$neighbor.';font:10px Courier}'
            .'@bottom-'.$position.' {content:string(title);font:'.$size.'px Courier}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">AA</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    #[TestWith(['min-width:50px', 15, ''])]
    #[TestWith(['max-width:50px', 5, ''])]
    #[TestWith(['min-width:50px', 5, ''])]
    #[TestWith(['min-width:50px', 10, 'Cover'])]
    #[TestWith(['max-width:50px', 15, 'Cover'])]
    public function testAClampedSplitStillBoundsTheOtherEdge(string $limit, int $size, string $page): void
    {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%;'.$limit.'}'
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%}'
            .'@bottom-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@bottom-right {content:string(title);font:'.$size.'px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, '', complete: true);
    }

    #[TestWith(['left', 'min-width:40px', '', ''])]
    #[TestWith(['right', '', 'max-width:30px', ''])]
    #[TestWith(['right', 'min-width:40px', '', '', '@top-left {content:"X";font:10px Courier}'])]
    #[TestWith(['left', 'max-width:40px', '', 'Cover'])]
    #[TestWith(['right', '', 'min-width:30px', 'Cover'])]
    public function testAClampedSideCanLimitTheCenteredTitle(
        string $side, string $limit, string $center, string $page, string $opposite = '',
    ): void {
        $rules = '@top-'.$side.' {content:"XXXXXX";font:10px Courier;text-indent:2.5%;'.$limit.'}'
            .'@top-center {content:string(title);font:10px Courier;text-indent:10%;'.$center.'}'
            .'@bottom-left {content:string(title);font:10px Courier;width:20px}'.$opposite;
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, '', complete: true);
    }

    #[TestWith(['"XXXX"', ''])]
    #[TestWith(['""', 'Cover'])]
    public function testAddingAnotherTitlePreservesTheSharedPassage(string $separator, string $page): void
    {
        $rules = '@top-left {content:string(title, first);font:5px Courier;text-indent:2%}'
            .'@top-right {content:string(title, first) '.$separator.' string(title, last);font:5px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith([12, 'Cover'])]
    #[TestWith([5, ''])]
    public function testOnlyTheSecondSplitCanFitBothEdges(int $size, string $page): void
    {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:20%}'
            .'@top-right {content:string(title);font:10px Courier}'
            .'@bottom-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@bottom-right {content:string(title);font:'.$size.'px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    public function testSeparateEdgesCanUseDifferentAssignments(): void
    {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title, first);font:10px Courier;text-indent:5%}'
            .'@bottom-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@bottom-right {content:string(title, last);font:5px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, 'Cover', section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith(['X', ''])]
    #[TestWith(['XX', 'Cover'])]
    public function testEachAssignmentCanRepeatWithinOneLabel(string $suffix, string $page): void
    {
        $pair = '"X" string(title, first) "X" string(title, last) ';
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:'.$pair.$pair.'"'.$suffix.'";font:2px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    public function testDifferentAssignmentsCanStartWithTheSameText(): void
    {
        $rules = '@top-left {content:"XXXXX" string(title, last);font:5px Courier;text-indent:2%}'
            .'@top-right {content:"XXXXX" string(title, first);font:5px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, 'Cover', section: $section);
        $this->assertOpeningMargins($rules, 'Cover', complete: true, section: $section);
    }

    #[TestWith(['!', ''])]
    #[TestWith(['!', '', '====M'])]
    #[TestWith(['!', 'Cover', 'I0==X'])]
    #[TestWith(['I', 'Cover'])]
    #[TestWith(['i', 'Cover'])]
    public function testCapitalizationDependsOnWhereTheTitleStopped(string $first, string $page, string $prefix = 'XXXX...'): void
    {
        $rules = '@top-left {content:"XXXXX";font:10px Helvetica;text-indent:2%}'
            .'@top-right {content:"'.$prefix.'" string(title);font:10px Helvetica;text-transform:capitalize;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page, section: str_replace('<p>i</p>', '<p>'.$first.'</p>', self::SHORT_TITLE));
        $section = '<section><div></div><p>'.$first.'</p><p>i</p><p class="late">A</p></section>';
        $this->assertOpeningMargins($rules, '', section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith(['uppercase', '"XXXX..."', ''])]
    #[TestWith(['uppercase', '"xgg"', 'Cover'])]
    #[TestWith(['lowercase', '"M"', '', 'CM', 'letter-spacing:1px'])]
    #[TestWith(['lowercase', '"a==w"', 'Cover'])]
    #[TestWith(['capitalize', '\'XXXXX"\'', ''])]
    #[TestWith(['capitalize', '"I==M"', 'Cover'])]
    public function testTheRemainingWidthMustFitTheTransformedGlyphs(
        string $transform, string $prefix, string $page, string $left = 'XXXXX', string $style = '',
    ): void {
        $rules = '@top-left {content:"'.$left.'";font:10px Helvetica;text-indent:2%}'
            .'@top-right {content:'.$prefix.' string(title);font:10px Helvetica;text-indent:5%;'
            .'text-transform:'.$transform.';'.$style.'}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith(['left', '2%', ''])]
    #[TestWith(['right', '2%', ''])]
    #[TestWith(['left', '30%', 'Cover'])]
    #[TestWith(['left', '2%', 'Cover', 'max-width:30px'])]
    #[TestWith(['right', '2%', 'Cover', '', 'min-width:50px'])]
    public function testTheCenterAndOneSideHaveMatchingWeights(
        string $side, string $indent, string $page, string $sideLimit = '', string $centerLimit = '',
    ): void {
        $other = $side === 'left' ? 'right' : 'left';
        $rules = '@top-'.$side.' {content:"X" string(title);'.$sideLimit.'}'
            .'@top-center {content:"X" string(title);text-indent:'.$indent.';'.$centerLimit.'}'
            .'@top-'.$other.' {content:"Y"}';
        $this->assertOpeningMargins($rules, $page, section: self::SHORT_TITLE);
        $this->assertOpeningMargins($rules, '');
    }

    public function testTheCenterMinimumCanReleaseASideFromItsMaximum(): void
    {
        $rules = '@top-left {content:"X" string(title);font:2px Courier;max-width:45px;text-indent:2.5%}'
            .'@top-center {content:"X" string(title);font:2px Courier;min-width:30px;text-indent:10%}'
            .'@top-right {content:"YYYY";font:10px Courier;max-width:32px}';
        $this->assertOpeningMargins($rules, 'Cover');
        $this->assertOpeningMargins($rules, 'Cover', complete: true);
    }

    #[TestWith(['left', 'YYYYYYY', ''])]
    #[TestWith(['right', 'YYYYYYY', ''])]
    #[TestWith(['left', 'Y', 'Cover'])]
    #[TestWith(['left', 'YYYYYYY', 'Cover', 'min-width:50px', '', ''])]
    #[TestWith(['right', 'YYYYYYY', 'Cover', '', 'max-width:60px', ''])]
    public function testKnownTextLimitsTheOtherLabelsShare(
        string $side, string $prefix, string $page, string $limit = '', string $otherLimit = '',
        ?string $longer = null,
    ): void {
        $other = $side === 'left' ? 'right' : 'left';
        $rules = '@top-'.$side.' {content:"XXXXX";font:10px Courier;text-indent:2%;'.$limit.'}'
            .'@top-'.$other.' {content:"'.$prefix.'" string(title);font:10px Courier;text-indent:5%;'.$otherLimit.'}';
        $this->assertOpeningMargins($rules, $page, section: self::SHORT_TITLE);
        $this->assertOpeningMargins($rules, $longer ?? $page);
    }

    #[TestWith(['left', 6, ''])]
    #[TestWith(['right', 6, ''])]
    #[TestWith(['left', 4, 'Cover'])]
    #[TestWith(['right', 4, 'Cover'])]
    public function testBothSidesMustLeaveRoomForTheCenter(string $fixed, int $count, string $page): void
    {
        $other = $fixed === 'left' ? 'right' : 'left';
        $rules = '@top-'.$fixed.' {content:"X";width:40px}'
            .'@top-center {content:string(title);font:10px Courier;text-indent:10%}'
            .'@top-'.$other.' {content:"'.str_repeat('X', $count).'";font:10px Courier}'
            .'@bottom-left {content:string(title);font:10px Courier;width:20px}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, '', complete: true);
    }

    #[TestWith(['min-width', 'X', ''])]
    #[TestWith(['max-width', 'X', 'Cover'])]
    #[TestWith(['min-width', 'XX', 'Cover'])]
    #[TestWith(['max-width', 'XX', ''])]
    public function testBothWeightsCanChangeAtAWidthLimit(string $limit, string $prefix, string $page): void
    {
        $rules = '@top-left {content:string(title);font:10px Courier;text-indent:2%;'.$limit.':50px}'
            .'@top-right {content:"'.$prefix.'" string(title);font:10px Courier;text-indent:5%}'
            .'@bottom-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@bottom-right {content:string(title);font:10px Courier;text-indent:5%}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">AA</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    #[TestWith(['XXXX', ''])]
    #[TestWith(['XX', 'Cover'])]
    #[TestWith(['XXX', 'Cover'])]
    public function testTwoLabelsShareBothUnfinishedTitles(string $prefix, string $page): void
    {
        $pair = 'string(title, first) string(title, last)';
        $rules = '@top-left {content:'.$pair.';font:5px Courier;text-indent:2%}'
            .'@top-right {content:"'.$prefix.'" '.$pair.';font:5px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith(['left', 60, 'title', ''])]
    #[TestWith(['right', 51, 'title', ''])]
    #[TestWith(['left', 50, 'title', 'Cover'])]
    #[TestWith(['right', 60, 'other', 'Cover'])]
    public function testSideBoxesShareTheSameEmptyTitle(string $edge, int $height, string $second, string $page): void
    {
        $margin = $edge === 'left' ? '40px 0 40px 20px' : '40px 20px 40px 0';
        $css = '@page {size:140px 180px;margin:'.$margin.'} @page Cover {size:130px 180px;'
            .'@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%}'
            .'@'.$edge.'-top {content:string(title);font:5px/'.$height.'px Courier}'
            .'@'.$edge.'-bottom {content:string('.$second.');font:5px/'.$height.'px Courier}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw);string-set:title "iiiiii"} p {padding-left:5vw}';
        $html = '<style>'.$css.'</style><div></div><p>A</p>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        self::assertSame($page, Flow::read(str_replace('5vw', '6px', $html), new Paper())->firstPageName);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith([60, ''])]
    #[TestWith([50, 'Cover'])]
    public function testBothEdgesCanRequireDifferentSideLabelsToHaveText(int $height, string $page): void
    {
        $css = '@page {size:140px 180px;margin:40px 0 40px 20px} @page Cover {size:130px 180px;'
            .'@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%}'
            .'@bottom-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@bottom-right {content:string(other);font:10px Courier;text-indent:5%}'
            .'@left-top {content:string(title);font:5px/'.$height.'px Courier}'
            .'@left-bottom {content:string(other);font:5px/'.$height.'px Courier}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw);string-set:title "iiiiii", other "iiiiii"} p {padding-left:5vw}';
        $html = '<style>'.$css.'</style><div></div><p>A</p>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        self::assertSame($page, Flow::read(str_replace('5vw', '6px', $html), new Paper())->firstPageName);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith([6, 'Cover'])]
    #[TestWith([7, ''])]
    #[TestWith([9, ''])]
    public function testTheOtherEdgeCanChangeWhichSideLimitsTheCenter(int $size, string $page): void
    {
        $rules = '@top-left {content:"XXXX";font:10px Courier;text-indent:2.5%}'
            .'@top-center {content:"XXX";font:10px Courier;text-indent:10%}'
            .'@top-right {content:string(title);font:'.$size.'px Courier}'
            .'@bottom-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@bottom-right {content:string(title);font:10px Courier;text-indent:5%}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">AA</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    #[TestWith([10])]
    #[TestWith([3])]
    #[TestWith([10, 'letter-spacing:1px'])]
    public function testIncompatibleSplitsOfTwoProportionalLabels(int $size, string $spacing = ''): void
    {
        $left = 'content:string(title, first);font:'.$size.'px Helvetica;';
        $right = 'content:string(title, last);font:'.$size.'px Helvetica;';
        $rules = '@top-left {'.$left.'text-indent:2%} @top-right {'.$right.'text-indent:5%}'
            .'@bottom-left {'.$left.'text-indent:5%;'.$spacing.'} @bottom-right {'.$right.'text-indent:2%;'.$spacing.'}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, '', section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith(['X', 'XX', '', ''])]
    #[TestWith(['XX', 'X', 'Cover', 'Cover'])]
    #[TestWith(['XX', 'XX', 'Cover', ''])]
    #[TestWith(['XX', 'XXX', '', ''])]
    public function testBothEdgesCanRequireTheSameTitleAtAWidthLimit(
        string $top, string $bottom, string $page, string $complete,
    ): void {
        $rules = '@top-left {content:string(title);font:5px Courier;text-indent:2%;min-width:50px}'
            .'@top-right {content:"'.$top.'" string(title);font:5px Courier;text-indent:5%}'
            .'@bottom-left {content:string(title);font:5px Courier;text-indent:2%;max-width:50px}'
            .'@bottom-right {content:"'.$bottom.'" string(title);font:5px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $complete, complete: true);
    }

    #[TestWith(['7%', ''])]
    #[TestWith(['5%', 'Cover'])]
    #[TestWith(['10%', 'Cover'])]
    #[TestWith(['7%', 'Cover', 'other'])]
    public function testARequiredTitleActivatesItsIndentOnTheOtherEdge(string $indent, string $page, string $name = 'title'): void
    {
        $css = '@page {size:120px 160px;margin:40px 0 20px} @page Cover {size:110px 160px;'
            .'@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title);font:10px Courier;height:16px}'
            .'@bottom-left {content:"XXXXX";font:10px Courier}'
            .'@bottom-right {content:string('.$name.');font:10px Courier;text-indent:'.$indent.'}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw);string-set:title "iiiiii"} p {padding-left:5vw}';
        $html = '<style>'.$css.'</style><div></div><p>A</p>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        self::assertSame($page, Flow::read(str_replace('5vw', '6px', $html), new Paper())->firstPageName);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(["i i'''", ''])]
    #[TestWith(["i i''", 'Cover'])]
    #[TestWith(['i i A', 'Cover', 'Cover'])]
    #[TestWith(["i i'''", '', '', 'bottom', 'top'])]
    #[TestWith(['i iii', '', '', 'top', 'bottom', 'Times', "i i''"])]
    #[TestWith(["i i''", 'Cover', '', 'top', 'bottom', 'Times', "i i''"])]
    public function testBothFontsMeasureTheSameCharacters(
        string $text, string $page, string $complete = '', string $fixed = 'top', string $variable = 'bottom',
        string $font = 'Courier', string $reference = 'XXXXX',
    ): void {
        $rules = '@'.$fixed.'-left {content:"'.$reference.'";font:10px '.$font.';text-indent:2%}'
            .'@'.$fixed.'-right {content:string(title);font:12px '.$font.';text-indent:5%}'
            .'@'.$variable.'-left {content:"'.$text.'";font:10px Helvetica;text-indent:2%}'
            .'@'.$variable.'-right {content:string(title);font:12px Helvetica;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $complete, complete: true);
    }

    #[TestWith(['XXXX', ''])]
    #[TestWith(['XX', 'Cover'])]
    #[TestWith(['XXX', 'Cover'])]
    #[TestWith([' XXXX', ''])]
    public function testASuffixCannotShortenTheSharedPassages(string $suffix, string $page): void
    {
        $pair = 'string(title, first) string(title, last)';
        $rules = '@top-left {content:'.$pair.';font:5px Courier;text-indent:2%}'
            .'@top-right {content:'.$pair.' "'.$suffix.'";font:5px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith(['min-width', 'min-width', '', ''])]
    #[TestWith(['min-width', 'max-width', 'Cover', ''])]
    #[TestWith(['max-width', 'min-width', 'Cover', 'Cover'])]
    #[TestWith(['max-width', 'max-width', 'Cover', ''])]
    public function testBothRatiosMustHoldForTheSameTwoTitles(
        string $top, string $bottom, string $page, string $complete,
    ): void {
        $rules = '@top-left {content:string(title, first);font:10px Courier;text-indent:2%;'.$top.':50px}'
            .'@top-right {content:string(title, last);font:10px Courier;text-indent:5%}'
            .'@bottom-left {content:string(title, last);font:10px Courier;text-indent:2%;'.$bottom.':50px}'
            .'@bottom-right {content:string(title, first);font:10px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $complete, complete: true, section: $section);
    }

    #[TestWith([30, ''])]
    #[TestWith([35, ''])]
    #[TestWith([36, 'Cover'])]
    #[TestWith([30, '', 'bottom', 'top'])]
    #[TestWith([36, 'Cover', 'bottom', 'top'])]
    public function testAnExactWidthLimitsTheGlyphsInAnotherFont(
        int $width, string $page, string $first = 'top', string $second = 'bottom',
    ): void {
        $rules = '@'.$first.'-left {content:"i i\'\'\'";font:10px Helvetica;text-indent:2%}'
            .'@'.$first.'-right {content:string(title);font:12px Helvetica;text-indent:5%}'
            .'@'.$second.'-left {content:string(title);font:10px Courier;width:'.$width.'px}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, '', complete: true);
    }

    #[TestWith(["i i'''", ''])]
    #[TestWith(["i i 'i", 'Cover'])]
    #[TestWith(["i i'''", '', 'bottom', 'top'])]
    #[TestWith(["i i 'i", 'Cover', 'bottom', 'top'])]
    public function testDifferentWordSpacingStillRequiresTheSameGlyphs(
        string $text, string $page, string $first = 'top', string $second = 'bottom',
    ): void {
        $left = '-left {content:"'.$text.'";font:25px Helvetica;text-indent:2%';
        $right = '-right {content:string(title);font:30px Helvetica;text-indent:5%';
        $rules = '@'.$first.$left.'} @'.$first.$right.'}'
            .'@'.$second.$left.';letter-spacing:1px} @'.$second.$right.';word-spacing:3px}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">\'i</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    #[TestWith([40, ''])]
    #[TestWith([9, 'Cover'])]
    #[TestWith([10, ''])]
    #[TestWith([68, ''])]
    #[TestWith([69, 'Cover'])]
    #[TestWith([58, 'Cover', 'center', 30])]
    #[TestWith([59, '', 'center', 30])]
    #[TestWith([60, '', 'center', 30])]
    public function testTheOtherMarginCanPushIndentedTextOffTheSheet(
        int $indent, string $page, string $neighbor = 'left', int $size = 20,
    ): void {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%}'
            .'@bottom-'.$neighbor.' {content:"X";font:10px Courier}'
            .'@bottom-right {content:string(title);font:'.$size.'px Courier;text-align:left;text-indent:-'.$indent.'px}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">AA</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    #[TestWith(['i ii', 'I I!', ''])]
    #[TestWith(['i ii', 'I Ii', 'Cover'])]
    #[TestWith(['i i i', 'I I I', 'Cover', 'Cover'])]
    #[TestWith(['i i!i', 'I I!I', 'Cover', 'Cover'])]
    #[TestWith(["i i'i", "I I'I", ''])]
    #[TestWith(["i i'i", "I I'i", 'Cover'])]
    #[TestWith(['i ii', 'I I!', '', '', 'bottom', 'top'])]
    #[TestWith(['i i i', 'I I I', 'Cover', 'Cover', 'bottom', 'top'])]
    public function testBothMarginsCapitalizeTheSameContinuation(
        string $plain, string $capitalized, string $page, string $complete = '', string $first = 'top', string $second = 'bottom',
    ): void {
        $rules = '@'.$first.'-left {content:"'.$plain.'";font:10px Helvetica;text-indent:2%}'
            .'@'.$first.'-right {content:string(title);font:12px Helvetica;text-indent:5%}'
            .'@'.$second.'-left {content:"'.$capitalized.'";font:10px Helvetica;text-indent:2%}'
            .'@'.$second.'-right {content:string(title);font:12px Helvetica;text-transform:capitalize;text-indent:5%}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">i</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $complete, complete: true, section: $section);
    }

    public function testDutchInitialsCanSpanTheKnownAndMissingPartsOfATitle(): void
    {
        $html = '<html lang="nl"><style>@page {size:120px 180px;margin:40px 0} @page Cover {size:110px 180px;'
            .'@top-left {content:"i ij";font:10px Helvetica;text-indent:2%}'
            .'@top-right {content:string(title);font:12px Helvetica;text-indent:5%}'
            .'@bottom-left {content:"I IJ";font:10px Helvetica;text-indent:2%}'
            .'@bottom-right {content:string(title);font:12px Helvetica;text-transform:capitalize;text-indent:5%}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)} section {string-set:title content()}'
            .'p {break-before:page} .late {padding-left:5vw}</style>'
            .'<section><div></div><p>i</p><p>i</p><p class="late">A</p></section></html>';
        self::assertSame('Cover', Flow::read($html, new Paper())->firstPageName);
        self::assertSame('', Flow::read(str_replace('lang="nl"', 'lang="en"', $html), new Paper())->firstPageName);
    }

    #[TestWith([12, 15, ''])]
    #[TestWith([12, 16, 'Cover'])]
    #[TestWith([13, 15, 'Cover'])]
    #[TestWith([12, 15, '', 'bottom', 'top'])]
    #[TestWith([12, 16, 'Cover', 'bottom', 'top'])]
    #[TestWith([13, 15, 'Cover', 'bottom', 'top'])]
    #[TestWith([24, 15, '', 'top', 'bottom', 2])]
    #[TestWith([24, 16, 'Cover', 'top', 'bottom', 2])]
    #[TestWith([25, 15, 'Cover', 'top', 'bottom', 2])]
    public function testThreeFontsNeedOneSpellingOfTheTitle(
        int $times, int $bold, string $page, string $first = 'top', string $second = 'bottom', int $copies = 1,
    ): void {
        $rules = '@'.$first.'-left {content:"i iJ";font:10px Helvetica;text-indent:2%}'
            .'@'.$first.'-right {content:string(title);font:12px Helvetica;text-indent:5%}'
            .'@'.$second.'-left {content:'.str_repeat('string(title) ', $copies).';font:10px Times;width:'.$times.'px}'
            .'@'.$second.'-right {content:string(title);font:bold 11px Helvetica;width:'.$bold.'px}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, '', complete: true);
    }

    #[TestWith([16, ''])]
    #[TestWith([15, ''])]
    #[TestWith([14, 'Cover'])]
    #[TestWith([16, '', 'right', 'bottom', 'top'])]
    #[TestWith([14, 'Cover', 'right', 'bottom', 'top'])]
    #[TestWith([10, '', 'center'])]
    #[TestWith([9, 'Cover', 'center'])]
    #[TestWith([10, '', 'center', 'bottom', 'top'])]
    #[TestWith([9, 'Cover', 'center', 'bottom', 'top'])]
    public function testTheSharedSpellingMustLeaveRoomForBothBoxes(
        int $size, string $page, string $neighbor = 'right', string $first = 'top', string $second = 'bottom',
    ): void {
        $rules = '@'.$first.'-left {content:"i i\'\'\'";font:10px Helvetica;text-indent:2%}'
            .'@'.$first.'-right {content:string(title);font:12px Helvetica;text-indent:5%}'
            .'@'.$second.'-left {content:string(title);font:'.$size.'px Courier}'
            .'@'.$second.'-'.$neighbor.' {content:"X" string(title);font:'.$size.'px Courier}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, '', complete: true);
    }

    #[TestWith([6, ''])]
    #[TestWith([5, ''])]
    #[TestWith([4, 'Cover'])]
    #[TestWith([3, ''])]
    #[TestWith([6, '', 'bottom', 'top'])]
    #[TestWith([5, '', 'bottom', 'top'])]
    #[TestWith([4, 'Cover', 'bottom', 'top'])]
    #[TestWith([3, '', 'bottom', 'top'])]
    public function testRepeatedPassagesHaveTheSameLengthsOnBothEdges(
        int $size, string $page, string $first = 'top', string $second = 'bottom',
    ): void {
        $pair = 'string(title, first) string(title, last)';
        $left = '-left {content:"XXXXX";font:10px Courier;text-indent:2%}';
        $rules = '@'.$first.$left.'@'.$first.'-right {content:'.$pair.';font:6px Courier;text-indent:5%}'
            .'@'.$second.$left.'@'.$second.'-right {content:'.$pair.' string(title, last);font:'.$size.'px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith(['', 'Cover'])]
    #[TestWith(['" "', ''])]
    public function testOnlyOneEdgeAddsASpaceBetweenThePassages(string $separator, string $page): void
    {
        $left = '-left {content:"XXXXX";font:10px Courier;text-indent:2%}';
        $rules = '@top'.$left.'@top-right {content:string(title, first) " " string(title, last);font:6px Courier;text-indent:5%}'
            .'@bottom'.$left.'@bottom-right {content:string(title, first) string(title, last) '.$separator.' string(title, last);'
            .'font:5px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    public function testTheCompletedPassagesCanFillBothEdges(): void
    {
        $pair = 'string(title, first) string(title, last)';
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:'.$pair.';font:5px Courier;text-indent:5%}'
            .'@bottom-left {content:"XXXXXX";font:10px Courier;text-indent:2%}'
            .'@bottom-right {content:'.$pair.' string(title, last) "X";font:4px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, 'Cover', section: $section);
        $this->assertOpeningMargins($rules, 'Cover', complete: true, section: $section);
    }

    #[TestWith([1])]
    #[TestWith([32])]
    public function testAdjacentPassagesCollapseTheSameSpacesAsTheCompletedLabel(int $copies): void
    {
        $content = str_repeat('string(first) string(second) ', $copies);
        $html = '<style>@page {@top-left {content:"X " '.$content.'" Y";font:6px Courier}} </style>A';
        $box = Flow::read($html, new Paper())->marginsFor('', 0)['boxes']['top-left'];
        $layout = new MarginLayout(null);
        $label = $layout->openingLabel($box);
        $pending = $layout->openingLabel($box, [null]);
        $partial = $label->withTitles(['first first' => $pending, 'second first' => $pending]);
        [, , $known, , $case] = $partial->measure(1);
        $pattern = $partial->titlePattern($case);
        $values = ['empty' => '', 'space' => ' ', 'text' => 'i', 'leading' => ' i', 'trailing' => 'i ', 'both' => ' i '];
        foreach ($values as $first => $left) {
            foreach ($values as $second => $right) {
                $complete = $label->withTitles([
                    'first first' => $layout->openingLabel($box, [$left]),
                    'second first' => $layout->openingLabel($box, [$right]),
                ]);
                $extra = DeferredLabel::additionalSpaces($pattern, ['first first' => $first, 'second first' => $second]);
                self::assertSame($complete->measure(1)[2], $known + $extra);
            }
        }
    }

    #[TestWith(['X', 'X', ''])]
    #[TestWith(['XX', 'XX', ''])]
    #[TestWith(['XXX', 'XXX', 'Cover'])]
    #[TestWith(['X', 'XX', 'Cover'])]
    #[TestWith(['XX', 'X', 'Cover'])]
    #[TestWith(['XX', 'XXXX', 'Cover'])]
    #[TestWith(['X', 'X', '', 'bottom', 'top'])]
    #[TestWith(['XXX', 'XXX', 'Cover', 'bottom', 'top'])]
    public function testEachRepeatedPassageNeedsAWholeNumberOfCharacters(
        string $one, string $two, string $page, string $first = 'top', string $second = 'bottom',
    ): void {
        $pair = 'string(title, first) " " string(title, last)';
        $left = '-left {content:"XXXXX";font:10px Courier;text-indent:2%}';
        $right = ';font:1px/2px Courier;text-indent:5%}';
        $rules = '@'.$first.$left.'@'.$first.'-right {content:string(title, first) " " '.$pair.' " '.$one.'"'.$right
            .'@'.$second.$left.'@'.$second.'-right {content:'.$pair.' " " string(title, last) " '.$two.'"'.$right;
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith(['X', 'XX', ''])]
    #[TestWith(['XX', 'X', ''])]
    #[TestWith(['X', 'X', 'Cover'])]
    #[TestWith(['XX', 'XX', 'Cover'])]
    #[TestWith(['X', 'XX', '', 'start'])]
    #[TestWith(['X', 'X', 'Cover', 'start'])]
    #[TestWith(['X', 'XX', '', 'first', 'oblique '])]
    #[TestWith(['X', 'X', 'Cover', 'first', 'oblique '])]
    public function testIdenticalLabelsCapitalizeBothSuffixesTheSameWay(
        string $top, string $bottom, string $page, string $position = 'first', string $style = '',
    ): void {
        $right = static fn (string $source, string $face = '') =>
            '-right {content:string(title, '.$source.') "i " string(title, last) "i";'
            .'font:'.$face.'12px Helvetica;text-transform:capitalize;text-indent:5%}';
        $left = ';font:10px Helvetica;text-indent:2%}';
        $rules = '@top-left {content:"I Ii I Ii'.$top.'"'.$left.'@top'.$right('first')
            .'@bottom-left {content:"I Ii I Ii'.$bottom.'"'.$left.'@bottom'.$right($position, $style);
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith(['X', ''])]
    #[TestWith(['XXX', 'Cover'])]
    public function testLongPassagesCanStillMeetBothCharacterCounts(string $suffix, string $page): void
    {
        $left = '-left {content:"'.str_repeat('X', 500).'";font:16px Courier;text-indent:0.02%}';
        $pair = 'string(title, first) " " string(title, last)';
        $end = ' " '.$suffix.'";font:1px/2px Courier;text-indent:0.05%}';
        $css = '@page {size:12000px 180px;margin:40px 0} @page Cover {size:11000px 180px;'
            .'@top'.$left.'@top-right {content:string(title, first) " " '.$pair.$end
            .'@bottom'.$left.'@bottom-right {content:'.$pair.' " " string(title, last)'.$end.'}'
            .'div {page:Cover;border-top:solid calc(12px - 0.1vw)} section {string-set:title content()}'
            .'p {break-before:page} .late {padding-left:0.05vw}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $html = '<style>'.$css.'</style>'.$section;
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        self::assertSame('', Flow::read(str_replace('0.05vw', '6px', $html), new Paper())->firstPageName);
    }
}
