<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class AutomaticOutlineTest extends PaginationTestCase
{
    private const string PARSING = __DIR__.'/../proof/wpt/css/css-ui/parsing/';

    public function testAutomaticOutlinesMatchSolidLinesOnThePageHeaderAndBlock(): void
    {
        $base = __DIR__.'/../proof/fixtures/automatic-outlines-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith(['auto', '3px solid #b3d7ff'])]
    #[TestWith(['0 auto', '3px solid #b3d7ff'])]
    #[TestWith(['auto auto', '3px solid #b3d7ff'])]
    #[TestWith(['auto 8px auto', '3px solid #b3d7ff'])]
    #[TestWith(['blue auto', '3px solid blue'])]
    #[TestWith(['auto blue', '3px solid blue'])]
    #[TestWith(['auto currentColor', '3px solid navy'])]
    #[TestWith(['auto 6px dashed', '6px dashed navy'])]
    #[TestWith(['6px dashed auto', '6px dashed navy'])]
    #[TestWith(['auto#f00', '3px solid red'])]
    #[TestWith(['auto color-mix(in srgb, currentColor, red)', '3px solid #800040'])]
    public function testTheOrderOfTheShorthandDoesNotChangeWhichValueIsAutomatic(string $value, string $reference): void
    {
        foreach (['@page', 'p', '@page { @top-left'] as $target) {
            $box = $target === '@page { @top-left';
            $render = static fn (string $outline) => Pdf::html('<style>@page {margin:60px}'.$target.' {'
                .($box ? 'content:"A";' : '').'color:navy; outline-offset:inset; outline:'.$outline.'}'
                .($box ? '}' : '').'</style><p>B</p>')->output();
            self::assertSame($render($reference), $render($value), $target);
        }
    }

    #[TestWith(['outline:0 auto; outline-style:solid', null])]
    #[TestWith(['outline:7px auto; outline-style:solid', ['0000ff', 7, -7, 'solid']])]
    #[TestWith(['outline:7px solid; outline-style:auto', ['b3d7ff', 3, -3, 'auto']])]
    #[TestWith(['outline:7px solid red; outline-style:auto', ['ff0000', 3, -3, 'auto']])]
    #[TestWith(['outline:7px red auto; outline-color:initial', ['b3d7ff', 3, -3, 'auto']])]
    #[TestWith(['outline:7px auto red; outline-color:unset', ['b3d7ff', 3, -3, 'auto']])]
    #[TestWith(['outline:solid red; outline-color:auto', ['0000ff', 3, -3, 'solid']])]
    #[TestWith(['outline-color:currentColor!important; outline:auto', ['0000ff', 3, -3, 'auto']])]
    #[TestWith(['outline-style:auto!important; outline:0 dotted', ['b3d7ff', 3, -3, 'auto']])]
    #[TestWith(['outline:initial;outline-style:auto', ['b3d7ff', 3, -3, 'auto']])]
    #[TestWith(['outline-offset:inset;outline-style:auto;outline-width:0', ['b3d7ff', 3, -3, 'auto']])]
    public function testTheFinalStyleDeterminesTheAutomaticColorAndWidth(string $css, ?array $expected): void
    {
        $html = '<style>@page {color:blue;outline-offset:inset;'.$css.'}</style>A';
        self::assertSame($expected, Flow::read($html, new Paper())->pageOutlineFor('', 0));
    }

    #[TestWith(['outline:auto auto auto'])]
    #[TestWith(['outline:auto blue auto'])]
    #[TestWith(['outline:auto auto dotted'])]
    #[TestWith(['outline:red auto dashed'])]
    #[TestWith(['outline:auto 2px 3px'])]
    #[TestWith(['outline-width:auto'])]
    #[TestWith(['border:auto'])]
    #[TestWith(['border-left:auto navy'])]
    #[TestWith(['border-color:auto'])]
    #[TestWith(['border-block-start-style:auto'])]
    public function testDuplicateShorthandComponentsAndAutomaticBordersAreRejected(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Declarations::parse($css);
    }

    public function testAllSixUpstreamShorthandOrdersGiveTheSameOutline(): void
    {
        $source = file_get_contents(self::PARSING.'outline-computed.html');
        self::assertIsString($source);
        self::assertSame(6, preg_match_all('/test_computed_value\("outline", "([^"]+)", "4px dotted rgb\(0, 0, 255\)"\)/',
            $source, $matches));
        $render = static fn (string $css) => Pdf::html('<p style="outline:'.$css.'">A</p>')->output();
        $reference = $render('4px dotted rgb(0, 0, 255)');
        foreach ($matches[1] as $value) {
            self::assertSame($reference, $render($value), $value);
        }
    }

    #[TestWith(['outline', 'valid', 20, 17])]
    #[TestWith(['outline', 'invalid', 4, 0])]
    #[TestWith(['outline-color', 'valid', 2, 1])]
    #[TestWith(['outline-color', 'invalid', 3, 0])]
    public function testUpstreamOutlineAndColorDeclarations(string $name, string $kind, int $count, int $supported): void
    {
        $source = file_get_contents(self::PARSING.$name.'-'.$kind.'.html');
        self::assertIsString($source);
        self::assertSame($count, preg_match_all('/test_'.$kind.'_value\("'.$name.'", "([^"]+)"/', $source, $matches));
        $accepted = 0;
        foreach ($matches[1] as $value) {
            $css = $name.':'.$value;
            $valid = $kind === 'valid' && !str_contains($value, 'rgba(');
            foreach (['p {'.$css.'}', '@page {'.$css.'}', '@page {@top-center {content:"A";'.$css.'}}'] as $rule) {
                try {
                    Pdf::html('<style>'.$rule.'</style><p>A</p>');
                    self::assertTrue($valid, $rule);
                } catch (InvalidArgumentException $e) {
                    self::assertFalse($valid, $rule.' '.$e->getMessage());
                }
            }
            if ($valid) {
                ++$accepted;
            }
        }
        self::assertSame($supported, $accepted);
    }

    public function testComputedOutlineStylesKeepTheirNames(): void
    {
        $source = file_get_contents(self::PARSING.'outline-style-computed.html');
        self::assertIsString($source);
        self::assertSame(10, preg_match_all('/test_computed_value\("outline-style", "([^"]+)"\)/', $source, $matches));
        foreach ($matches[1] as $style) {
            $css = 'outline-style:'.$style;
            self::assertSame($style, Declarations::parse($css)[0][1]);
            $flow = Flow::read('<style>@page {'.$css.'}</style>A', new Paper());
            self::assertSame($style === 'none' ? null : $style, $flow->pageOutlineFor('', 0)[3] ?? null);
        }
    }

    public function testAutomaticColorsDependOnTheStyleInTheUpstreamExamples(): void
    {
        $source = file_get_contents(self::PARSING.'outline-color-computed.html');
        self::assertIsString($source);
        self::assertSame(2, preg_match_all('/#target2? \{([^}]+)}/', $source, $targets));
        $outline = static fn (string $css) => Flow::read('<style>@page {'.$css.'}</style>A', new Paper())->pageOutlineFor('', 0);
        [$auto, $solid] = $targets[1];
        self::assertSame(['b3d7ff', 3, 0, 'auto'], $outline($auto));
        self::assertSame($outline($auto), $outline(str_replace('outline-color: auto;', '', $auto)));
        self::assertSame(['0000ff', 3, 0, 'solid'], $outline($solid));
        self::assertSame(2, preg_match_all('/test_computed_value\("outline-color", "([^"]+)"/', $source, $colors));
        foreach ($colors[1] as $value) {
            $expected = match ($value) {
                'currentColor' => '0000ff',
                'red' => 'ff0000',
                default => self::fail($value),
            };
            self::assertSame([$expected, 3, 0, 'auto'], $outline($auto.'outline-color:'.$value));
        }
    }

    public function testTheUpstreamShorthandSetsAllThreeComponents(): void
    {
        $source = file_get_contents(self::PARSING.'outline-shorthand.html');
        self::assertIsString($source);
        self::assertSame(1, preg_match("/test_shorthand_value\\('outline', '([^']+)'/", $source, $shorthand));
        self::assertSame(3, preg_match_all("/'(outline-[a-z]+)': '([^']+)'/", $source, $longhands, PREG_SET_ORDER));
        $css = '';
        foreach ($longhands as [, $property, $value]) {
            $css .= $property.':'.$value.';';
        }
        $render = static fn (string $style) => Pdf::html('<p style="'.$style.'">A</p>')->output();
        self::assertSame($render($css), $render('outline:'.$shorthand[1]));
    }

    public function testAutomaticOutlinesRespectClippingAndTransparency(): void
    {
        $render = static fn (string $outline) => Pdf::html('<div style="overflow:clip"><p style="outline:'.$outline.'">A</p></div>')->output();
        self::assertSame($render('none'), $render('auto'));
        self::assertSame($render('none'), $render('auto transparent; outline-offset:inset'));
        self::assertSame($render('3px solid #b3d7ff; outline-offset:-1px'), $render('auto; outline-offset:-1px'));
    }
}
