<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FirstPageSelectionTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:120px 100px; margin:0}';

    #[TestWith(['border-top:solid calc(5vw - 6px);border-bottom:solid calc(12px - 10vw)'])]
    #[TestWith(['border-top:solid calc(12px - 10vw);border-bottom:solid calc(5vw - 6px)'])]
    #[TestWith(['border-block:double;border-block-width:calc(5vi - 5vi) calc(12px - 10dvw)'])]
    #[TestWith(['border-block:solid;border-block-width:calc(12px - 10vi) calc(5vw + 5vw - 12px)'])]
    #[TestWith(['border-top:solid calc(12px - 10vw);max-height:5vw'])]
    #[TestWith(['border-bottom:solid calc(12px - 10vw);height:5vw;max-height:0'])]
    #[TestWith(['border-top:solid calc(12px - 10vw);border-inline-end:solid calc(5vw - 6px)'])]
    #[TestWith(['border-bottom:solid calc(12px - 10vw);border-left:double 5vw'])]
    public function testBothBordersMustBeValidBeforeAnEmptyBlockSelectsACover(string $style): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px}';
        foreach (['div' => '<div></div>A', 'div::before' => '<div>A</div>'] as $selector => $body) {
            $generated = $selector === 'div' ? '' : 'content:"";display:block;';
            $html = '<style>'.$css.$selector.' {'.$generated.'page:Cover;'.$style.'}</style>'.$body;
            self::assertSame('', Flow::read($html, new Paper())->firstPageName);
            self::assertEquals([new Paper(120, 100, 0)], Pdf::html($html)->papers);
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['border-top:solid calc(5vw - 6px);border-bottom:solid calc(12px - 10vw)'])]
    #[TestWith(['border-top:solid calc(12px - 10vw);border-bottom:solid calc(5vw - 6px)'])]
    public function testBothBordersStillNeedWholePixelsOnARequiredCover(string $style): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px} div {page:Cover;'.$style.'} p {page:Cover}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Flow::read('<style>'.$css.'</style><div></div><p>A</p>', new Paper());
    }

    #[TestWith(['border-top:solid calc(12px - 10vw);border-bottom:solid calc(10vw - 11px)'])]
    #[TestWith(['border-top:solid calc(10vw - 11px);border-bottom:solid calc(12px - 10vw)'])]
    #[TestWith(['border-top:solid calc(12px - 10vw);border-bottom:none calc(5vw - 6px)'])]
    #[TestWith(['border-top:hidden calc(5vw - 6px);border-bottom:solid calc(12px - 10vw)'])]
    #[TestWith(['border-inline:none calc(5vw - 6px);border-top:solid calc(12px - 10vw)'])]
    public function testEitherValidBorderCanSelectTheCover(string $style): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px} div {page:Cover;'.$style.'}';
        $html = '<style>'.$css.'</style><div></div>A';
        self::assertSame('Cover', Flow::read($html, new Paper())->firstPageName);
        self::assertEquals([new Paper(110, 100, 0), new Paper(120, 100, 0)], Pdf::html($html)->papers);
    }

    #[TestWith(['height:50%'])]
    #[TestWith(['min-height:50%'])]
    #[TestWith(['height:1px;max-height:50%'])]
    #[TestWith(['height:100%;max-height:50%'])]
    #[TestWith(['height:50%;min-height:100%'])]
    #[TestWith(['height:0;min-height:50%'])]
    #[TestWith(['block-size:50%'])]
    #[TestWith(['height:100%;max-height:5vw'])]
    #[TestWith(['height:5vw;max-height:100%'])]
    #[TestWith(['min-height:100%;border-top:solid calc(5vw - 6px)'])]
    #[TestWith(['height:100%;border-bottom:solid calc(5vw - 5vw)'])]
    #[TestWith(['height:50%;border-top:solid calc(12px - 10vw)'])]
    #[TestWith(['min-height:50%;border-bottom:solid calc(12px - 10vw)'])]
    #[TestWith(['height:100%;max-height:5vw;border-bottom:solid calc(12px - 10vw)'])]
    #[TestWith(['height:100%;border-left:solid calc(5vw - 6px)'])]
    public function testAnEmptyChildCanSkipASheetWhereItsHeightOrBorderHasFractionalTerms(string $size): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px}'
            .'section {height:16px;box-sizing:border-box;padding-block:7px;border-top:solid calc(10vw - 10px)}';
        foreach (['div' => '<div></div>', 'section::before' => ''] as $selector => $child) {
            $generated = $child === '' ? 'content:"";display:block;' : '';
            $html = '<style>'.$css.$selector.' {'.$generated.'page:Cover;'.$size.'}</style><section>'.$child.'</section>';
            self::assertSame('', Flow::read($html, new Paper())->firstPageName);
            self::assertEquals([new Paper(120, 100, 0)], Pdf::html($html)->papers);
        }
    }

    #[TestWith(['height:50%', 'height:100%'])]
    #[TestWith(['min-height:50%', 'min-height:100%'])]
    #[TestWith(['height:100%;max-height:50%', 'height:100%'])]
    #[TestWith(['height:1px;max-height:50%', 'height:1px;max-height:100%'])]
    #[TestWith(['height:100%;max-height:5vw', 'height:100%;max-height:10vw'])]
    #[TestWith(['height:5vw;max-height:100%', 'height:10vw;max-height:100%'])]
    #[TestWith(['height:100%;border-top:solid calc(5vw - 6px)', 'height:100%;border-top:solid calc(10vw - 12px)'])]
    public function testEmptySiblingsCanRequireDifferentSheets(string $fractional, string $whole): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px}'
            .'section {height:16px;box-sizing:border-box;padding-block:7px;border-top:solid calc(10vw - 10px)}'
            .'div {page:Cover}';
        $html = '<style>'.$css.'</style><section><div style="'.$fractional.'"></div><div style="'.$whole.'"></div></section>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Flow::read($html, new Paper());
    }

    #[TestWith([100, 16, 'Cover'])]
    #[TestWith([110, 16, ''])]
    #[TestWith([110, 18, null])]
    public function testAnEmptyChildNeedsAWholePixelHeightOnAnyRequiredSheet(
        int $width, int $height, ?string $first,
    ): void {
        $css = self::SHEET.'@page Cover {size:'.$width.'px 100px}'
            .'section {height:'.$height.'px;box-sizing:border-box;padding-block:7px;border-top:solid calc(10vw - 10px)}'
            .'div {page:Cover;height:50%}';
        $html = '<style>'.$css.'</style><section><div></div></section>';
        if ($first === null) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('whole number of pixels');
        }
        self::assertSame($first, Flow::read($html, new Paper())->firstPageName);
        self::assertEquals([new Paper($first === 'Cover' ? $width : 120, 100, 0)], Pdf::html($html)->papers);
    }

    #[TestWith(['height:0'])]
    #[TestWith(['height:0;min-height:100%'])]
    #[TestWith(['min-height:0;height:100%'])]
    public function testZeroHeightDoesNotSelectAnEmptyChildsPage(string $size): void
    {
        $css = self::SHEET.'@page Cover {size:128px 96px} div {'.$size.'} p {page:Cover; width:100vw}';
        $body = '<div><div style="page:Blank;height:100%"></div></div><p>X</p>';
        self::assertEquals([new Paper(128, 96, 0)], Pdf::html('<style>'.$css.'</style>'.$body)->papers);
    }

    #[TestWith([''])]
    #[TestWith(['height:0'])]
    #[TestWith(['height:1em;box-sizing:border-box;padding-block:8px'])]
    #[TestWith(['height:1em;box-sizing:border-box;padding-block:8px;border-top:none calc(1vw)'])]
    #[TestWith(['height:1em;box-sizing:border-box;padding-block:8px;border-block-end:hidden calc(1vh + 2px)'])]
    #[TestWith(['height:1em;box-sizing:border-box;padding-block:8px;border-block-width:1vw'])]
    public function testAnUnusedPageDoesNotSupplyTheViewport(string $size): void
    {
        $css = self::SHEET.'@page Blank {size:1px} @page Cover {size:128px 96px} html {height:100%;width:100vw}'
            .'div {page:Cover;'.$size.'} div::before {display:block;content:"";height:50%;page:Blank} p {page:Cover}';
        $pdf = Pdf::html('<style>'.$css.'</style><div></div><p>X</p>');
        self::assertEquals([new Paper(128, 96, 0)], $pdf->papers);
    }

    #[TestWith(['height:10vw;max-height:15vmax', 110])]
    #[TestWith(['height:15vmax;max-height:10vw', 110])]
    #[TestWith(['height:10vw;min-height:5vmin', 90])]
    #[TestWith(['height:20%;max-height:25%', 50])]
    #[TestWith(['height:25%;max-height:20%', 50])]
    #[TestWith(['height:20%;min-height:15%', 50])]
    public function testTheUnusedSheetCanGiveARedundantHeightAFractionalValue(string $size, int $height): void
    {
        $css = self::SHEET.'@page Label {size:100px '.$height.'px}'
            .(str_contains($size, '%') ? 'html, body {height:100%}' : '')
            .'div {'.$size.';box-sizing:border-box;padding-top:9px;border-top:solid calc(1px)}'
            .'div::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><div></div>');
        self::assertEquals([new Paper(120, 100, 0)], $pdf->papers);
    }

    #[TestWith(['height:10vw;max-height:15vmax'])]
    #[TestWith(['height:15vmax;max-height:10vw'])]
    #[TestWith(['height:10vw;min-height:5.5vmin'])]
    #[TestWith(['height:16px;min-height:16px;max-height:50%'])]
    #[TestWith(['height:50%;min-height:16px;max-height:16px'])]
    public function testTheSelectedSheetStillValidatesRedundantHeightConstraints(string $size): void
    {
        $css = self::SHEET.'@page Label {size:100px 101px} html, body {height:100%}'
            .'section {'.$size.'} div {page:Label;height:100%}';
        $html = '<style>'.$css.'</style><section><div></div></section>';
        self::assertSame('Label', Flow::read($html, new Paper())->firstPageName);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html($html);
    }

    public function testAnEmptyChildSkipsACoverWithAFractionalParentBorder(): void
    {
        $css = self::SHEET.'@page Cover:first {size:101px 60px}'
            .'div {height:16px;box-sizing:border-box;padding-block:8px;border-top:solid calc(10vw - 20px)}'
            .'div::before {content:"";display:block;page:Cover;height:50%}';
        $pdf = Pdf::html('<style>'.$css.'</style><div></div>A');
        self::assertEquals([new Paper(120, 100, 0)], $pdf->papers);
    }

    #[TestWith(['height:10px;padding-top:10vh;border-top:solid calc(10vw - 10vw)'])]
    #[TestWith(['height:10px;padding-bottom:10vh;border-bottom:double calc(10vw - 12px)'])]
    #[TestWith(['height:12px;padding-block:5vh;border-top:solid calc(10vw - 12px);border-bottom:2px solid'])]
    #[TestWith(['height:12px;padding-block:5vh;border-bottom:solid 10vw;border-top:2px solid'])]
    #[TestWith(['height:11px;padding-top:10vh;border-top:solid calc(10vmin + 10vmax - 10vw - 10vh + 1px)'])]
    #[TestWith(['height:11px;padding-bottom:10vh;border-bottom:solid calc(1px + 10vi + 10vb - 5dvmin * 2 - 10svmax)'])]
    public function testNoRoomRemainsForTheChildOnACoverWithAFractionalBorder(string $insets): void
    {
        $css = '@page {size:120px 80px;margin:0} @page Cover {size:101px 100px}'
            .'div {box-sizing:border-box;'.$insets.'}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><div></div>');
        self::assertEquals([new Paper(120, 80, 0)], $pdf->papers);
    }

    #[TestWith(['20vmin + 10vmax - 10vw - 10vh - 9px', 'height:10vh;padding-top:9px', '100px 120px', '101px 100px'])]
    #[TestWith(['20vmax + 10vmin - 10vw - 10vh - 9px', 'height:11px;padding-top:10vh', '100px 80px', '99px 100px'])]
    public function testTheBorderCanStillDependOnTheShorterOrLongerAxisAfterCancellation(
        string $width, string $size, string $base, string $cover,
    ): void {
        $css = '@page {size:'.$base.';margin:0} @page Cover {size:'.$cover.'}'
            .'div {box-sizing:border-box;'.$size.';border-top:solid calc('.$width.')}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        $html = '<style>'.$css.'</style><div></div>';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertSame(Pdf::html(str_replace('calc('.$width.')', '1px', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['padding-top:10vh;padding-bottom:1vw;border-top:solid calc(1px)'])]
    #[TestWith(['padding-top:1vw;padding-bottom:10vh;border-bottom:solid 1px'])]
    public function testKnownInsetsFillTheCoverDespiteFractionalPadding(string $insets): void
    {
        $css = '@page {size:100px 80px;margin:0} @page Cover {size:101px 100px}'
            .'div {height:11px;box-sizing:border-box;'.$insets.'}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        $html = '<style>'.$css.'</style><div></div>';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertEquals([new Paper(100, 80, 0)], Pdf::html($html)->papers);
    }

    #[TestWith([11, true])]
    #[TestWith([13, false])]
    public function testDescendantInsetsCanExhaustTheHeightBeforeFractionalPadding(int $height, bool $empty): void
    {
        $css = '@page {size:100px 80px;margin:0} @page Cover {size:101px 100px}'
            .'section {height:'.$height.'px;box-sizing:border-box;padding-bottom:1vw}'
            .'div {height:100%;box-sizing:border-box;padding-top:10vh;border-bottom:solid calc(1px)}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        if (!$empty) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('whole number of pixels');
        }
        $html = '<style>'.$css.'</style><section><div></div></section>';
        self::assertEquals([new Paper(100, 80, 0)], Pdf::html($html)->papers);
    }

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

    #[TestWith(['padding-bottom:1vw;border-top:solid 1px'])]
    #[TestWith(['border-top:solid calc(10vmin + 10vmax - 10vw - 10vh + 1px)'])]
    #[TestWith(['border-top:solid calc(10vw - 9px)'])]
    #[TestWith(['border-bottom:solid 1vw'])]
    public function testTheSelectedSheetValidatesEachInsetEvenWhenTheBlockIsFull(string $insets): void
    {
        $css = '@page {size:101px 100px;margin:0} @page Cover {size:100px 100px}'
            .'div {height:11px;box-sizing:border-box;padding-top:10vh;'.$insets.'}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        $html = '<style>'.$css.'</style><div></div>';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html($html);
    }

    #[TestWith(['10vw - 10vw'])]
    #[TestWith(['10vw - 12px'])]
    public function testTheSelectedSheetValidatesBordersEvenWhenPaddingFillsTheBlock(string $width): void
    {
        $css = '@page {size:101px 100px;margin:0} @page Cover {size:120px 100px}'
            .'div {height:10px;box-sizing:border-box;padding-top:10vh;border-top:solid calc('.$width.')}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html('<style>'.$css.'</style><div></div>');
    }

    #[TestWith(['height:16px;padding-block:7px', '5vw + 5vw - 10px'])]
    #[TestWith(['height:16px;padding-block:7px', '10vi / 2 + 5dvw - 10px'])]
    #[TestWith(['height:16px;padding-block:7px', '5vw - 5vi + 10vh - 9px'])]
    #[TestWith(['height:12px;padding-top:10vh', '5vw - 5vw + 1px'])]
    #[TestWith(['height:12px;padding-top:10vh', '5vmin + 5vmax - 5vw - 5vh + 1px'])]
    #[TestWith(['height:11px;padding-top:10vh', '-5vw'])]
    public function testFractionalBorderTermsCanAddUpToWholePixelsOnAnUnusedCover(string $size, string $width): void
    {
        $css = '@page {size:120px 120px;margin:0} @page Cover {size:110px 100px}'
            .'section {'.$size.';box-sizing:border-box;border-top:solid calc('.$width.')}'
            .'div {page:Cover;height:100%}';
        $html = '<style>'.$css.'</style><section><div></div></section>';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertEquals([new Paper(120, 120, 0)], Pdf::html($html)->papers);
    }

    #[TestWith([100, 16, 'Cover'])]
    #[TestWith([110, 16, ''])]
    #[TestWith([110, 17, null])]
    public function testTheReplacementMustLeaveNoRoomForTheChildWhenBorderTermsAreFractional(
        int $width, int $height, ?string $first,
    ): void {
        $css = self::SHEET.'@page Cover {size:'.$width.'px 100px}'
            .'section {height:'.$height.'px;box-sizing:border-box;padding-block:7px;border-top:solid calc(5vw + 5vw - 10px)}'
            .'div {page:Cover;height:100%}';
        $html = '<style>'.$css.'</style><section><div></div></section>';
        if ($first === null) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('whole number of pixels');
        }
        self::assertSame($first, Flow::read($html, new Paper())->firstPageName);
        self::assertEquals([new Paper($first === 'Cover' ? $width : 120, 100, 0)], Pdf::html($html)->papers);
    }

    #[TestWith([11, 'border-top:solid calc(10vw - 9px)'])]
    #[TestWith([11, 'border-bottom:double calc(5dvmax * 2 - 9px)'])]
    #[TestWith([11, 'border-bottom:solid 1vw'])]
    #[TestWith([11, 'border-top:solid calc(9px - 10vw);border-bottom:solid 1vw'])]
    #[TestWith([12, 'border-top:solid calc(10vw - 9px);border-bottom:solid calc(11px - 10vw)'])]
    public function testFractionalBordersCanFillTheRemainingHeightOnTheCover(int $height, string $borders): void
    {
        $css = '@page {size:100px 80px;margin:0} @page Cover {size:101px 100px}'
            .'div {height:'.$height.'px;box-sizing:border-box;padding-top:10vh;'.$borders.'}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        $html = '<style>'.$css.'</style><div></div>';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertEquals([new Paper(100, 80, 0)], Pdf::html($html)->papers);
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

    #[TestWith(['0vw'])]
    #[TestWith(['-0vh'])]
    #[TestWith(['+0vmin'])]
    #[TestWith(['-0.0vmax'])]
    public function testZeroViewportBordersLeaveTheFullHeightForAPercentageChild(string $width): void
    {
        $css = self::SHEET.'@page Cover {size:101px 81px}'
            .'div {height:20px;box-sizing:border-box;border-top:solid '.$width.'}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><div></div>');
        self::assertEquals([new Paper(101, 81, 0)], $pdf->papers);
    }

    #[TestWith(['height:100%;padding-top:10vh', 0])]
    #[TestWith(['height:50%;padding-bottom:5vh', 3])]
    #[TestWith(['height:200%;max-height:10px;padding-top:10vh', 1])]
    #[TestWith(['height:100%;max-height:50%;padding-block-end:5vh', 2])]
    #[TestWith(['height:50%;min-height:100%;padding-top:10vh', 2])]
    #[TestWith(['height:100%;padding-top:5vh;border-bottom:solid 5px', 3])]
    public function testDescendantInsetsCanExhaustTheHeightBeforeAnUnresolvedBorder(
        string $size, int $depth,
    ): void {
        $css = '@page {size:120px 80px;margin:0} @page Cover {size:101px 100px}'
            .'section {height:10px;box-sizing:border-box;border-top:solid calc(10vw - 12px)}'
            .'main {height:100%} div {box-sizing:border-box;'.$size.'}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        $body = '<section>'.str_repeat('<main>', $depth).'<div></div>'.str_repeat('</main>', $depth).'</section>';
        self::assertEquals([new Paper(120, 80, 0)], Pdf::html('<style>'.$css.'</style>'.$body)->papers);
    }

    #[TestWith(['height:50%', ''])]
    #[TestWith(['height:50%', 'border-top:solid calc(5vw - 6px)'])]
    #[TestWith(['height:4px;min-height:50%', ''])]
    #[TestWith(['height:6px;max-height:50%', ''])]
    #[TestWith(['height:5vw', ''])]
    #[TestWith(['height:4px;min-height:5vw', ''])]
    #[TestWith(['height:6px;max-height:5vw', ''])]
    public function testInsetsCanFillAFractionalHeightOnTheCover(string $size, string $border): void
    {
        $css = '@page {size:120px 80px;margin:0} @page Cover {size:110px 100px}'
            .'section {height:10vw;box-sizing:border-box;'.$border.'}'
            .'div {'.$size.';box-sizing:border-box;padding-top:5vh;border-top:solid calc(1px)}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        $html = '<style>'.$css.'</style><section><div></div></section>';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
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

    #[TestWith(['50%', 110, 120, 6])]
    #[TestWith(['50%', 120, 110, 5])]
    #[TestWith(['5vw', 110, 120, 6])]
    #[TestWith(['5vw', 120, 110, 5])]
    public function testARequiredFractionalHeightStillFails(string $height, int $base, int $cover, int $padding): void
    {
        $css = '@page {size:'.$base.'px 100px;margin:0} @page Cover {size:'.$cover.'px 100px}'
            .'section {height:10vw} div {height:'.$height.';box-sizing:border-box;padding-top:'.$padding.'px}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        $html = '<style>'.$css.'</style><section><div></div></section>';
        if ($base === 110) {
            self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        }
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html($html);
    }

    #[TestWith(['100%', '50%', '11px', '10vw - 11px', true])]
    #[TestWith(['50%', '100%', '11px', '10vw - 11px', true])]
    #[TestWith(['50%', '80%', '11px', '10vw - 11px', true])]
    #[TestWith(['100%', '50%', '12px', '10vw - 10px', true])]
    #[TestWith(['100%', '50%', '13px', '10vw - 9px', true])]
    #[TestWith(['100%', '50%', '14px', '10vw - 10px', false])]
    public function testPaddingCanExhaustAFractionalUpperBound(
        string $outer, string $inner, string $height, string $border, bool $empty,
    ): void {
        $css = '@page {size:120px 50px;margin:0} @page Cover {size:101px 100px}'
            .'section {height:'.$height.';box-sizing:border-box;border-top:solid calc('.$border.')}'
            .'main {height:'.$outer.'} div {height:'.$inner.';box-sizing:border-box;padding-top:6vh}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        $html = '<style>'.$css.'</style><section><main><div></div></main></section>';
        if (!$empty) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('whole number of pixels');
        }
        self::assertEquals([new Paper(120, 50, 0)], Pdf::html($html)->papers);
    }

    #[TestWith([10501, false])]
    #[TestWith([10502, true])]
    #[TestWith([10503, true])]
    public function testFractionalPaddingCanExhaustANestedPercentageHeight(int $coverHeight, bool $empty): void
    {
        $css = '@page {size:100px 9000px;margin:0} @page Cover {size:131px '.$coverHeight.'px}'
            .'section {height:100vw} main {height:99%;min-height:100px}'
            .'div {height:100%;box-sizing:border-box;padding-top:1vh}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        $html = '<style>'.$css.'</style><section>'.str_repeat('<main>', 22)
            .'<div></div>'.str_repeat('</main>', 22).'</section>';
        if (!$empty) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('whole number of pixels');
        }
        self::assertEquals([new Paper(100, 9000, 0)], Pdf::html($html)->papers);
    }

    #[TestWith([10, 220])]
    #[TestWith([9, 202])]
    #[TestWith([2, 200])]
    #[TestWith([9, 200])]
    #[TestWith([10, 200])]
    #[TestWith([32, 200])]
    public function testNestedPercentagesCanExhaustTheAvailableHeightOnAnUnusedSheet(int $depth, int $cover): void
    {
        $html = self::nestedPercentageCover($depth, $cover);
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertEquals([new Paper(120, 180, 0)], Pdf::html($html)->papers);
    }

    public function testAHeightJustAboveThePaddingStillRequiresTheCoverBorder(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html(self::nestedPercentageCover(1, 200));
    }

    public function testNestedPercentagesStillValidateTheSelectedSheetBorder(): void
    {
        $html = self::nestedPercentageCover(10, 220, '121px 220px');
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html($html);
    }

    private static function nestedPercentageCover(int $depth, int $cover, string $base = '120px 180px'): string
    {
        $css = '@page {size:'.$base.';margin:0} @page Cover {size:101px '.$cover.'px}'
            .'section {height:110px;box-sizing:border-box;border-top:solid calc(10vw - 2px)}'
            .'main {height:99%;min-height:100px}'
            .'div {height:100%;box-sizing:border-box;padding-top:50vh}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';

        return '<style>'.$css.'</style><section>'.str_repeat('<main>', $depth)
            .'<div></div>'.str_repeat('</main>', $depth).'</section>';
    }

    #[TestWith(['10vw - 12px', 101, 120, '10vh'])]
    #[TestWith(['10vw - 12px', 120, 101, '5vh'])]
    #[TestWith(['-10vw', 101, 120, '10vh'])]
    #[TestWith(['-19200px - 100vh', 120, 120, '10vh'])]
    public function testARequiredAncestorBorderStillNeedsValidTerms(
        string $width, int $base, int $cover, string $padding,
    ): void {
        $css = '@page {size:'.$base.'px 80px;margin:0} @page Cover {size:'.$cover.'px 100px}'
            .'section {height:10px;box-sizing:border-box;border-bottom:solid calc('.$width.')}'
            .'div {height:100%;box-sizing:border-box;padding-top:'.$padding.'}'
            .'div::before {content:"";display:block;page:Cover;height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(str_contains($width, '19200') ? 'between -19200 and 19200' : 'whole number of pixels');
        Pdf::html('<style>'.$css.'</style><section><div></div></section>');
    }

    public function testAPositiveChildHeightRequiresAValidParentBorderOnTheCover(): void
    {
        $css = self::SHEET.'@page Cover:first {size:101px 60px}'
            .'div {height:16px;box-sizing:border-box;border-top:solid calc(10vw - 20px)}'
            .'div::before {content:"";display:block;page:Cover;height:50%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html('<style>'.$css.'</style><div></div>A');
    }

    #[TestWith(['height:8px;padding:4px;box-sizing:border-box', 120])]
    #[TestWith(['height:8px;border-block:4px solid;box-sizing:border-box', 120])]
    #[TestWith(['height:12px;border-block:calc(5vw) solid;box-sizing:border-box', 120])]
    #[TestWith(['height:20px;border-block:calc(5vw) solid;box-sizing:border-box', 160])]
    #[TestWith(['height:10vh;padding-block:5px;box-sizing:border-box', 120])]
    #[TestWith(['height:10vw;padding-block:6px;box-sizing:border-box', 160])]
    #[TestWith(['height:1em;padding-block:8px;font-size:16px;box-sizing:border-box', 120])]
    #[TestWith(['height:0;min-height:20px', 160])]
    #[TestWith(['height:0%;min-height:20px', 120])]
    #[TestWith(['height:20px;max-height:0%;min-height:4px;padding-block:4px;box-sizing:border-box', 160])]
    #[TestWith(['height:20px;padding:4px;box-sizing:border-box', 160])]
    public function testEmptyGeneratedBlockNamesThePageOnlyWithPositiveContentHeight(string $size, int $width): void
    {
        $css = self::SHEET.'@page Label {size:160px 100px} div {'.$size.'}'
            .'em::before {content:"";display:block;page:Label;min-height:100%}';
        $pdf = Pdf::html('<style>'.$css.'</style><div><em></em></div>');
        self::assertEquals([new Paper($width, 100, 0)], $pdf->papers);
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

    public function testAnEmptyGeneratedBlockUsesTheNamedSheetsPrintableHeight(): void
    {
        $css = self::SHEET.'@page Tall {size:120px 140px;margin:10px}'
            .'html {height:100%} body {height:50%;padding-block:25px;box-sizing:border-box}'
            .'body::before {display:block;content:"";height:100%;page:Tall;background:navy}';
        $pdf = Pdf::html('<style>'.$css.'</style><body></body>');
        self::assertEquals([new Paper(120, 140, 10)], $pdf->papers);
        [$items] = $this->pages('<body></body>', $css, '');
        self::assertEquals(new Rectangle('000080', 10, 35, 100, 10), $items[0]);
    }

    #[TestWith(['height'])]
    #[TestWith(['min-height'])]
    public function testFirstPageNameSkipsAnIndefiniteEmptyBlock(string $property): void
    {
        $rules = '@page {size:200px; margin:0} @page Cover {size:120px 100px}';
        $html = '<style>'.$rules.'div {page:Blank;'.$property.':50%} p {page:Cover}</style><div></div><p>X</p>';
        self::assertEquals([new Paper(120, 100, 0)], Pdf::html($html)->papers);
    }
}
