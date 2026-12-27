<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthSum;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class LogicalPageTest extends TestCase
{
    private const string PARSING = __DIR__.'/../proof/wpt/css/css-logical/parsing/';

    private static function parse(string $css, bool $box): array
    {
        $rules = $box ? Declarations::marginBox('top-left', $css, []) : Declarations::parse($css, page: true);
        $font = ComputedFont::root(['font-size' => [[], Length::parse('20px')]], Font::TimesRoman);
        $properties = [];
        foreach ($rules as [$name, $value]) {
            if ($box) {
                self::assertStringStartsWith('@top-left.', $name);
                $name = substr($name, strlen('@top-left.'));
            }
            $properties[$name] = match (true) {
                $value instanceof Length => $value->resolve(percentOf: 200),
                $value instanceof LengthSum && str_starts_with($name, 'border-') => $value->fontPixels(16, Font::Courier, 20, null),
                $value instanceof LengthSum => $value->pixels($font, $font, 200, null),
                default => $value,
            };
        }

        return $properties;
    }

    private static function assertRejected(string $css, bool $box): void
    {
        try {
            self::parse($css, $box);
            self::fail($css);
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString($box ? 'margin box' : $css, $error->getMessage());
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAll47UpstreamSpacingDeclarations(bool $box): void
    {
        $expected = [
            'margin-block-start:calc(20% + 10px)' => ['margin-top' => 50],
            'margin-inline-end:calc(2em + 3ex)' => ['margin-right' => 67],
            'margin-inline:calc(2em + 3ex)' => ['margin-left' => 67, 'margin-right' => 67],
            'margin-inline:auto calc(2em + 3ex)' => ['margin-left' => null, 'margin-right' => 67],
            'margin-inline:20%' => ['margin-left' => 40, 'margin-right' => 40],
            'margin-block-start:auto' => ['margin-top' => null],
            'margin-block:auto' => ['margin-top' => null, 'margin-bottom' => null],
            'margin-block:auto auto' => ['margin-top' => null, 'margin-bottom' => null],
            'padding-block-start:0' => ['padding-top' => 0],
            'padding-block-end:10px' => ['padding-bottom' => 10],
            'padding-inline-start:20%' => ['padding-left' => 40],
            'padding-block:10px' => ['padding-top' => 10, 'padding-bottom' => 10],
            'padding-block:10px 20%' => ['padding-top' => 10, 'padding-bottom' => 40],
            'padding-block-start:calc(20% + 10px)' => ['padding-top' => 50],
            'padding-inline-end:calc(2em + 2ex)' => ['padding-right' => 58],
            'padding-inline:20% calc(20% + 10px)' => ['padding-left' => 40, 'padding-right' => 50],
            'padding-inline:20%' => ['padding-left' => 40, 'padding-right' => 40],
        ];
        if ($box) {
            $expected += [
                'margin-block:calc(2em + 3ex) -20%' => ['margin-top' => 67, 'margin-bottom' => -40],
                'margin-block:-20% calc(20% + 10px)' => ['margin-top' => -40, 'margin-bottom' => 50],
                'margin-block-end:-10px' => ['margin-bottom' => -10],
                'margin-inline-start:-20%' => ['margin-left' => -40],
                'margin-block:-10px' => ['margin-top' => -10, 'margin-bottom' => -10],
                'margin-inline:-10px auto' => ['margin-left' => -10, 'margin-right' => null],
            ];
        }
        foreach (['margin' => [14, 7], 'padding' => [9, 17]] as $property => [$valid, $invalid]) {
            foreach (['valid' => $valid, 'invalid' => $invalid] as $kind => $count) {
                $html = file_get_contents(self::PARSING.$property.'-block-inline-'.$kind.'.html');
                self::assertIsString($html);
                preg_match_all('/^test_'.$kind.'_value\("([^"]+)", "([^"]+)"/m', $html, $matches, PREG_SET_ORDER);
                self::assertCount($count, $matches);
                foreach ($matches as [, $name, $value]) {
                    $css = $name.':'.$value;
                    if ($kind === 'valid' && isset($expected[$css])) {
                        self::assertSame($expected[$css], self::parse($css, $box), $css);
                        unset($expected[$css]);
                    } else {
                        self::assertRejected($css, $box);
                    }
                }
            }
        }
        self::assertSame([], $expected);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAll72UpstreamBorderDeclarations(bool $box): void
    {
        $json = file_get_contents(self::PARSING.'border-values.json');
        self::assertIsString($json);
        $cases = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $accepted = $rejected = $unsupported = 0;
        foreach ($cases as $file => $examples) {
            foreach ($examples as [$name, $value]) {
                $css = $name.':'.$value;
                $invalid = str_ends_with($file, '-invalid.html');
                if ($invalid || !in_array($value, ['0', '10px', '10px 10px', 'thin', 'medium', 'thick',
                    'none', 'solid', 'double', 'dotted', 'dashed', 'hidden', 'hidden hidden',
                    'calc(10px + 0.5em)', 'calc(10px - 0.5em)', 'medium calc(10px + 0.5em)'], true)) {
                    self::assertRejected($css, $box);
                    if ($invalid) {
                        ++$rejected;
                    } else {
                        ++$unsupported;
                    }
                    continue;
                }
                $sides = str_contains($name, 'inline') ? ['left', 'right'] : ['top', 'bottom'];
                $property = str_ends_with($name, 'width') ? 'width' : 'style';
                $edges = match (true) {
                    str_contains($name, '-start-') => [$sides[0]],
                    str_contains($name, '-end-') => [$sides[1]],
                    default => $sides,
                };
                $expected = [];
                foreach ($edges as $edge) {
                    $expected['border-'.$edge.'-'.$property] = match ($value) {
                        'thin' => 1, 'medium' => 3, 'thick' => 5, '0' => 0, '10px', '10px 10px' => 10,
                        'calc(10px + 0.5em)' => 18, 'calc(10px - 0.5em)' => 2,
                        'medium calc(10px + 0.5em)' => $edge === $sides[0] ? 3 : 18,
                        'hidden hidden' => 'hidden', default => $value,
                    };
                }
                self::assertSame($expected, self::parse($css, $box), $css);
                ++$accepted;
            }
        }
        self::assertSame([36, 26, 10], [$accepted, $rejected, $unsupported]);
    }

    public function testAlternatingPageMarginsShiftTheHeaderBodyAndFooterTogether(): void
    {
        $path = __DIR__.'/../proof/fixtures/logical-page-';
        $html = file_get_contents($path.'print.html');
        $ref = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($ref);
        $pdf = Pdf::html($html);
        self::assertSame(Pdf::html($ref)->output(), $pdf->output());
        self::assertCount(2, $pdf->papers);
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $streams);
        foreach (['North', 'South'] as $i => $text) {
            $paper = $pdf->papers[$i];
            self::assertSame([20 + 20 * $i, 40 - 20 * $i, 160, 64],
                [$paper->marginLeftPx, $paper->marginRightPx, $paper->printableWidthPx, $paper->printableHeightPx]);
            $stream = $streams[1][$i];
            self::assertStringContainsString((21 + 15 * $i).'.00 67.50 Tm <'.bin2hex($text).'> Tj', $stream);
            self::assertStringContainsString((37 + 15 * $i).'.50 93.00 90.00 21.00 re f', $stream);
            self::assertStringContainsString((55 + 15 * $i).'.50 100.50 Tm <'.bin2hex('Orders').'> Tj', $stream);
            self::assertStringContainsString((117 + 15 * $i).'.00 4.50 33.00 18.00 re f', $stream);
            self::assertStringContainsString((127 + 15 * $i).'.50 9.00 Tm <'.bin2hex('P'.($i + 1)).'> Tj', $stream);
        }
    }

    #[TestWith(['inline-size:120px; block-size:64px', 'width:120px; height:64px'])]
    #[TestWith(['inline-size:50%; width:120px; height:100px; block-size:50%', 'width:120px; height:50%'])]
    #[TestWith(['width:100px !important; inline-size:80px; block-size:auto', 'width:100px'])]
    #[TestWith(['padding-inline:5% 10%; padding-block:10% 5%', 'padding:10% 10% 5% 5%'])]
    #[TestWith(['margin-block:32px; margin-inline:20px 24px; margin-left:16px', 'margin:32px 24px 32px 16px'])]
    #[TestWith(['border-block:solid 3px navy; border-block-end:none', 'border-top:solid 3px navy'])]
    #[TestWith(['border-inline-style:double; border-inline-color:navy red; border-inline-width:6px 3px',
        'border-left:6px double navy; border-right:3px double red'])]
    #[TestWith(['border:solid red; border-block:initial; border-inline-end-color:unset',
        'border-left:solid red; border-right:solid'])]
    public function testLogicalPageGeometryMatchesThePhysicalRules(string $logical, string $physical): void
    {
        $render = static fn (string $css) => Pdf::html('<style>@page {size:240px 200px; margin:30px;'.$css
            .'; @top-left {content:counter(page)}}body {background:yellow}</style>Body');
        self::assertSame($render($physical)->output(), $render($logical)->output());
    }

    public function testNamedPageRulesAndImportantSidesShareTheCascade(): void
    {
        $css = '@page {size:300px 240px; margin:50px; margin-inline-start:40px !important;'
            .'@top-right {content:"X"; inline-size:80px; block-size:24px; border-inline:1px solid navy;'
            .'max-block-size:36px; min-inline-size:60px; border-left-width:4px !important}}'
            .'@page Report {margin-inline:30px 20px; @top-right {width:70px; height:30px;'
            .'border-inline-start-width:2px; margin-inline-end:-10px; padding-block:2px 4px}}';
        $flow = Flow::read('<style>'.$css.'</style>X', new Paper());
        $paper = $flow->paperFor('Report', 1);
        self::assertSame([40, 20], [$paper->marginLeftPx, $paper->marginRightPx]);
        $box = $flow->marginsFor('Report', 1)['boxes']['top-right'];
        self::assertSame([70, 30, 60, 36], [$box['width'], $box['height'], $box['min-width'], $box['max-height']]);
        self::assertSame([0, 1, 0, 4], $box['border-width']);
        self::assertSame([2, 0, 4, 0], $box['padding']);
        self::assertSame([0, -10, 0, 0], $box['margin']);
    }

    #[TestWith(['@page {min-inline-size:20vw}'])]
    #[TestWith(['@page {max-block-size:40vh}'])]
    #[TestWith(['@page {margin-block:-1px}'])]
    #[TestWith(['@page {padding-inline:1vw}'])]
    #[TestWith(['@page {block-size:1vh}'])]
    #[TestWith(['@page {@bottom-center {padding-block-start:1vw}}'])]
    #[TestWith(['@page {@bottom-center {border-inline-end:solid 1vh}}'])]
    #[TestWith(['@page {@top-left {min-block-size:1vw}}'])]
    #[TestWith(['@page {@top-left {max-inline-size:auto}}'])]
    public function testInactiveRulesRetainTheRestrictionsOfThePhysicalProperties(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$rule.'}</style>X');
    }
}
