<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BoxSizingTest extends TestCase
{
    private function upstreamValues(string $kind, int $count): array
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-sizing/parsing/box-sizing-'.$kind.'.html');
        self::assertIsString($html);
        preg_match_all('/test_'.$kind.'_value\("box-sizing", "([^"]+)"\);/', $html, $matches);
        self::assertCount($count, $matches[1]);

        return $matches[1];
    }

    public function testUpstreamKeywords(): void
    {
        foreach ($this->upstreamValues('valid', 2) as $value) {
            self::assertSame([['box-sizing', $value, false]], Declarations::parse('box-sizing: '.$value));
            self::assertSame([['box-sizing', $value, false]], Declarations::parse('box-sizing: '.$value, page: true));
            self::assertSame([['@top-left.box-sizing', $value, false]],
                Declarations::marginBox('top-left', 'box-sizing: '.$value, []));
        }
        foreach ($this->upstreamValues('invalid', 7) as $value) {
            foreach ([false, true] as $page) {
                try {
                    Declarations::parse('box-sizing: '.$value, page: $page);
                    self::fail($value);
                } catch (InvalidArgumentException $exception) {
                    self::assertStringContainsString($value, $exception->getMessage());
                }
            }
            try {
                Declarations::marginBox('top-left', 'box-sizing: '.$value, []);
                self::fail($value);
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('page margin box', $exception->getMessage());
            }
        }
    }

    public function testOrderSummaryFillsExactlyOneSheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/box-sizing-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(1, $pages);
        $lines = array_filter($pages[0], static fn ($item) => $item instanceof TextLine);
        self::assertSame(['Order 1042', 'Total 42'], array_column($lines, 'text'));
        self::assertEquals([35, 209], array_column($lines, 'leftPx'));
        self::assertEquals([43, 78], array_column($lines, 'baselinePx'));
        self::assertContainsEquals(new Rectangle('000080', 20, 50, 150, 5), $pages[0]);
        self::assertContainsEquals(new Rectangle('000080', 20, 105, 300, 5), $pages[0]);
        self::assertContainsEquals(new Rectangle('ffff00', 25, 60, 290, 45), $pages[0]);
    }

    public function testBoxSizingCascadesButChildrenDefaultToContentBox(): void
    {
        $html = '<style>body { box-sizing:border-box; width:100%; padding:0 10px }'
            .'div { BOX-SIZING:Border-Box !important; width:100%; padding-left:4px; padding-right:12px; border:2px solid }'
            .'p { width:50%; padding-left:8px; border:1px solid; text-align:right }</style>'
            .'<div style="box-sizing:content-box"><p>X</p></div>';
        $reference = '<body style="width:100px; padding:0 10px">'
            .'<div style="width:80px; padding-left:4px; padding-right:12px; border:2px solid">'
            .'<p style="width:40px; padding-left:8px; border:1px solid; text-align:right">X</p></div>';
        $paper = new Paper(120, 80, 0);
        self::assertSame(Pdf::html($reference, $paper)->output(), Pdf::html($html, $paper)->output());
    }

    #[TestWith(['inherit'])]
    #[TestWith(['INHERIT'])]
    #[TestWith(['\69 nherit'])]
    #[TestWith(['var(--sizing, inherit)'])]
    #[TestWith(['inherit !important; box-sizing: content-box'])]
    public function testBlocksInheritBoxSizingFromTheirParent(string $value): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/box-sizing-print.html');
        self::assertIsString($html);
        $child = str_replace('box-sizing: border-box', 'box-sizing: '.$value, $html, $count);
        self::assertSame(1, $count);
        $actual = str_replace('<style>', '<style>@supports (box-sizing:inherit) { body { box-sizing: border-box } }', $child);
        self::assertSame(Pdf::html($html)->output(), Pdf::html($actual)->output());
    }

    public function testBoxSizingInheritsFromTheImmediateParentAndDefaultsToContentBox(): void
    {
        $html = '<style>html{box-sizing:inherit}body{box-sizing:border-box}div{box-sizing:inherit}'
            .'b,p{display:block;box-sizing:inherit;width:60px;padding:0 8px;background:navy}</style>'
            .'<div><p>A</p><section><p>B</p></section><span><b>C</b></span></div>';
        [$page] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        $boxes = array_filter($page, static fn ($item) => $item instanceof Rectangle);
        self::assertEquals([60, 76, 76], array_column($boxes, 'widthPx'));
    }

    #[TestWith(['initial'])]
    #[TestWith(['unset'])]
    #[TestWith(['var(--missing)'])]
    public function testInheritedBoxSizingCanBeReset(string $value): void
    {
        $html = '<style>section{box-sizing:border-box}p{width:60px;padding:4px;background:red;'
            .'box-sizing:inherit;box-sizing:'.$value.'}</style><section><p>X</p></section>';
        self::assertSame(Pdf::html(str_replace($value, 'content-box', $html))->output(), Pdf::html($html)->output());
    }

    public function testGeneratedBlocksInheritBoxSizingFromTheirOriginatingElement(): void
    {
        $html = '<style>p{box-sizing:border-box}p::before,p::after{content:"X";display:block;box-sizing:inherit;'
            .'width:100%;padding:0 8px;border:2px solid}</style><p>Y</p>';
        self::assertSame(Pdf::html(str_replace('inherit', 'border-box', $html))->output(), Pdf::html($html)->output());
    }

    public function testGalleyAppliesInheritedBoxSizingBeforeResolvingPercentageHeights(): void
    {
        $html = '<style>html{height:100%;box-sizing:border-box}body,section,p{box-sizing:inherit;height:100%;padding:4px;'
            .'border:1px solid}p{background:navy}</style><section><p>A</p></section>';
        $paper = new Paper(140, 90, 0);
        [$page] = iterator_to_array(TextLayout::pages(Flow::read($html, $paper)));
        self::assertContainsEquals(new Rectangle('000080', 11, 11, 118, 68), $page);
        $reference = str_replace('inherit', 'border-box', $html);
        self::assertSame(Pdf::html($reference, $paper)->output(), Pdf::html($html, $paper)->output());
    }

    public function testInheritedBoxSizingAppliesToHiddenContentAndDisclosures(): void
    {
        $html = '<style>details{box-sizing:border-box}details::details-content,p{width:100%;box-sizing:inherit;'
            .'padding:4px;border:2px solid}p{content-visibility:hidden;height:32px}</style>'
            .'<details open><summary>A</summary><p>B</p></details>C';
        self::assertSame(Pdf::html(str_replace('inherit', 'border-box', $html))->output(), Pdf::html($html)->output());
    }

    public function testAutoDimensionsStillUseTheAvailableSpaceAndContentHeight(): void
    {
        $body = '<p style="margin:0 8px; padding:0 3px; border:2px solid; width:auto; height:auto">12345678901</p>';
        $paper = new Paper(120, 80, 0);
        $expected = Pdf::html($body, $paper)->output();
        foreach (['content-box', 'border-box'] as $value) {
            self::assertSame($expected, Pdf::html('<style>p { box-sizing:'.$value.' }</style>'.$body, $paper)->output());
        }
    }

    public function testMinimumHeightCanRaiseTheFixedHeightAndBordersCannotShrink(): void
    {
        $style = '<style>div { border:2px solid } p { border:3px solid }</style>';
        $actual = '<div style="box-sizing:border-box; height:20px; min-height:44px">A<br>B</div>'
            .'<p style="box-sizing:border-box; height:1px"></p>C';
        $reference = '<div style="height:40px">A<br>B</div><p style="height:0"></p>C';
        self::assertSame(Pdf::html($style.$reference)->output(), Pdf::html($style.$actual)->output());
    }

    #[TestWith([81])]
    #[TestWith([100])]
    #[TestWith([101])]
    public function testBorderBoxMinimumMustFitEvenWhenTheParagraphCanSplit(int $minimum): void
    {
        $html = '<p style="box-sizing:border-box; min-height:'.$minimum.'px; border:50px solid">A<br>B</p>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        Pdf::html($html, new Paper(200, 80, 0));
    }

    #[TestWith(['', [['X', 'A'], ['B']]])]
    #[TestWith(['min-height:0', [['X', 'A'], ['B']]])]
    #[TestWith(['min-height:80px', [['X', 'A'], ['B']]])]
    #[TestWith(['min-height:100px', [['X'], ['A'], ['B']]])]
    public function testBorderBoxMinimumReservesSpaceOnTheFirstFragment(string $minimum, array $expected): void
    {
        $html = 'X<p style="box-sizing:border-box; border:50px solid; '.$minimum.'">A<br>B</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(200, 100, 0))));
        self::assertSame($expected, array_map(static fn (array $page) => array_column($page, 'text'), $pages));
    }

    public function testPercentageWidthRewrapsAfterSubtractingTheSamePaddingAndBordersOnEachSheet(): void
    {
        $html = '<style>@page { size:112px 22px; margin:0 } @page :first { width:64px }'
            .'p { box-sizing:border-box; width:100%; padding:0 6px; border:2px solid; background:yellow }</style>'
            .'<p>123456789012345</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['12345'], array_column($pages[0], 'text'));
        self::assertSame(['6789012345'], array_column($pages[1], 'text'));
        self::assertContainsEquals(new Rectangle('ffff00', 2, 2, 60, 20), $pages[0]);
        self::assertContainsEquals(new Rectangle('ffff00', 2, 0, 108, 20), $pages[1]);
        self::assertSame(1, substr_count(Pdf::html($html)->output(), '/S /P '));
    }

    public function testEmptyBlocksWithEqualInsetsCanHaveDifferentContentWidths(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('wide enough for at least one character');
        Pdf::html('<style>p { width:50%; box-sizing:border-box }</style>A<div style="break-before:page">'
            .'<p style="padding-left:12px"></p><p style="margin-left:12px"></p>B</div>', new Paper(40, 40, 0));
    }

    #[DataProvider('invalidSizes')]
    public function testInvalidSizesAndUnsupportedDeclarationsAreRejected(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, new Paper(120, 80, 0));
    }

    public static function invalidSizes(): iterable
    {
        yield ['<p style="box-sizing:border-box; width:100%; margin-left:1px; padding:0 8px">X</p>'];
        yield ['<p style="box-sizing:content-box; width:100%; border:1px solid">X</p>'];
        yield ['<p style="box-sizing:border-box; width:29px; padding:0 10px"></p>'];
        yield ['<p style="box-sizing:border-box; width:4px; border:3px solid">X</p>'];
        yield ['<p style="box-sizing:border-box; height:23px; border:2px solid">X</p>'];
        yield ['<p style="box-sizing:border-box; min-height:81px; border:2px solid"></p>'];
        yield ['<style>@page :left { width:121px }</style>A<p style="break-before:page; box-sizing:border-box; width:50%">B</p>'];
        yield ['<style>@page :left { width:20px }</style>A<p style="break-before:page; box-sizing:border-box; width:100%; padding:0 6px">B</p>'];
        yield ['<style>@media screen { p { box-sizing:padding-box } }</style>'];
        yield ['<style>@page { box-sizing:padding-box }</style>'];
        yield ['<style>@page { @top-left { box-sizing:padding-box } }</style>'];
        yield ['<html style="box-sizing:padding-box">X</html>'];
        yield ['<style>.word { box-sizing:content-box }</style><span class="word">X</span>'];
    }
}
