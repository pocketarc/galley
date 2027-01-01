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

    #[TestWith(['height:5vw'])]
    #[TestWith(['height:25vw'])]
    #[TestWith(['min-height:5vw'])]
    #[TestWith(['height:30px;max-height:25vw'])]
    public function testAPercentageRowChecksHeightsAboveAFixedHeightBlock(string $size): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px} main {'.$size.'}'
            .'section {height:16px;box-sizing:border-box;padding-block:7px;border-top:solid calc(10vw - 10px)}'
            .'div {page:Cover;height:100%}';
        $html = '<style>'.$css.'</style><main><section><div></div></section></main>';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        if ($size !== 'height:5vw') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    public function testAnInvalidAncestorHeightStillFailsWhenThePercentageRowIsRequired(): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px} main {height:25vw} section {height:16px}'
            .'div {page:Cover;height:100%}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html('<style>'.$css.'</style><main><section><div></div></section></main>');
    }

    #[TestWith(['vertical-align:5vw'])]
    #[TestWith(['vertical-align:calc(5vi - 6px)'])]
    #[TestWith(['text-underline-offset:5vw'])]
    public function testAGeneratedBlockChecksItsInlineAncestors(string $style): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px} em {'.$style.'}'
            .'em::before {content:"";display:block;page:Cover;border-top:solid calc(12px - 10vw)}';
        $html = '<style>'.$css.'</style><em></em>A';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['5vw', ''])]
    #[TestWith(['10vw', 'Cover'])]
    public function testInlineAncestorsKeepTheContainingBlocksPercentageBasis(string $shift, string $page): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px} em {vertical-align:'.$shift.'}'
            .'section {height:12px;box-sizing:border-box;padding-top:10vw}'
            .'span::before {display:block;content:"";page:Cover;height:100%}';
        $html = '<style>'.$css.'</style><section><em><span></span></em></section>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        self::assertEquals([new Paper($page === '' ? 120 : 110, 100, 0)], Pdf::html($html)->papers);
    }

    #[TestWith(['height:50%'])]
    #[TestWith(['height:50%;max-height:0'])]
    #[TestWith(['height:8px;min-height:50%'])]
    #[TestWith(['min-height:50%'])]
    #[TestWith(['max-height:50%'])]
    public function testAnAutoHeightWrapperKeepsTheAncestorsPercentageChecks(string $size): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px} main {height:10vw} section {'.$size.'}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)}';
        $html = '<style>'.$css.'</style><main><section><aside><div></div></aside></section></main>A';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['height:5vw'])]
    #[TestWith(['height:5vw;max-height:0'])]
    #[TestWith(['height:12px;min-height:5vw'])]
    #[TestWith(['min-height:5vi'])]
    #[TestWith(['max-height:5vw'])]
    #[TestWith(['height:12px;box-sizing:border-box;padding-top:5vw'])]
    #[TestWith(['height:12px;padding-inline-end:5vw'])]
    #[TestWith(['margin-inline-start:5vw'])]
    #[TestWith(['width:15vw'])]
    public function testAChildBorderCanOnlySelectACoverWithValidAncestorLengths(string $style): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px} section {'.$style.'}';
        foreach (['', 'max-height:100%;'] as $limit) {
            foreach (['<div></div>', '<main><div></div></main>'] as $body) {
                $html = '<style>'.$css.'div {page:Cover;'.$limit.'border-top:solid calc(12px - 10vw)}'
                    .'</style><section>'.$body.'</section>A';
                self::assertSame('', Flow::read($html, new Paper())->firstPageName);
                self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
            }
        }
    }

    #[TestWith(['padding-left:5vw'])]
    #[TestWith(['padding-inline-end:5vw'])]
    #[TestWith(['padding-inline:0 5vi'])]
    #[TestWith(['margin-inline-start:5vw'])]
    #[TestWith(['max-width:15vw'])]
    #[TestWith(['inline-size:15vw'])]
    #[TestWith(['outline:solid calc(5vw - 6px)'])]
    #[TestWith(['overflow-clip-margin:5vw'])]
    #[TestWith(['text-indent:5vw'])]
    #[TestWith(['letter-spacing:calc(5vw - 6px)'])]
    public function testViewportLengthsMustResolveWhenABorderGivesTheBlockARow(string $spacing): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px}';
        foreach (['div' => '<div></div>A', 'div::before' => '<div>A</div>'] as $selector => $body) {
            $generated = $selector === 'div' ? '' : 'content:"";display:block;';
            $html = '<style>'.$css.$selector.' {'.$generated.'page:Cover;border-top:solid calc(12px - 10vw);'
                .$spacing.'}</style>'.$body;
            self::assertSame('', Flow::read($html, new Paper())->firstPageName);
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['padding-left:5vw', 'padding-left:10vw'])]
    #[TestWith(['padding-inline-end:5vi', 'padding-right:10vw'])]
    #[TestWith(['max-inline-size:15vw', 'max-width:20vw'])]
    #[TestWith(['line-height:11px;vertical-align:calc(10vw + 50%)', 'line-height:12px;vertical-align:calc(10vw + 50%)'])]
    public function testARequiredCoverValidatesTheInlineLengthsOfBothSiblings(string $first, string $second): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px} section {height:10px}'
            .'span {display:block;page:Cover;border-top:solid calc(12px - 10vw)}';
        $html = '<style>'.$css.'</style><section><span style="'.$first.'"></span><span style="'.$second.'"></span></section>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Flow::read($html, new Paper());
    }

    public function testDifferentBorderWidthsCanShareATermCheckWithoutSharingARow(): void
    {
        $css = self::SHEET.'@page Cover {size:100px} section {height:12px}'
            .'div {page:Cover;border-top:solid calc(50vh - 50vh + 1em - 10px)}';
        $html = '<style>'.$css.'</style><section><div style="font-size:10px"></div><div style="font-size:11px"></div></section>';
        self::assertSame('Cover', Flow::read($html, new Paper())->firstPageName);
        self::assertEquals([new Paper(100, 100, 0)], Pdf::html($html)->papers);
    }

    #[TestWith(['height:100%'])]
    #[TestWith(['min-height:50%'])]
    #[TestWith(['height:1px;max-height:50%'])]
    #[TestWith(['height:0%;min-height:0%;max-height:0%'])]
    public function testAZeroPercentageBasisLeavesNoRoomForTheChildsBorder(string $size): void
    {
        $css = '@page {size:100px;margin:0} @page Cover {size:200px 100px} section {height:0}';
        $html = '<style>'.$css.'div {page:Cover;'.$size.';border-top:solid calc(1vw - 1px)}</style><section><div></div></section>A';
        $flow = Flow::read($html, new Paper());
        self::assertSame('', $flow->firstPageName);
        [$body] = iterator_to_array($flow);
        [$section] = iterator_to_array($body->children);
        [$child] = iterator_to_array($section->children);
        self::assertSame(0, $child->minimumHeight);
        self::assertSame(0, $child->borderTop);
        self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed height');
        Pdf::html(str_replace('1vw - 1px', '1vw', $html));
    }

    #[TestWith(['border-left:solid calc(5vw - 6px)'])]
    #[TestWith(['border-inline-end:double 5vw'])]
    #[TestWith(['border-right:solid calc(5vw - 5vw)'])]
    public function testAnAncestorInlineBorderCanRuleOutTheChildsCover(string $border): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px}'
            .'section {height:12px;box-sizing:border-box;padding-top:10vw} div {page:Cover;height:100%}';
        foreach (['section', 'main', 'body'] as $selector) {
            $html = '<style>'.$css.$selector.' {'.$border.'}</style><main><section><div></div></section></main>';
            self::assertSame('', Flow::read($html, new Paper())->firstPageName);
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['height:0;border-left:solid 5vw'])]
    #[TestWith(['height:10px;border-bottom:solid calc(5vw - 6px)'])]
    #[TestWith(['border-inline-start:double calc(5vw - 5vw)'])]
    public function testAChildBorderRequiresValidAncestorBordersEvenWithoutAPercentageHeight(string $style): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px} section {'.$style.'}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)}';
        $html = '<style>'.$css.'</style><section><div></div></section>A';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['max-height:50%'])]
    #[TestWith(['height:50%;max-height:0'])]
    #[TestWith(['height:0;max-block-size:50%'])]
    public function testAChildBorderRequiresWholePercentageLimitsEvenWhenTheyCannotGiveItARow(string $size): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px}';
        foreach (['height:12px;box-sizing:border-box;padding-top:10vw', 'height:10vw'] as $parent) {
            foreach (['div' => '<div></div>', 'section::before' => ''] as $selector => $child) {
                $generated = $child === '' ? 'content:"";display:block;' : '';
                $html = '<style>'.$css.'section {'.$parent.'}'.$selector.' {'.$generated.'page:Cover;'.$size
                    .';border-top:solid calc(12px - 10vw)}</style><section>'.$child.'</section>';
                self::assertSame('', Flow::read($html, new Paper())->firstPageName);
                self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
            }
        }
    }

    #[TestWith(['max-height:50%', 'height:1px;max-height:50%'])]
    #[TestWith(['height:50%;max-height:0', 'height:50%'])]
    public function testOnlyTheSecondSiblingNeedsARowOnTheCover(string $first, string $second): void
    {
        $css = self::SHEET.'@page Cover {size:100px} section {height:10px}'
            .'div {page:Cover;border-top:solid calc(10vw - 12px)}';
        $html = '<style>'.$css.'</style><section><div style="'.$first.'"></div><div style="'.$second.'"></div></section>';
        self::assertSame('Cover', Flow::read($html, new Paper())->firstPageName);
        self::assertEquals([new Paper(100, 100, 0)], Pdf::html($html)->papers);
    }

    public function testARequiredBorderStillValidatesThePercentageMaximum(): void
    {
        $css = self::SHEET.'@page Cover {size:110px 100px} section {height:10vw}'
            .'div {page:Cover;max-height:50%;border-top:solid calc(12px - 10vw)} p {page:Cover}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Flow::read('<style>'.$css.'</style><section><div></div><p>A</p></section>', new Paper());
    }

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
        $valid = str_replace('100px 101px', '200px 200px', $html);
        self::assertSame('Label', Flow::read($valid, new Paper())->firstPageName);
        self::assertEquals([new Paper(200, 200, 0)], Pdf::html($valid)->papers);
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
