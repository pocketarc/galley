<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BorderShorthandTest extends PaginationTestCase
{
    public function testUpstreamShorthandsResetMissingComponentsOnTheCorrectSide(): void
    {
        $json = file_get_contents(__DIR__.'/../proof/wpt/css/css-borders/parsing/border-shorthand-values.json');
        self::assertIsString($json);
        $cases = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(5, $cases);
        $sides = [
            'border' => ['top', 'right', 'bottom', 'left'],
            'border-top' => ['top'], 'border-right' => ['right'], 'border-bottom' => ['bottom'],
            'border-block' => ['top', 'bottom'], 'border-inline' => ['left', 'right'],
            'border-block-start' => ['top'], 'border-block-end' => ['bottom'],
            'border-inline-start' => ['left'], 'border-inline-end' => ['right'],
        ];
        $accepted = $invalid = $unsupported = 0;
        foreach ($cases as $source => $pairs) {
            foreach ($pairs as $case) {
                [$name, $value] = $case;
                $css = $name.':'.$value;
                if (!in_array($value, ['thin', 'green', 'double', 'green double thin'], true)) {
                    try {
                        Declarations::parse($css);
                        self::fail($css);
                    } catch (InvalidArgumentException $error) {
                        self::assertStringContainsString($css, $error->getMessage());
                    }
                    if ($source === 'border-invalid.html' || ($source === 'border-shorthand.html' && !isset($case[2]))) {
                        ++$invalid;
                    } else {
                        ++$unsupported;
                    }
                    continue;
                }

                $expected = $case[2] ?? [];
                if ($expected === []) {
                    $components = match ($value) {
                        'green double thin' => ['thin', 'double', 'green'],
                        'double' => ['medium', 'double', 'currentcolor'],
                        'green' => ['medium', 'none', 'green'],
                        'thin' => ['thin', 'none', 'currentcolor'],
                    };
                    foreach (['width', 'style', 'color'] as $index => $property) {
                        foreach ($sides[$name] as $side) {
                            $expected['border-'.$side.'-'.$property] = $components[$index];
                        }
                    }
                }
                $map = ['thin' => 1, 'medium' => 3, 'green' => '008000'];
                $actual = [];
                foreach (Declarations::parse($css) as [$key, $parsed]) {
                    $actual[$key] = $parsed instanceof Length ? $parsed->resolve() : $parsed;
                }
                self::assertSame(array_map(static fn ($v) => $map[$v] ?? $v, $expected), $actual, $css);
                ++$accepted;
            }
        }
        self::assertSame([15, 5, 8], [$accepted, $invalid, $unsupported]);
    }

    #[TestWith(['top', ['top']])]
    #[TestWith(['bottom', ['bottom']])]
    #[TestWith(['left', ['left']])]
    #[TestWith(['right', ['right']])]
    #[TestWith(['block', ['top', 'bottom']])]
    #[TestWith(['block-start', ['top']])]
    #[TestWith(['block-end', ['bottom']])]
    #[TestWith(['inline', ['left', 'right']])]
    #[TestWith(['inline-start', ['left']])]
    #[TestWith(['inline-end', ['right']])]
    public function testEveryOrderOfTheThreeComponentsMatchesPhysicalLonghands(string $name, array $edges): void
    {
        $targets = str_starts_with($name, 'block') || str_starts_with($name, 'inline')
            ? ['body', 'p'] : ['@page', 'body', 'p'];
        $longhands = '';
        foreach ($edges as $edge) {
            $longhands .= "border-{$edge}-width:4px;border-{$edge}-style:solid;border-{$edge}-color:navy;";
        }
        foreach ($targets as $target) {
            $render = static fn (string $style) => Pdf::html('<style>@page {size:132px 56px; margin:4px}'
                .$target.' {border:2px solid red;'.$style.'}</style><p>A<br>B<br>C</p>')->output();
            $expected = $render($longhands);
            foreach (['4px solid navy', '4px navy solid', 'solid 4px navy', 'solid navy 4px', 'navy solid 4px',
                'navy 4px solid', '3pt solid#000080', 'rgb(0 0 128)solid 4px', 'solid.25em navy',
                'navy.25em solid', 'solid#000080.25em', 'solid 0.25em navy'] as $value) {
                self::assertSame($expected, $render('border-'.$name.':'.$value), $target.' '.$value);
            }
        }
    }

    public function testInlineBordersFollowTheParagraphAcrossBothSheets(): void
    {
        $output = Pdf::html('<style>@page {size:64px 25px; margin:0 4px}'
            .'p {border-inline:solid.25em navy}</style><p>ABCDEFGHIJ</p>')->output();
        self::assertSame(1, substr_count($output, '/S /P '));
        preg_match_all('/^stream\n(.*?)endstream$/ms', $output, $streams);
        self::assertCount(2, $streams[1]);
        foreach (['ABCDE', 'FGHIJ'] as $index => $text) {
            $stream = $streams[1][$index];
            self::assertSame(2, substr_count($stream, ' re f'));
            self::assertStringContainsString("0.000000 0.000000 0.501961 rg\n3.00 3.75 3.00 15.00 re f", $stream);
            self::assertStringContainsString("0.000000 0.000000 0.501961 rg\n42.00 3.75 3.00 15.00 re f", $stream);
            self::assertStringContainsString('6.00 8.25 Tm <'.bin2hex($text).'> Tj', $stream);
        }
    }

    #[TestWith(['border-bottom:solid', '3px solid navy'])]
    #[TestWith(['border-block-end:lime; border-bottom-style:solid', '3px solid lime'])]
    #[TestWith(['border-bottom:7px; border-bottom-style:solid', '7px solid navy'])]
    #[TestWith(['border-bottom:hidden blue; border-block-end-style:solid', '3px solid blue'])]
    #[TestWith(['border-bottom:6px solid!important; border:red solid 2px', '6px solid navy'])]
    #[TestWith(['border-bottom-color:lime!important; border-bottom:solid 4px blue', '4px solid lime'])]
    public function testResetsAndImportanceApplyOnlyToTheSpecifiedComponents(string $rule, string $bottom): void
    {
        $render = static fn (string $style) => Pdf::html('<p style="color:navy; border:2px solid red;'.$style.'">A</p>')->output();
        [$width, $style, $color] = explode(' ', $bottom);
        $reference = "border-bottom-width:{$width}; border-bottom-style:{$style}; border-bottom-color:{$color}";
        self::assertSame($render($reference), $render($rule));
    }

    public function testTheBottomBorderFollowsTheFinalLineOntoTheNextSheet(): void
    {
        $pages = $this->pages('<p>ABCDEFGHIJ</p>', 'p {border-bottom:2px solid navy}',
            '@page {size:64px 40px; margin:0 8px}');
        self::assertSame([[['ABCDE', 8, 14]], [['FGHIJ', 8, 14]]], $this->lines($pages));
        self::assertCount(1, $pages[0]);
        self::assertContainsEquals(new Rectangle('000080', 8, 20, 48, 2), $pages[1]);
    }

    public function testPageShorthandReplacesOnePaperDefaultAndKeepsTheOtherThree(): void
    {
        $paper = new Paper(120, 80, 4, borderTopPx: 2, borderRightPx: 3, borderBottomPx: 4, borderLeftPx: 6);
        $pdf = Pdf::html('<style>@page {border-left:solid thick} @page :first {border-left:none}'
            .'@page :left {border-right:solid 8px navy}</style>A<p style="break-before:page">B</p>', $paper);
        self::assertEquals([
            new Paper(120, 80, 4, borderTopPx: 2, borderRightPx: 3, borderBottomPx: 4),
            new Paper(120, 80, 4, borderTopPx: 2, borderRightPx: 8, borderBottomPx: 4, borderLeftPx: 5),
        ], $pdf->papers);
    }

    #[TestWith(['p {border-left:solid red blue}'])]
    #[TestWith(['p {border-block:1px 2px}'])]
    #[TestWith(['p {border-inline:none hidden}'])]
    #[TestWith(['p {border-bottom:10% solid}'])]
    #[TestWith(['p {border-right:solid dotted}'])]
    #[TestWith(['p {border-top:solid 1px red none}'])]
    #[TestWith(['p {border-inline-top:solid}'])]
    #[TestWith(['html {border-top:solid}'])]
    #[TestWith(['span {border-inline:solid}'])]
    #[TestWith(['@page {border-block-end:1px solid}'])]
    #[TestWith(['@page {border-left:1vw solid}'])]
    #[TestWith(['@page {outline-left:solid}'])]
    #[TestWith(['@page {@top-left {border-right:solid dotted}}'])]
    #[TestWith(['@page {@top-left {border-inline-start:1px solid}}'])]
    public function testInvalidShorthandsFailEvenInInactiveRules(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$rule.'}</style><p><span>A</span></p>');
    }
}
