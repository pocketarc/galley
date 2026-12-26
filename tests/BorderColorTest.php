<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BorderColorTest extends PaginationTestCase
{
    public function testUpstreamDeclarationsAndShorthandExpansions(): void
    {
        $json = file_get_contents(__DIR__.'/../proof/wpt/css/css-borders/parsing/border-color-values.json');
        self::assertIsString($json);
        $cases = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(7, $cases);
        $rgb = [
            'red' => 'ff0000', 'yellow' => 'ffff00', 'green' => '008000', 'blue' => '0000ff',
            'currentcolor' => 'currentcolor',
        ];
        $accepted = $invalid = $transparent = 0;
        $edges = ['border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color'];
        $expected = [
            'border-color:currentcolor' => array_fill_keys($edges, 'currentcolor'),
            'border-color:red yellow green blue' => array_combine($edges, ['ff0000', 'ffff00', '008000', '0000ff']),
        ];
        foreach (['red', 'yellow', 'green', 'blue'] as $index => $color) {
            $property = $edges[$index];
            $expected[$property.':'.$color] = [$property => $rgb[$color]];
        }
        foreach (['block' => ['top', 'bottom'], 'inline' => ['left', 'right']] as $axis => [$start, $end]) {
            $prefix = 'border-'.$axis.'-';
            $first = 'border-'.$start.'-color';
            $last = 'border-'.$end.'-color';
            $expected[$prefix.'start-color:currentcolor'] = [$first => 'currentcolor'];
            $expected[$prefix.'start-color:rgb(2, 3, 4)'] = [$first => '020304'];
            $expected[$prefix.'end-color:#234'] = [$last => '223344'];
            $expected[$prefix.'color:#234'] = [$first => '223344', $last => '223344'];
            $expected[$prefix.'color:rgb(2, 3, 4) rgb(2, 3, 4)'] = [$first => '020304', $last => '020304'];
        }
        foreach ($cases as $source => $pairs) {
            foreach ($pairs as [$name, $value]) {
                if ($source === 'border-color-shorthand.html') {
                    $expanded = array_map(static fn (string $color) => $rgb[$color], $value);
                    $css = 'border-color:'.$name;
                } else {
                    $css = $name.':'.$value;
                    if (str_ends_with($source, '-invalid.html') || str_contains($value, 'transparent')) {
                        try {
                            Declarations::parse($css);
                            self::fail($css);
                        } catch (InvalidArgumentException $error) {
                            self::assertStringContainsString($css, $error->getMessage());
                        }
                        if (str_ends_with($source, '-invalid.html')) {
                            ++$invalid;
                        } else {
                            ++$transparent;
                        }
                        continue;
                    }
                    $expanded = $expected[strtolower($css)];
                }
                self::assertSame($expanded, array_column(Declarations::parse($css), 1, 0), $css);
                ++$accepted;
            }
        }
        self::assertSame([21, 33, 4], [$accepted, $invalid, $transparent]);
    }

    public function testThePageAndParagraphUseTheirOwnColorsOnEachSheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/border-colors-print.html');
        self::assertIsString($html);
        $flow = Flow::read($html, new Paper());
        self::assertFalse($flow->needsSectionPlan());
        self::assertSame($flow->paperFor('', 0), $flow->paperFor('', 1));
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertSame([[['ABCDEF', 16, 26]], [['GHIJKL', 16, 26]]], $this->lines($pages));
        foreach ($pages as $page) {
            self::assertContainsEquals(new Rectangle('008080', 8, 8, 8, 25), $page);
            self::assertContainsEquals(new Rectangle('000080', 88, 8, 12, 25), $page);
        }
        $output = Pdf::html($html)->output();
        self::assertSame(1, substr_count($output, '/S /P '));
        self::assertStringContainsString("0.000000 0.501961 0.000000 rg\n6.00 30.00 69.00 3.00 re f", $output);
        self::assertStringContainsString("1.000000 0.000000 0.000000 rg\n6.00 30.00 69.00 3.00 re f", $output);
        self::assertSame(2, substr_count($output, "0.000000 0.000000 1.000000 rg\n6.00 3.00 69.00 6.00 re f"));
    }

    #[TestWith(['@page'])]
    #[TestWith(['body'])]
    #[TestWith(['p'])]
    public function testUnequalCornersJoinTheOuterAndInnerEdges(string $target): void
    {
        $css = $target.' {color:blue; border:solid; border-width:4px 8px 12px 16px;'
            .'border-color: red currentColor rgb(0 255 0) hsl(60 100% 50%)}';
        $html = '<style>'.$css.'p {height:48px}</style><p>X</p>';
        $pdf = Pdf::html($html, new Paper(120, 80, 8));
        self::assertCount(1, $pdf->papers);
        $output = $pdf->output();
        self::assertStringContainsString("1.000000 0.000000 0.000000 rg\n6.00 51.00 78.00 3.00 re f", $output);
        self::assertStringContainsString("0.000000 1.000000 0.000000 rg\n6.00 6.00 78.00 9.00 re f", $output);
        self::assertStringContainsString("1.000000 1.000000 0.000000 rg\n"
            ."6.00 54.00 m 18.00 51.00 l 18.00 15.00 l 6.00 6.00 l h W n", $output);
        self::assertStringContainsString("0.000000 0.000000 1.000000 rg\n"
            ."84.00 54.00 m 78.00 51.00 l 78.00 15.00 l 84.00 6.00 l h W n", $output);
        self::assertStringContainsString("h W n\n6.00 6.00 12.00 48.00 re f", $output);
        self::assertStringContainsString("h W n\n78.00 6.00 6.00 48.00 re f", $output);
        self::assertStringContainsString('18.00 40.50 Tm <58> Tj', $output);
        self::assertSame(4, substr_count($output, '/Artifact BMC'));
    }

    public function testTheSideBordersEndFlushAtAPageBreak(): void
    {
        $html = '<style>@page {size:100px 40px;margin:4px} @page :first {size:80px 40px}'
            .'p {border:4px solid; border-color:red blue lime yellow}</style><p>A<br>B</p>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $output = $pdf->output();
        self::assertSame(4, substr_count($output, ' l h W n'));
        self::assertStringContainsString('3.00 27.00 m 6.00 24.00 l 6.00 9.00 l 3.00 9.00 l h W n', $output);
        self::assertStringContainsString('57.00 27.00 m 54.00 24.00 l 54.00 9.00 l 57.00 9.00 l h W n', $output);
        self::assertStringContainsString('3.00 27.00 m 6.00 27.00 l 6.00 12.00 l 3.00 9.00 l h W n', $output);
        self::assertStringContainsString('72.00 27.00 m 69.00 27.00 l 69.00 12.00 l 72.00 9.00 l h W n', $output);
    }

    public function testEmptyBlocksStillPaintTheTwoHalvesOfEachCorner(): void
    {
        $html = '<div style="border:4px solid;border-color:blue lime red"></div>';
        $output = Pdf::html($html, new Paper(80, 40, 0))->output();
        self::assertStringContainsString('0.00 30.00 m 3.00 27.00 l 3.00 27.00 l 0.00 24.00 l h W n', $output);
        self::assertStringContainsString('60.00 30.00 m 57.00 27.00 l 57.00 27.00 l 60.00 24.00 l h W n', $output);
    }

    #[TestWith(['border-block-color:red blue; border-inline-color:yellow lime', 'red lime blue yellow'])]
    #[TestWith(['border-inline-color:rgb(255 255 0)color(srgb 0 1 0); border-right-color:red', 'navy red navy yellow'])]
    #[TestWith(['border-color:blue; border-block-start-color:currentColor; color:red', 'red blue blue blue; color:red'])]
    #[TestWith(['border-inline-end-color:lime!important; border-color:red', 'red lime red red'])]
    #[TestWith(['border-color:blue lime; border:solid; color:navy', 'navy'])]
    #[TestWith(['border-color:red#00f#0f0', 'red blue lime blue'])]
    public function testIndividualColorsCascadeAcrossLogicalAndPhysicalNames(string $rule, string $colors): void
    {
        $render = static fn (string $css) => Pdf::html('<style>div {color:navy} p {border:solid;'.$css.'}</style>'
            .'<div><p>X</p></div>')->output();
        self::assertSame($render('border-color:'.$colors), $render($rule));
    }

    #[TestWith(['@page {border-top-color:red blue}'])]
    #[TestWith(['@page {border-inline-color:red}'])]
    #[TestWith(['@page {@top-left {border-right-color:red}}'])]
    #[TestWith(['p {border-color:#fff garbage}'])]
    #[TestWith(['p {border-color:blue rgba(0 0 0 / .5)}'])]
    #[TestWith(['p {border-block-color:transparent}'])]
    #[TestWith(['p {border-inline-end-color:rgb(0 0 0)red}'])]
    #[TestWith(['html {border-bottom-color:blue}'])]
    #[TestWith(['span {border-bottom-color:red}'])]
    public function testInvalidColorsAndContextsFailEvenInInactiveRules(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$rule.'}</style><p><span>A</span></p>');
    }
}
