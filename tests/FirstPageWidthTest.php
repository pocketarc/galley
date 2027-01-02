<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\FirstPageResolver;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use stdClass;

final class FirstPageWidthTest extends TestCase
{
    private const string SHEETS = '@page {size:120px 100px;margin:0} @page Cover {size:110px 100px}';
    private const string BORDER = 'page:Cover;border-top:solid calc(12px - 10vw);';

    #[TestWith(['<aside style="width:115px"></aside>'])]
    #[TestWith(['<aside style="padding-left:5%"></aside>'])]
    #[TestWith(['<aside><p style="min-width:115px"></p></aside>'])]
    #[TestWith(['<aside style="width:50%"><p style="width:60px"></p></aside>'])]
    #[TestWith(['<aside style="width:115px;border-block:solid calc(1px - 1px)"></aside>'])]
    #[TestWith(['<aside style="border-right:solid calc(5vw - 5vw)"></aside>'])]
    public function testEarlierEmptyBlocksStillNeedToFitTheOpeningSheet(string $before): void
    {
        $css = self::SHEETS.'div {'.self::BORDER.'}';
        $html = '<style>'.$css.'</style>'.$before.'<div></div>A';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
    }

    public function testARequiredOpeningRowStillChecksEarlierWidths(): void
    {
        $css = self::SHEETS.'aside {width:115px} div {page:Cover;border-top:solid calc(10vw)}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('wide enough');
        Pdf::html('<style>'.$css.'</style><aside></aside><div></div>A');
    }

    #[TestWith(['100vh - 100vh'])]
    #[TestWith(['100vmin + 100vmax - 100vh - 100vw'])]
    #[TestWith(['1em - 16px - 100vh'])]
    public function testDifferentSheetHeightsShareTheSameHorizontalMeasurements(string $border): void
    {
        $count = 64;
        $pages = $children = '';
        for ($i = 0; $i < $count; ++$i) {
            $pages .= '@page Cover'.$i.' {size:110px '.(100 + $i).'px}';
            $children .= '<p style="page:Cover'.$i.'"></p>';
        }
        $html = '<!doctype html><style>@page {size:120px 100px;margin:0}'.$pages
            .'section {border-left:solid calc('.$border.')} div {width:100%}'
            .'p {width:115px;border-top:solid calc(12px - 10vw)}</style><section>'
            .str_repeat('<div>', $count).$children.str_repeat('</div>', $count).'</section>A';
        $document = HTMLDocument::createFromString($html);
        $styles = new Stylesheet($document, new Paper());
        $resolver = new FirstPageResolver($styles);
        $breaker = new LineBreaker($styles->font, $styles->fontSizePx, $styles->lineHeightPx);
        [$parent] = $resolver->firstPageContext($document->querySelector('section'), null);
        foreach ($document->querySelectorAll('div') as $block) {
            [$parent] = $resolver->firstPageContext($block, $parent);
        }
        $calls = 0;
        $keys = [];
        $sheetKey = static function (string $name, int $axes) use (&$calls, &$keys, $styles): object {
            ++$calls;
            $paper = $styles->paperFor($name, 0);
            $height = $axes & Length::VIEWPORT_HEIGHT ? $paper->printableHeightPx : 0;

            return $keys[$paper->printableWidthPx][$height] ??= new stdClass();
        };
        foreach ($document->querySelectorAll('p') as $child) {
            [$context] = $resolver->firstPageContext($child, $parent);
            try {
                $context->width->resolve($styles->pageName($child), $styles, $sheetKey, $breaker);
                self::fail();
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('wide enough', $error->getMessage());
            }
        }
        self::assertLessThanOrEqual(3 * $count + 1, $calls);
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertEquals([new Paper(120, 100, 0)], Pdf::html($html)->papers);
    }

    public function testSharingAnAncestorsWidthDoesNotSkipFractionalTermChecks(): void
    {
        $css = self::SHEETS.'@page Odd {size:110px 101px} section {border-right:solid calc(50vh - 50vh)}'
            .'p {'.self::BORDER.'} div {page:Odd;border-top:solid calc(100vh - 100px)}';
        $html = '<style>'.$css.'</style><section><div></div><p></p></section>';
        self::assertSame('Cover', Flow::read($html, new Paper())->firstPageName);
        self::assertEquals([new Paper(110, 100, 0)], Pdf::html($html)->papers);
    }

    #[TestWith(['padding-left:5%'])]
    #[TestWith(['padding-inline-end:5%'])]
    #[TestWith(['margin-inline-start:5%'])]
    #[TestWith(['margin-right:5%'])]
    #[TestWith(['width:15%'])]
    #[TestWith(['min-inline-size:15%'])]
    #[TestWith(['max-width:15%'])]
    #[TestWith(['text-indent:5%'])]
    #[TestWith(['text-indent:calc(5% + 1em)'])]
    public function testAHorizontalPercentageCanRuleOutTheCover(string $style): void
    {
        foreach (['div' => '<div></div>A', 'em::before' => '<em></em>A'] as $selector => $body) {
            $generated = $selector === 'div' ? '' : 'content:"";display:block;';
            $html = '<style>'.self::SHEETS.$selector.' {'.$generated.self::BORDER.$style.'}</style>'.$body;
            self::assertSame('', Flow::read($html, new Paper())->firstPageName);
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['section {width:50%}', 'padding-left:10%', ''])]
    #[TestWith(['html {max-width:50%}', 'padding-inline-end:10%', ''])]
    #[TestWith(['body {width:100%;box-sizing:border-box;padding-inline:5px}', 'padding-inline-start:5%', 'Cover'])]
    #[TestWith(['section {width:100px;margin-inline:auto}', 'width:15%', 'Cover'])]
    #[TestWith(['section {width:50%;min-width:100px}', 'margin-inline:5%', 'Cover'])]
    #[TestWith(['section {border-inline:solid calc(5px)}', 'padding-inline:5%', 'Cover'])]
    #[TestWith(['main {margin-right:5%}', '', ''])]
    #[TestWith(['section {text-indent:10%}', 'width:50%', ''])]
    #[TestWith(['section {text-indent:10%}', 'width:50%;text-indent:0', 'Cover'])]
    #[TestWith(['', 'width:50%;text-indent:10%', ''])]
    public function testPercentagesUseTheContainingBlocksContentWidth(string $parent, string $child, string $page): void
    {
        foreach (['div' => '<div></div>', 'em::before' => '<em></em>'] as $selector => $body) {
            $generated = $selector === 'div' ? '' : 'content:"";display:block;';
            $css = self::SHEETS.$parent.$selector.' {'.$generated.self::BORDER.$child.'}';
            $html = '<style>'.$css.'</style><main><section>'.$body.'</section></main>A';
            self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
            self::assertEquals(new Paper($page === '' ? 120 : 110, 100, 0), Pdf::html($html)->papers[0]);
        }
    }

    #[TestWith(['main'])]
    #[TestWith(['section'])]
    #[TestWith(['div'])]
    public function testAPercentageHeightAlsoChecksHorizontalPercentages(string $selector): void
    {
        $css = self::SHEETS.$selector.' {padding-right:5%}'
            .'section {height:12px;box-sizing:border-box;padding-top:10vw} div {page:Cover;height:100%}';
        $html = '<style>'.$css.'</style><main><section><div></div></section></main>';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['width:115px'])]
    #[TestWith(['padding-left:105px'])]
    #[TestWith(['width:10%;padding-left:100px'])]
    #[TestWith(['font-size:190px'])]
    public function testTheBlockAndItsAncestorsMustFitOnTheCover(string $style): void
    {
        foreach (['main', 'div'] as $selector) {
            $css = self::SHEETS.$selector.' {'.$style.'} div {'.self::BORDER.'}';
            $html = '<style>'.$css.'</style><main><div></div></main>A';
            self::assertSame('', Flow::read($html, new Paper())->firstPageName);
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    public function testARequiredPercentageRowStillReportsTheWidthError(): void
    {
        $css = self::SHEETS.'section {height:12px} div {page:Cover;height:100%;width:115px}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('wide enough for at least one character');
        Pdf::html('<style>'.$css.'</style><section><div></div></section>');
    }

    #[TestWith(['padding-inline-start:5%', 'padding-left:10%'])]
    #[TestWith(['width:50%;text-indent:10%', 'width:100px;text-indent:10%'])]
    #[TestWith(['padding-left:5%', ''])]
    #[TestWith(['padding-left:5%', 'padding-left:5%;padding-left:0'])]
    #[TestWith(['padding-left:5%', 'width:20px'])]
    public function testTheSecondSiblingCanRequireTheCover(string $first, string $second): void
    {
        $css = self::SHEETS.'section {height:10px} div {'.self::BORDER.'}';
        $html = '<style>'.$css.'</style><section><div style="'.$first.'"></div><div style="'.$second.'"></div></section>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Flow::read($html, new Paper());
    }
}
