<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FirstPageBorderCycleTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:120px 100px; margin:0}';

    #[TestWith([201, 0, false])]
    #[TestWith([101, 0, false])]
    #[TestWith([100, 0, false])]
    #[TestWith([99, 0, true])]
    #[TestWith([151, 50, false])]
    #[TestWith([149, 50, true])]
    public function testFractionalPaddingCanFillTheSpaceLeftAfterSwappingBorders(
        int $cover, int $border, bool $cycle,
    ): void {
        $css = '@page {size:'.(100 + $border).'px 50px;margin:0;border-right:solid calc('.$border.'px)}'
            .'@page Cover {size:'.$cover.'px 100px;border-right:none}'
            .'div {height:12px;box-sizing:border-box;padding-top:10vh;padding-bottom:1vw;border-top:solid calc(2vh)}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        if ($cycle) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('fixed border width');
        }
        $html = '<style>'.$css.'</style><div></div>';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertEquals([new Paper(100 + $border, 50, 0, borderRightPx: $border)], Pdf::html($html)->papers);
    }

    public function testFractionalPaddingDoesNotHideABorderDependentCycle(): void
    {
        $css = '@page {size:100px 80px;margin:0} @page Cover {size:101px 100px}'
            .'div {height:11px;box-sizing:border-box;padding-top:1vw;border-top:solid 1px;border-bottom:double 10vh}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><div></div>');
    }

    #[TestWith([139, false])]
    #[TestWith([140, true])]
    #[TestWith([141, true])]
    public function testACoverBorderCanFillTheRemainingSpaceOnTheReplacementSheet(int $width, bool $cycle): void
    {
        $css = '@page {size:120px 80px;margin:0} @page Cover {size:'.$width.'px 100px}'
            .'div {height:10px;box-sizing:border-box;padding-top:10vh;border-top:solid calc(10vw - 12px)}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        if ($cycle) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('fixed border width');
        }
        $html = '<style>'.$css.'</style><div></div>';
        self::assertEquals([new Paper(120, 80, 0)], Pdf::html($html)->papers);
    }

    #[TestWith(['50%', '4px', true])]
    #[TestWith(['50%', '5vh', false])]
    #[TestWith(['5vw', '4px', true])]
    #[TestWith(['5vw', '5vh', false])]
    public function testAProjectedHeightCanLeaveLessThanOnePixelOfSpace(string $height, string $padding, bool $cycle): void
    {
        $css = '@page {size:140px 80px;margin:0} @page Cover {size:110px 100px}'
            .'section {height:10vw} div {height:'.$height.';box-sizing:border-box;padding-top:'.$padding.';'
            .'border-top:solid calc(5vh - 3px)} div::before {content:"";display:block;page:Cover;height:100%}';
        if ($cycle) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('fixed border width');
        }
        $html = '<style>'.$css.'</style><section><div></div></section>';
        self::assertEquals([new Paper(140, 80, 0)], Pdf::html($html)->papers);
    }

    #[TestWith(['border-block:calc(5vw) solid', 'min-height:100%'])]
    #[TestWith(['border-bottom:double calc(10vi)', 'height:50%'])]
    #[TestWith(['border-top:solid 10vw', 'height:100%'])]
    public function testAParentBorderCanMakeTheFirstPageDependOnTheChildsHeight(string $border, string $height): void
    {
        $css = self::SHEET.'@page Label {size:160px 100px} div {height:16px;box-sizing:border-box;'.$border.'}'
            .'em::before {content:"";display:block;page:Label;'.$height.'}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><div><em></em></div>');
    }

    public function testAFirstPageCycleCanPassThroughMultiplePercentageHeights(): void
    {
        $css = self::SHEET.'@page Label {size:160px 100px} html {height:16px;box-sizing:border-box;'
            .'border-block:solid calc(5vw)} body, section {height:100%} div {height:50%;page:Label}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><section><div></div></section>');
    }

    public function testOppositeBorderChangesOnDifferentAncestorsCanCauseACycle(): void
    {
        $css = self::SHEET.'@page Label {size:160px 100px}'
            .'section {height:24px;box-sizing:border-box;border-top:solid calc(14px - 5vw)}'
            .'div {height:50%;box-sizing:border-box;border-top:solid calc(5vw + 1px)}'
            .'p {page:Label;height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><section><div><p></p></div></section>');
    }

    #[TestWith([120, 120, 'height:10vh;padding-block:4px', ''])]
    #[TestWith([120, 120, 'height:10vh;padding-block:4px', 'height:100%'])]
    #[TestWith([120, 120, 'height:20vh', 'height:50%;padding-block:4px'])]
    #[TestWith([130, 115, 'height:20vh', 'height:50%;padding-block:4px'])]
    public function testChangingAPositiveHeightDoesNotChangeTheFirstRow(
        int $width, int $height, string $size, string $nested,
    ): void
    {
        $css = '@page {size:'.$width.'px '.$height.'px;margin:0} @page Label {size:100px 80px}'
            .'div {box-sizing:border-box;border-top:solid calc(10vw - 10px);'.$size.'}'
            .'section {box-sizing:border-box;'.$nested.'}'
            .($nested === '' ? 'div' : 'section').'::before {content:"";display:block;page:Label;min-height:100%}';
        $body = $nested === '' ? '<div></div>' : '<div><section></section></div>';
        $html = '<style>'.$css.'</style>'.$body;
        self::assertEquals([new Paper($width, $height, 0)], Pdf::html($html)->papers);
    }

    public function testAnAncestorBorderCanLeaveNoRoomForAPercentageHeightAfterPadding(): void
    {
        $css = self::SHEET.'@page Label {size:140px 100px}'
            .'section {box-sizing:border-box;height:20px;border-top:solid calc(10vw - 8px)}'
            .'div {box-sizing:border-box;height:50%;padding-top:7px}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><section><div></div></section>');
    }

    #[TestWith(['height:100%;padding-top:10vw;padding-bottom:6px'])]
    #[TestWith(['height:50%;padding-top:5vw;padding-bottom:3px'])]
    #[TestWith(['height:100%;padding-top:15vw'])]
    public function testEqualParentHeightsCanHideABorderDependentFirstRow(string $size): void
    {
        $css = self::SHEET.'@page Label {size:140px 120px}'
            .'section {height:20vh;box-sizing:border-box;border-top:solid calc(20vw - 24px)}'
            .'div {box-sizing:border-box;'.$size.'}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><section><div></div></section>');
    }

    #[TestWith(['border-block:solid calc(10px)', 'height:20%;padding-top:10vw;padding-bottom:6px'])]
    #[TestWith(['border-block:solid calc(10px)', 'height:20vh;padding-top:10vw;padding-bottom:6px'])]
    #[TestWith(['border-inline:solid calc(10px)', 'height:10vw;padding-top:10vh'])]
    public function testEqualPrintableDimensionsCanHideABorderDependentFirstRow(string $border, string $size): void
    {
        $css = self::SHEET.'@page Label {size:140px 120px;'.$border.'} html {height:100%}'
            .'body {box-sizing:border-box;'.$size.'}'
            .'body::before {content:"";display:block;page:Label;min-height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><body></body>');
    }

    public function testSwappingBordersCanLeaveTheFirstRowUnchangedWithEqualParentHeights(): void
    {
        $css = '@page {size:100px;margin:0} @page Label {size:160px 110px}'
            .'section {height:20vh;box-sizing:border-box;border-top:solid calc(5vw - 6px)}'
            .'div {height:100%;box-sizing:border-box;padding-top:15vw}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><section><div></div></section>');
        self::assertEquals([new Paper(100, 100, 0)], $pdf->papers);
    }

    #[TestWith(['border-block:solid calc(10px)'])]
    #[TestWith(['font-size:20px;border-bottom:double calc(1em)'])]
    public function testPageBordersCanMakeTheRootPercentageHeightDependOnTheFirstPage(string $border): void
    {
        $css = self::SHEET.'@page Label {'.$border.'} html {height:100%}'
            .'body {height:50%;box-sizing:border-box;padding-block:20px}'
            .'body::before {content:"";display:block;page:Label;min-height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><body></body>');
    }

    public function testAnUnchangedPageBorderDoesNotCauseACycleWhenTheSheetHeightChanges(): void
    {
        $css = self::SHEET.'@page {border-block:solid calc(5px)} @page Label {size:120px 90px}'
            .'html {height:100%} body {height:50%;box-sizing:border-box;padding-block:20px}'
            .'body::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><body></body>');
        self::assertEquals([new Paper(120, 100, 0, borderTopPx: 5, borderBottomPx: 5)], $pdf->papers);
    }

    public function testExchangingPageBordersCanLeaveTheSamePercentageHeightsAtZero(): void
    {
        $css = '@page {size:120px 116px;margin:0;border-block:solid calc(10px)}'
            .'@page Label {size:120px 92px;border-block:solid calc(4px)}'
            .'html {height:100%} body {height:50%;box-sizing:border-box;padding-block:22px}'
            .'body::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><body></body>');
        self::assertEquals([new Paper(120, 116, 0, borderTopPx: 10, borderBottomPx: 10)], $pdf->papers);
    }

    #[TestWith(['border-block:solid calc(10px)', 'height:10vh;padding-block:4px'])]
    #[TestWith(['border-inline:solid calc(10px)', 'height:10vw;padding-block:5px'])]
    #[TestWith(['border-bottom:double calc(20px)', 'height:30px;max-height:10vb;padding-block:4px'])]
    #[TestWith(['border-left:solid calc(20px)', 'height:0;min-height:10vi;padding-block:5px'])]
    #[TestWith(['border-inline:solid calc(20px)', 'height:10vmin;padding-block:4px'])]
    #[TestWith(['border-inline:solid calc(20px)', 'height:10vmax;padding-block:5px'])]
    #[TestWith(['width:120px;box-sizing:border-box;border-inline:solid calc(10px)', 'height:10vw;padding-block:5px'])]
    #[TestWith(['max-height:100px;box-sizing:border-box;border-block:solid calc(10px)', 'height:10vh;padding-block:4px'])]
    #[TestWith(['min-height:80px;border-block:solid calc(15px)', 'height:10vh;padding-block:4px'])]
    #[TestWith(['max-width:110px;border-inline:solid calc(10px)', 'height:10vw;padding-block:5px'])]
    public function testPageBordersCanCauseACycleThroughViewportUnits(string $page, string $size): void
    {
        $css = self::SHEET.'@page Label {'.$page.'} div {box-sizing:border-box;'.$size.'}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><div></div>');
    }

    #[TestWith(['height:10vh;min-height:10vw'])]
    #[TestWith(['height:10vw;min-height:10vh'])]
    #[TestWith(['height:10vh;max-height:10vw'])]
    #[TestWith(['height:10vw;max-height:10vh'])]
    #[TestWith(['height:10vmin'])]
    #[TestWith(['height:10vmax'])]
    #[TestWith(['height:10vh;min-height:10vw;max-height:10vh'])]
    #[TestWith(['height:20px;min-height:10vw;max-height:10vh'])]
    public function testTiedHeightConstraintsCanMakeTheFirstRowDependOnPageBorders(string $size): void
    {
        $css = '@page {size:100px;margin:0} @page Label {size:100px 80px;border-inline:solid calc(10px)}'
            .'div {box-sizing:border-box;padding-block:4px;'.$size.'}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><div></div>');
    }

    #[TestWith(['height:10vh;min-height:100%'])]
    #[TestWith(['height:100%;min-height:10vh'])]
    #[TestWith(['height:10vh;max-height:100%'])]
    #[TestWith(['height:100%;max-height:10vh'])]
    public function testATiedPercentageHeightKeepsTheParentBorderDependency(string $size): void
    {
        $css = '@page {size:100px;margin:0} @page Label {size:120px 80px}'
            .'section {height:20px;box-sizing:border-box;border-top:solid calc(10vw)}'
            .'div {box-sizing:border-box;padding-block:4px;'.$size.'}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><section><div></div></section>');
    }

    #[TestWith(['height:100%;min-height:80%;padding-top:10vw'])]
    #[TestWith(['height:80%;min-height:100%;padding-top:10vw'])]
    #[TestWith(['height:100%;max-height:120%;padding-top:7vw'])]
    #[TestWith(['height:120%;max-height:100%;padding-top:7vw'])]
    #[TestWith(['height:100%;min-height:80%;max-height:120%;padding-top:10vw'])]
    public function testRedundantPercentageLimitsCannotHideAFirstPageCycle(string $size): void
    {
        $css = '@page {size:100px;margin:0} @page Label {size:200px 100px}'
            .'section {height:30px;box-sizing:border-box;border-top:solid calc(10vw)}'
            .'div {box-sizing:border-box;'.$size.'}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><section><div></div></section>');
    }

    #[TestWith(['height:10vw;min-height:8vw;padding-top:10vh'])]
    #[TestWith(['height:8vi;min-height:10vw;padding-top:10vh'])]
    #[TestWith(['height:10vw;max-height:12vi;padding-top:7vh'])]
    #[TestWith(['height:12vw;max-height:10vw;padding-top:7vh'])]
    #[TestWith(['height:10vw;min-height:8vmax;max-height:12vw;padding-top:10vh'])]
    public function testRedundantViewportLimitsCannotHideAFirstPageCycle(string $size): void
    {
        $css = '@page {size:200px 100px;margin:0} @page Label {size:200px;border-inline:solid calc(50px)}'
            .'div {box-sizing:border-box;'.$size.'}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><div></div>');
    }

    #[TestWith(['height:10vh;min-height:8%'])]
    #[TestWith(['height:10%;min-height:8vh'])]
    #[TestWith(['height:8%;min-height:10vh'])]
    #[TestWith(['height:8vh;min-height:10%'])]
    public function testPercentageAndViewportLimitsFollowTheSamePrintableHeight(string $size): void
    {
        $css = '@page {size:100px 200px;margin:0} @page Label {size:200px;border-block:solid calc(50px)}'
            .'html, body {height:100%} div {box-sizing:border-box;padding-top:10vw;'.$size.'}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><div></div>');
    }

    #[TestWith(['height:10vmin'])]
    #[TestWith(['height:10vw;max-height:10vh'])]
    #[TestWith(['height:10vh;max-height:10vw'])]
    public function testTheShorterViewportAxisCanChangeWhenPageBordersAreExchanged(string $size): void
    {
        $css = '@page {size:140px 160px;margin:0;border-inline:solid calc(10px);border-block:solid calc(15px)}'
            .'@page Label {size:110px 100px;border-inline:solid calc(20px);border-block:solid calc(10px)}'
            .'div {box-sizing:border-box;padding-top:7px;'.$size.'}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><div></div>');
        self::assertEquals([new Paper(140, 160, 0, borderTopPx: 15, borderRightPx: 10,
            borderBottomPx: 15, borderLeftPx: 10)], $pdf->papers);
    }

    #[TestWith(['2vw 1vw'])]
    #[TestWith(['1vw 2vw'])]
    public function testProjectedPaddingThatFillsTheBlockDoesNotCreateARow(string $padding): void
    {
        $css = '@page {size:100px;margin:0} @page Label {size:120px 50px;border-inline:solid calc(10px)}'
            .'div {height:3vw;min-height:4vh;box-sizing:border-box;padding-block:'.$padding.'}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><div></div>');
        self::assertEquals([new Paper(100, 100, 0)], $pdf->papers);
    }

    #[TestWith(['100px 80px', '100px 90px;max-width:90px;border-inline:solid calc(10px)', '10vw', '10vh'])]
    #[TestWith(['80px 100px', '90px 100px;max-height:90px;border-block:solid calc(10px)', '10vh', '10vw'])]
    public function testAPartialSizeLimitOnTheCandidateDoesNotLimitTheReplacement(
        string $base, string $page, string $height, string $padding,
    ): void
    {
        $css = '@page {size:'.$base.';margin:0} @page Label {size:'.$page.'}'
            .'div {height:'.$height.';box-sizing:border-box;padding-top:'.$padding.'}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><div></div>');
    }

    public function testANestedPercentageCannotAmplifyRoundingIntoALostRow(): void
    {
        $css = '@page {size:110px 109px;margin:0;border-left:solid calc(10px);border-top:solid calc(9px)}'
            .'@page Label {size:100px 50px;border:none}'
            .'section {height:10vh;padding-top:9vw;box-sizing:border-box}'
            .'div {height:1000%;padding-top:9px;box-sizing:border-box} p {page:Label;min-height:100%}';
        $html = '<section>'.str_repeat('<div>', 16).'<p></p>'.str_repeat('</div>', 16).'</section>';
        $flow = Flow::read('<style>'.$css.'</style>'.$html, new Paper());
        self::assertSame('', $flow->firstPageName);
        self::assertEquals(new Paper(110, 109, 0, borderTopPx: 9, borderLeftPx: 10), $flow->paper);
    }

    public function testRoundingInAParentCannotGiveItsPercentageChildARow(): void
    {
        $css = '@page {size:100px;margin:0} @page Label {size:101px 50px;border-left:solid calc(1px)}'
            .'section {height:34vw;min-height:36vh;box-sizing:border-box;padding-top:33vw}'
            .'div {height:100%;box-sizing:border-box;padding-top:1vw}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><section><div></div></section>');
        self::assertEquals([new Paper(100, 100, 0)], $pdf->papers);
    }

    public function testProjectedPaddingCanRemoveTheLastFractionOfAReplacementRow(): void
    {
        $css = '@page {size:144px 100px;margin:0;border-inline:solid calc(22px)} @page Label {size:100px 25px;border:none}'
            .'div {height:3vw;min-height:4vh;box-sizing:border-box;padding-block:2vw 1vw}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><div></div>');
    }

    public function testAHundredthOfAPixelCanChangeTheFirstRow(): void
    {
        $css = '@page {size:100px;margin:0} @page Label {size:101px 50px;border-left:solid calc(1px)}'
            .'div {height:3vw;min-height:4vh;box-sizing:border-box;padding-block:2vw 1px}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><div></div>');
    }

    public function testPageBordersCanCauseACycleThroughViewportPadding(): void
    {
        $css = self::SHEET.'@page {border-inline:solid calc(10px)} @page Label {border:none}'
            .'section {height:12px;box-sizing:border-box;padding-block:5vw}'
            .'div {height:100%} p {page:Label;min-height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><section><div><p></p></div></section>');
    }

    #[TestWith(['size:120px 80px;border-inline:solid calc(10px)', 'height:10vh;padding-block:4px'])]
    #[TestWith(['size:120px 80px;border-inline:solid calc(10px)', 'height:10vh;padding-block:4px;max-height:100vw'])]
    #[TestWith(['size:110px 80px;border-inline:solid calc(10px)', 'height:10vh;padding-block:4px;max-height:10vw'])]
    #[TestWith(['size:100px 80px;border-inline:solid calc(10px)', 'height:10vh;padding-block:4px;max-height:10vw'])]
    #[TestWith(['size:110px 80px;border-inline:solid calc(10px)', 'height:10vw;padding-block:4px;max-height:10vh'])]
    #[TestWith(['size:120px 80px;border-inline:solid calc(10px)', 'height:10vh;padding-block:4px;min-height:5vw'])]
    #[TestWith(['size:120px 80px;border-inline:solid calc(10px)', 'height:100vw;max-height:10vh;padding-block:4px'])]
    #[TestWith(['size:120px 80px;border-inline:solid calc(10px)', 'height:5vw;min-height:10vh;padding-block:4px'])]
    #[TestWith(['size:100px 100px;border-block:solid calc(10px)', 'height:10vw;padding-block:5px'])]
    #[TestWith(['size:120px 80px;border-inline:solid calc(10px)', 'height:10vmin;padding-block:4px'])]
    #[TestWith(['size:100px 80px;border-block:solid calc(10px)', 'height:10vmax;padding-block:5px'])]
    public function testPageBordersOnTheOtherAxisDoNotCauseACycle(string $page, string $size): void
    {
        $css = self::SHEET.'@page Label {'.$page.'} div {box-sizing:border-box;'.$size.'}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><div></div>');
        self::assertEquals([new Paper(120, 100, 0)], $pdf->papers);
    }

    #[TestWith(['height:10vh;min-height:10vw'])]
    #[TestWith(['height:10vw;min-height:10vh'])]
    public function testAnInactiveHeightCannotRaiseTheMinimumOnAnotherSheet(string $size): void
    {
        $css = '@page {size:90px 100px;margin:0} @page Label {size:90px 80px;border-inline:solid calc(10px)}'
            .'div {box-sizing:border-box;padding-block:4px;'.$size.'}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><div></div>');
        self::assertEquals([new Paper(90, 100, 0)], $pdf->papers);
    }

    public function testAPageBorderCanChangeTheViewportWithoutChangingTheFirstRow(): void
    {
        $css = self::SHEET.'@page Label {size:80px 100px;border-inline:solid calc(10px)}'
            .'div {box-sizing:border-box;height:10vw;padding-block:4px}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><div></div>');
        self::assertEquals([new Paper(120, 100, 0)], $pdf->papers);
    }

    #[TestWith(['height:100px'])]
    #[TestWith(['min-height:100px'])]
    #[TestWith(['size:120px 130px;max-height:100px'])]
    public function testTheReplacementSheetKeepsItsOwnHeightLimits(string $base): void
    {
        $css = self::SHEET.'@page {'.$base.'} @page Label {height:auto;min-height:auto;max-height:none;'
            .'size:120px 80px;border-block:solid calc(10px)}'
            .'div {box-sizing:border-box;height:10vh;padding-block:4px}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><div></div>');
        self::assertEquals([new Paper(120, 100, 0)], $pdf->papers);
    }

    #[TestWith(['width:120px', 'width:100px;border-inline:solid calc(10px)', 'height:10vw;padding-block:5px'])]
    #[TestWith(['', 'width:100px;border-inline:solid calc(10px)', 'height:10vw;padding-block:5px'])]
    #[TestWith(['', 'size:160px 100px;max-width:100px;border-inline:solid calc(10px)', 'height:10vw;padding-block:5px'])]
    #[TestWith(['', 'size:80px 100px;min-width:100px;border-inline:solid calc(10px)', 'height:10vw;padding-block:5px'])]
    #[TestWith(['', 'height:80px;border-block:solid calc(10px)', 'height:10vh;padding-block:4px'])]
    #[TestWith(['', 'max-height:80px;border-block:solid calc(10px)', 'height:10vmin;padding-block:4px'])]
    #[TestWith(['', 'height:80px;margin-block:auto;border-block:solid calc(5px)', 'height:10vh;padding-block:4px'])]
    #[TestWith(['', 'size:140px 120px;height:100px;border-block:solid calc(10px)', 'height:20vh;padding-top:10vw;padding-bottom:6px'])]
    public function testPageBordersOutsideTheContentBoxLeaveTheViewportUnchanged(string $base, string $page, string $size): void
    {
        $css = self::SHEET.'@page {'.$base.'} @page Label {'.$page.'} div {box-sizing:border-box;'.$size.'}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><div></div>');
        self::assertEquals([new Paper(120, 100, 0)], $pdf->papers);
    }

    #[TestWith(['height:80px'])]
    #[TestWith(['max-height:80px'])]
    #[TestWith(['size:120px 60px;min-height:80px'])]
    public function testPageBordersOutsideTheContentBoxLeaveRootPercentagesUnchanged(string $page): void
    {
        $css = self::SHEET.'@page Label {border-block:solid calc(10px);'.$page.'} html {height:100%}'
            .'body {height:50%;box-sizing:border-box;padding-block:20px}'
            .'body::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><body></body>');
        self::assertEquals([new Paper(120, 100, 0)], $pdf->papers);
    }

    #[TestWith(['height:10vw;max-height:100%'])]
    #[TestWith(['height:100%;max-height:10vw'])]
    public function testANonbindingHeightDoesNotPassOnAnAncestorsBorderChange(string $size): void
    {
        $css = self::SHEET.'@page Label {size:100px 100px}'
            .'section {height:60px;box-sizing:border-box;border-top:solid calc(10vw)}'
            .'div {box-sizing:border-box;padding-block:5px;'.$size.'}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><section><div></div></section>');
        self::assertEquals([new Paper(120, 100, 0)], $pdf->papers);
    }
}
