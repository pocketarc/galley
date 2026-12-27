<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InheritedBackgroundTest extends PaginationTestCase
{
    private const string PAGE = '@page {size:100px 60px; margin:0}';

    public function testUpstreamInheritedContrastColor(): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-color/contrast-color-currentcolor-inherited.html');
        self::assertIsString($source);
        self::assertSame(1, preg_match('~<style>(.*?)</style>(.*?)<script>~s', $source, $parts));
        $sizes = '#outer {padding:4px} #inner {height:20px}';
        [$page] = $this->pages($parts[2], $parts[1].$sizes, self::PAGE);
        self::assertEquals([
            new Rectangle('ffffff', 0, 0, 100, 28),
            new Rectangle('000000', 4, 4, 92, 20),
        ], $page);
    }

    #[TestWith(['background:InHeRiT', '008000', 4])]
    #[TestWith(['background-color:inherit', '008000', 0])]
    #[TestWith(['background:navy; background-clip:inherit', '000080', 4])]
    #[TestWith(['background:inherit; background-color:navy', '000080', 4])]
    #[TestWith(['background:inherit; background-clip:unset', '008000', 0])]
    #[TestWith(['background:inherit; background:navy', '000080', 0])]
    public function testBackgroundLonghandsInheritIndependently(string $rule, string $color, int $inset): void
    {
        $css = 'div {background:currentColor content-box; color:red} p {padding:4px; color:green;'.$rule.'}';
        [$page] = $this->pages('<div><p>X</p></div>', $css, self::PAGE);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 100, 28), $page[0]);
        self::assertEquals(new Rectangle($color, $inset, $inset, 100 - 2 * $inset, 28 - 2 * $inset), $page[1]);
    }

    public function testInheritanceFollowsTheCascade(): void
    {
        $css = 'p {background:inherit !important; padding:4px; color:green} section {background:inherit}'
            .'div {background:red} @media screen {section {background:yellow !important}}';
        $body = '<div style="background:currentColor content-box"><section><p style="background:navy">X</p></section></div>';
        [$page] = $this->pages($body, $css, self::PAGE);
        self::assertEquals(new Rectangle('008000', 4, 4, 92, 20), $page[2]);
    }

    #[TestWith([''])]
    #[TestWith(['background:transparent'])]
    #[TestWith(['background:inherit; background:unset'])]
    #[TestWith(['background:inherit; background:initial'])]
    public function testMissingBackgroundStopsInheritance(string $rule): void
    {
        $body = '<div><section><p>X</p></section></div>';
        $css = 'div {background:red content-box} section {'.$rule.'} p {padding:4px; background:inherit}';
        [$page] = $this->pages($body, $css, self::PAGE);
        self::assertCount(2, $page);
        [$page] = $this->pages($body, $css.'p {background-color:navy}', self::PAGE);
        self::assertEquals(new Rectangle('000080', 0, 0, 100, 28), $page[1]);
    }

    public function testDefaultHighlightAndExplicitReset(): void
    {
        $body = '<mark><span>X</span></mark>';
        $css = 'span {display:block; background:inherit}';
        [$page] = $this->pages($body, $css, self::PAGE);
        self::assertEquals(new Rectangle('ffff00', 0, 0, 100, 20), $page[0]);
        foreach (['transparent', 'inherit'] as $value) {
            [$page] = $this->pages($body, $css.'mark {background:'.$value.'}', self::PAGE);
            self::assertCount(1, $page);
        }
    }

    public function testGeneratedTextInheritsFromItsElement(): void
    {
        $css = 'p::before {content:"A"; color:white; background:inherit}'
            .'p::after {content:"B"; color:navy; background-color:inherit}';
        $body = '<p style="background:contrast-color(currentColor)">X</p>';
        $reference = str_replace(['background:inherit', 'background-color:inherit'], ['background:black', 'background:white'], $css);
        self::assertSame(Pdf::html('<style>'.$reference.'</style>'.$body)->output(),
            Pdf::html('<style>'.$css.'</style>'.$body)->output());
    }

    public function testMarginBoxesInheritFromTheMatchingPage(): void
    {
        $html = '<style>@page {background:currentColor content-box; color:red;'
            .'@top-center {content:"X"; color:navy; background:inherit}}'
            .'@page:first {background:inherit} @page Report:left {background:yellow padding-box}'
            .'@page Report:right {@top-center {background-clip:initial}}</style>X';
        $flow = Flow::read($html, new Paper());
        foreach ([
            ['', 0, null, null, 'border-box'],
            ['', 1, 'ff0000', '000080', 'content-box'],
            ['Report', 1, 'ffff00', 'ffff00', 'padding-box'],
            ['Report', 2, 'ff0000', '000080', 'border-box'],
        ] as [$name, $index, $sheet, $color, $clip]) {
            self::assertSame($sheet, $flow->pageBackgroundFor($name, $index));
            $box = $flow->marginsFor($name, $index)['boxes']['top-center'];
            self::assertSame($color, $box['background-color']);
            self::assertSame($clip, $box['background-clip']);
        }
    }

    public function testFeatureQueries(): void
    {
        $css = '@supports (background:inherit) and (background-color:inherit) and (background-clip:inherit) {p {color:green}}'
            .'@supports (background:inherit red) {p {display:none}}';
        self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(), Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    #[TestWith(['background:inherit red'])]
    #[TestWith(['background:content-box inherit'])]
    #[TestWith(['background-color:inherit none'])]
    #[TestWith(['background-clip:inherit padding-box'])]
    public function testInvalidInheritance(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>p {'.$rule.'}</style><p>X</p>');
    }

    public function testPrintedLabel(): void
    {
        $base = __DIR__.'/../proof/fixtures/inherited-backgrounds-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }
}
