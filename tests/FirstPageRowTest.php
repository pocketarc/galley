<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\FirstPageResolver;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use stdClass;

final class FirstPageRowTest extends TestCase
{
    private const string SHEETS = '@page {size:120px 100px;margin:0} @page Cover {size:110px 20px}';
    private const string BORDER = 'border-top:solid calc(12px - 10vw)';

    #[TestWith(['border-top:solid calc(360px - 300vw)', ''])]
    #[TestWith(['border-bottom:double calc(252px - 210vw)', ''])]
    #[TestWith(['border-block:solid calc(132px - 110vw)', ''])]
    #[TestWith(['border-block:solid calc(120px - 100vw)', 'Cover'])]
    #[TestWith(['border-top:solid calc(240px - 200vw)', 'Cover'])]
    public function testBothBordersMustFitOnTheFirstSheet(string $border, string $page): void
    {
        foreach (['div' => '<div></div>A', 'em::before' => '<em></em>A'] as $selector => $body) {
            $generated = $selector === 'div' ? '' : 'content:"";display:block;';
            $css = self::SHEETS.$selector.' {'.$generated.'page:Cover;'.$border.'}';
            $this->assertPage($page, '<style>'.$css.'</style>'.$body);
        }
    }

    #[TestWith(['height:0', ''])]
    #[TestWith(['max-height:0', ''])]
    #[TestWith(['height:1px', 'Cover'])]
    #[TestWith(['max-height:1px', 'Cover'])]
    #[TestWith(['height:1px;max-height:0', ''])]
    #[TestWith(['height:0;min-height:1px', 'Cover'])]
    #[TestWith(['max-height:0;min-height:1px', 'Cover'])]
    #[TestWith(['height:1px;box-sizing:border-box;padding-top:1px', ''])]
    #[TestWith(['max-height:2px;box-sizing:border-box;border-block:solid 1px', ''])]
    #[TestWith(['height:1px;padding-block:1px', 'Cover'])]
    #[TestWith(['max-height:1px;border-block:solid 1px', 'Cover'])]
    #[TestWith(['height:20px;padding-top:1px', ''])]
    #[TestWith(['padding-top:20px', ''])]
    #[TestWith(['padding-bottom:20px', ''])]
    public function testAnEmptyRowMustFitInsideEachAncestor(string $limit, string $page): void
    {
        $css = self::SHEETS.'section {'.$limit.'} div {page:Cover;'.self::BORDER.'}';
        foreach (['<div></div>', '<aside><div></div></aside>'] as $block) {
            $this->assertPage($page, '<style>'.$css.'</style><section>'.$block.'</section>A');
        }
    }

    #[TestWith(['height:1px', 'padding-top:1px'])]
    #[TestWith(['max-height:1px', 'border-bottom:solid 1px'])]
    #[TestWith(['max-height:1px', 'height:100%;padding-bottom:1px'])]
    #[TestWith(['height:2px', 'max-height:1px;box-sizing:border-box;padding-top:1px'])]
    public function testInsetsAndLimitsOnDifferentAncestorsCanLeaveNoSpace(string $outer, string $inner): void
    {
        $css = self::SHEETS.'main {'.$outer.'} section {'.$inner.'} div {page:Cover;'.self::BORDER.'}';
        $this->assertPage('', '<style>'.$css.'</style><main><section><div></div></section></main>A');
    }

    #[TestWith(['height:100%', ''])]
    #[TestWith(['min-height:100%', ''])]
    #[TestWith(['height:2px;max-height:100%', ''])]
    #[TestWith(['height:100%;box-sizing:border-box', 'Cover'])]
    #[TestWith(['min-height:100%;box-sizing:border-box', 'Cover'])]
    public function testBorderBoxSizingDeterminesWhetherTheChildFits(string $size, string $page): void
    {
        $css = self::SHEETS.'section {height:12px;box-sizing:border-box;padding-top:10vw}'
            .'div {page:Cover;'.$size.';'.self::BORDER.'}';
        $this->assertPage($page, '<style>'.$css.'</style><section><div></div></section>A');
    }

    #[TestWith(['A', 'Cover'])]
    #[TestWith(['<span>A</span>', 'Cover'])]
    #[TestWith(['<p style="height:1px"></p>', 'Cover'])]
    #[TestWith(['<span></span>A', 'Cover'])]
    #[TestWith(['<span></span>', ''])]
    #[TestWith(['<em><span> </span></em>', ''])]
    #[TestWith(['<p style="height:0"></p>', ''])]
    #[TestWith(['<p style="height:100%"></p>', ''])]
    #[TestWith(['<p style="height:10px;max-height:0"></p>', ''])]
    #[TestWith(['<p style="border-top:solid calc(1px - 1px)"></p>', ''])]
    #[TestWith(['<p style="border-block:solid calc(10vw - 12px)"></p>', ''])]
    #[TestWith(['<p style="border-block:solid calc(10vw - 10px)"></p>', 'Cover'])]
    #[TestWith(['<aside><p style="border-bottom:solid calc(20vh - 5px)"></p></aside>', ''])]
    #[TestWith(['<p style="border-top:solid calc(-1px)"></p>A', 'Cover'])]
    #[TestWith(['<p hidden>A</p>', ''])]
    public function testTheBottomInsetBelongsToTheLastRow(string $following, string $page): void
    {
        $css = self::SHEETS.'section {padding-bottom:20px} div {page:Cover;'.self::BORDER.'}';
        $this->assertPage($page, '<style>'.$css.'</style><section><div></div>'.$following.'</section>A');
    }

    #[TestWith(['<aside style="margin-bottom:20px"></aside>', ''])]
    #[TestWith(['<aside style="margin-top:20px"></aside>', ''])]
    #[TestWith(['<aside style="margin-bottom:20vh"></aside>', 'Cover'])]
    #[TestWith(['<aside style="margin-bottom:20vw"></aside>', ''])]
    #[TestWith(['<aside><p style="margin-bottom:20px"></p></aside>', ''])]
    #[TestWith(['<aside style="margin-bottom:19px"></aside><p style="margin-top:19px"></p>', 'Cover'])]
    #[TestWith(['<aside hidden style="margin-bottom:20px"></aside>', 'Cover'])]
    public function testOpeningMarginsIncludeEarlierEmptyBlocks(string $before, string $page): void
    {
        $css = self::SHEETS.'div {page:Cover;margin-top:1px;'.self::BORDER.'}';
        $this->assertPage($page, '<style>'.$css.'</style>'.$before.'<div></div>A');
    }

    #[TestWith(['margin-top:10px', '<div></div>'])]
    #[TestWith(['', '<aside style="margin-bottom:10px"></aside><div></div>'])]
    public function testTheOpeningRowCanExceedAMaximumBeforeTheLastRow(string $margin, string $body): void
    {
        $css = self::SHEETS.'section {max-height:10px;display:flow-root} div {page:Cover;'.$margin.'}'
            .'div, p {'.self::BORDER.'}';
        $this->assertPage('', '<style>'.$css.'</style><section>'.$body.'<p></p></section>A');
    }

    public function testAnEarlierMarginCanRuleOutOnlyTheShorterSheet(): void
    {
        $css = self::SHEETS.'@page Tall {size:110px 100px} aside {margin-bottom:20px}'
            .'div {page:Cover;border-top:solid calc(10px - 20vh)} p {page:Tall;'.self::BORDER.'}';
        $html = '<style>'.$css.'</style><aside></aside><div></div><p></p>A';
        self::assertSame('Tall', Flow::read($html, new Paper())->firstPageName);
        self::assertEquals(new Paper(110, 100, 0), Pdf::html($html)->papers[0]);
    }

    #[TestWith(['height:1px', 2, ''])]
    #[TestWith(['height:2px', 2, 'Cover'])]
    #[TestWith(['height:3px', 4, ''])]
    #[TestWith(['max-height:1px', 2, ''])]
    #[TestWith(['max-height:2px', 2, 'Cover'])]
    #[TestWith(['height:3px;max-height:2px', 3, ''])]
    #[TestWith(['height:3px;box-sizing:border-box;padding-block:1px', 2, ''])]
    public function testTheOpeningBlockMustAccommodateAllItsRows(string $limit, int $rows, string $page): void
    {
        $css = self::SHEETS.'section {'.$limit.'} div {page:Cover;'.self::BORDER.'}';
        $children = str_repeat('<div></div>', $rows);
        foreach ([$children, '<aside>'.$children.'</aside>'] as $body) {
            $this->assertPage($page, '<style>'.$css.'</style><section>'.$body.'</section>A');
        }
    }

    public function testTheLastMarginCanExceedTheOpeningBlocksFixedHeight(): void
    {
        $css = self::SHEETS.'section {height:2px} div {page:Cover;'.self::BORDER.'}';
        $this->assertPage('', '<style>'.$css.'</style><section><div></div><div style="margin-bottom:1px"></div></section>A');
    }

    public function testARequiredGroupStillReportsTheLastRowsHeightError(): void
    {
        $css = self::SHEETS.'section {height:12px} div {page:Cover;border-top:solid calc(10vw - 4px)}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed height');
        Pdf::html('<style>'.$css.'</style><section><div></div><div></div></section>A');
    }

    #[TestWith([30, 'Cover', 2, ''])]
    #[TestWith([29, '', 1, ''])]
    #[TestWith([30, 'Cover', 2, 'div + div {break-before:page}'])]
    #[TestWith([29, '', 1, 'div + div {break-before:page}'])]
    #[TestWith([29, '', 1, 'div:first-child {break-after:page}'])]
    #[TestWith([29, '', 1, 'div + div {page:Other}'])]
    public function testTheOpeningMaximumIncludesRowsOnTheNextSheet(int $limit, string $page, int $count, string $break): void
    {
        $css = self::SHEETS.'section {max-height:'.$limit.'px} div {page:Cover;border-top:solid calc(180px - 150vw)}'.$break;
        $html = '<style>'.$css.'</style><section><div></div><div></div></section>';
        $this->assertPage($page, $html);
        self::assertCount($count, Pdf::html($html)->papers);
    }

    #[TestWith([44, '', 1])]
    #[TestWith([45, 'Cover', 3])]
    public function testAnOpeningMaximumCanSpanSeveralForcedBreaks(int $limit, string $page, int $count): void
    {
        $css = self::SHEETS.'main {max-height:'.$limit.'px} section {max-height:30px}'
            .'div {page:Cover;break-before:page;border-top:solid calc(180px - 150vw)}';
        $html = '<style>'.$css.'</style><main><section><div></div><div></div></section><div></div></main>';
        $this->assertPage($page, $html);
        self::assertCount($count, Pdf::html($html)->papers);
    }

    #[TestWith(['margin-bottom:200px'])]
    #[TestWith(['margin-top:200px'])]
    #[TestWith(['font-size:20px;margin-block-end:10em'])]
    #[TestWith(['margin-block:180vw'])]
    #[TestWith(['margin-block:100vh'])]
    public function testCollapsedMarginsRuleOutShortSheetsBeforeLayout(string $style): void
    {
        $pages = $blocks = '';
        for ($i = 0; $i < 64; ++$i) {
            $pages .= '@page Cover'.$i.' {size:110px '.(100 + $i).'px}';
            $blocks .= '<p style="page:Cover'.$i.'"></p>';
        }
        $html = '<!doctype html><style>@page {size:120px 300px;margin:0}'.$pages
            .'aside {'.$style.'} p {'.self::BORDER.'}</style>'.str_repeat('<div></div>', 64)
            .'<aside></aside>'.$blocks.($style === 'margin-block:100vh' ? '' : 'A');
        $document = HTMLDocument::createFromString($html);
        $calls = 0;
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static function () use (&$calls): void {
            ++$calls;
            throw new InvalidArgumentException();
        });
        self::assertSame('', $resolver->resolve($document->documentElement, $document->body, ''));
        self::assertSame(0, $calls);
        self::assertEquals([new Paper(120, 300, 0)], Pdf::html($html)->papers);
    }

    #[TestWith(['100vh', false, 1])]
    #[TestWith(['115vh', false, 0])]
    #[TestWith(['100vh', true, 0])]
    #[TestWith(['100vh', true, 0, 'div {width:100vmin}'])]
    #[TestWith(['100vmax', true, 0])]
    #[TestWith(['115px', true, 0])]
    #[TestWith(['100%', true, 0])]
    #[TestWith(['110px', true, 0, 'aside {border-left:solid calc(5vw - 5vw)}'])]
    #[TestWith(['110px', true, 0, 'aside {border-right:solid calc(5vw - 6px)}'])]
    #[TestWith(['110px', true, 64, 'aside {border-left:solid calc(10vw - 10vw)}'])]
    #[TestWith(['110px', true, 4, 'aside {border-left:solid calc(5vh - 5vh)}'])]
    public function testEquivalentSheetsShareOpeningMeasurements(
        string $width, bool $varyHeight, int $expected, string $prefix = '',
    ): void {
        $pages = $blocks = '';
        for ($i = 0; $i < 64; ++$i) {
            $pages .= '@page Cover'.$i.' {size:110px '.($varyHeight ? 120 + $i : 100).'px}';
            $blocks .= '<p style="page:Cover'.$i.';margin-top:'.$i.'px"></p>';
        }
        $aside = $width === '100%' ? '<aside><div style="width:115px"></div></aside>' : '<aside></aside>';
        $blocks = '<section style="height:1px">'.$blocks.'</section>';
        $html = '<!doctype html><style>@page {size:120px 100px;margin:0}'.$pages.$prefix
            .'aside {width:'.$width.'} p {'.self::BORDER.'}</style>'.str_repeat('<div></div>', 64).$aside.$blocks.'A';
        $document = HTMLDocument::createFromString($html);
        $calls = 0;
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()),
            static function (string $name, Paper $paper) use (&$calls): void {
                ++$calls;
                if ($paper->printableWidthPx < 115) {
                    throw new InvalidArgumentException();
                }
            });
        self::assertSame('', $resolver->resolve($document->documentElement, $document->body, ''));
        self::assertSame($expected, $calls);
        self::assertEquals([new Paper(120, 100, 0)], Pdf::html($html)->papers);
    }

    #[TestWith(['aside {width:100vh}'])]
    #[TestWith(['aside {width:100%} section {width:100vh}'])]
    #[TestWith(['aside {width:100px;border-right:solid calc(100vh - 100px)}'])]
    #[TestWith(['aside {border-right:solid calc(1vh - 1vh)}'])]
    public function testAnEarlierWidthCanDependOnTheSheetHeight(string $style): void
    {
        $css = '@page {size:120px 100px;margin:0} @page Tall {size:110px 120px} @page Short {size:110px 100px}'
            .$style.'div {page:Tall;border-top:solid calc(100vh - 100px)} p {page:Short;'.self::BORDER.'}';
        $html = '<style>'.$css.'</style><section><aside></aside></section><div></div><p></p>A';
        self::assertSame('Short', Flow::read($html, new Paper())->firstPageName);
        self::assertEquals(new Paper(110, 100, 0), Pdf::html($html)->papers[0]);
    }

    #[TestWith(['margin-top:0'])]
    #[TestWith(['margin-block:1px'])]
    #[TestWith(['margin-top:10vw'])]
    public function testDistinctChildMarginsReuseAncestorMeasurements(string $margin): void
    {
        $count = 64;
        $children = '';
        for ($i = 0; $i < $count; ++$i) {
            $children .= '<p style="margin-top:'.(20 + $i).'px"></p>';
        }
        $html = '<!doctype html><style>'.self::SHEETS.'section {'.$margin.'} p {page:Cover;'.self::BORDER.'}</style>'
            .str_repeat('<section>', $count).$children.str_repeat('</section>', $count);
        $document = HTMLDocument::createFromString($html);
        $styles = new Stylesheet($document, new Paper());
        $resolver = new FirstPageResolver($styles);
        $parent = null;
        foreach ($document->querySelectorAll('section') as $block) {
            [$parent] = $resolver->firstPageContext($block, $parent);
        }
        $key = new stdClass();
        $calls = 0;
        $sheetKey = static function () use ($key, &$calls): object {
            ++$calls;

            return $key;
        };
        foreach ($document->querySelectorAll('p') as $block) {
            [$context] = $resolver->firstPageContext($block, $parent);
            try {
                $context->row->check('Cover', $styles, $styles->paperFor('Cover', 0), $sheetKey);
                self::fail();
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('printable area', $error->getMessage());
            }
        }
        self::assertLessThanOrEqual(3 * $count, $calls);
        $this->assertPage('', $html);
    }

    #[TestWith(['', 'margin-top:5px', 'margin-top:6px', 15, ''])]
    #[TestWith(['', 'margin-top:5px', 'margin-top:6px', 14, 'Cover'])]
    #[TestWith(['', 'display:flow-root;margin-top:5px', 'margin-top:6px', 14, ''])]
    #[TestWith(['height:10px', 'margin-bottom:5px', '', 6, ''])]
    #[TestWith(['height:10px', 'margin-bottom:5px', '', 5, 'Cover'])]
    #[TestWith(['max-height:10px', 'margin-bottom:5px', '', 10, 'Cover'])]
    #[TestWith(['max-height:10px;display:flow-root', 'margin-bottom:5px', '', 10, ''])]
    public function testOnlyUncollapsedMarginsTakeUpExtraSpace(
        string $outer, string $inner, string $child, int $width, string $page,
    ): void {
        $border = 'calc('.(12 * $width).'px - '.(10 * $width).'vw)';
        $css = self::SHEETS.'main {'.$outer.'} section {'.$inner.'} div {page:Cover;border-top:solid '.$border.';'.$child.'}';
        $this->assertPage($page, '<style>'.$css.'</style><main><section><div></div></section></main>');
    }

    #[TestWith(['margin-top:20px', 'margin-top:19px'])]
    #[TestWith(['margin-top:1lh;line-height:20px', 'margin-top:1lh;line-height:19px'])]
    public function testTheSecondSiblingCanFitWithASmallerMargin(string $first, string $second): void
    {
        $css = self::SHEETS.'div {page:Cover;'.self::BORDER.'}';
        $html = '<style>'.$css.'</style><div style="'.$first.'"></div><div style="'.$second.'"></div>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        Flow::read($html, new Paper());
    }

    #[TestWith(['', 'calc(30vw)', 'does not fit'])]
    #[TestWith(['height:0', 'calc(10vw)', 'fixed height'])]
    #[TestWith(['max-height:0', 'calc(10vw)', 'maximum height'])]
    public function testARequiredRowKeepsTheLayoutError(string $limit, string $width, string $message): void
    {
        $css = self::SHEETS.'section {'.$limit.'} div {page:Cover;border-top:solid '.$width.'}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html('<style>'.$css.'</style><section><div></div></section>A');
    }

    private function assertPage(string $page, string $html): void
    {
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        $pdf = Pdf::html($html);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), $pdf->output());
        } else {
            self::assertEquals(new Paper(110, 20, 0), $pdf->papers[0]);
        }
    }
}
