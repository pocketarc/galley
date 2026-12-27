<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class HyphenateCharacterTest extends PaginationTestCase
{
    private const string PAGE = '@page {size:72px 125px;margin:0}';
    private const string FONT = 'body {font:20px/25px Courier;overflow-wrap:normal}';

    public function testCustomHyphensOnDifferentSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/hyphenate-character-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['AIR/-/', 0, 18]], [['PORT', 0, 18], ['book', 0, 43], ['shop', 0, 68]]], $this->lines($pages));
        self::assertEquals(['background' => [new Rectangle('ffff00', 36, 3, 36, 20)]], $pages[0][0]->decorations());
        self::assertSame([3 => 'ff0000'], $pages[0][0]->colorChanges);
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/ActualText ()'));
        self::assertStringContainsString('/Title <'.bin2hex('airport').'>', $pdf);
    }

    public static function upstreamValues(): iterable
    {
        foreach (['valid' => 5, 'invalid' => 7] as $kind => $count) {
            $file = __DIR__.'/../proof/wpt/css/css-text/parsing/hyphenate-character-'.$kind.'.html';
            $html = file_get_contents($file);
            self::assertIsString($html);
            self::assertSame($count, preg_match_all('/test_'.$kind.'_value\((.*)\);/', $html, $examples));
            foreach ($examples[1] as $example) {
                [$name, $value] = json_decode('['.$example.']', true, flags: JSON_THROW_ON_ERROR);
                self::assertSame('hyphenate-character', $name);
                yield $value => [$value, $kind === 'valid' && !str_contains($value, '\1400')];
            }
        }
    }

    #[DataProvider('upstreamValues')]
    public function testHyphenateCharacterParsingExamples(string $value, bool $supported): void
    {
        if (!$supported) {
            $this->expectException(InvalidArgumentException::class);
        }
        [$page] = $this->pages('air&shy;port', self::FONT.'body {hyphenate-character:'.$value.'}', self::PAGE);
        $suffix = $value === 'auto' ? '-' : trim($value, '"');
        self::assertSame(['air'.$suffix, 'port'], array_column($page, 'text'));
    }

    #[TestWith([72, ['ab==', 'cdefgh']])]
    #[TestWith([84, ['abcde==', 'fgh']])]
    public function testTheWholeStringMustFit(int $width, array $expected): void
    {
        [$page] = $this->pages('ab&shy;cde&shy;fgh', self::FONT.'body {hyphenate-character:"=="}',
            '@page {size:'.$width.'px 100px;margin:0}');
        self::assertSame($expected, array_column($page, 'text'));
    }

    public function testTheEmptyStringKeepsTheBreak(): void
    {
        $html = 'abcdef<mark style="font-size:80px;hyphenate-character:&quot;&quot;">&shy;</mark>ghijkl';
        [$page] = $this->pages($html, self::FONT, self::PAGE);
        self::assertSame(['abcdef', 'ghijkl'], array_column($page, 'text'));
        self::assertSame([18, 43], array_column($page, 'baselinePx'));
        self::assertSame([], $page[0]->decorations());
    }

    #[TestWith(['inherit', '='])]
    #[TestWith(['unset', '='])]
    #[TestWith(['initial', '-'])]
    #[TestWith(['AuTo', '-'])]
    #[TestWith(['"auto"', 'auto'])]
    #[TestWith(['"\\3D "', '='])]
    public function testTheMarkerInheritsOrResetsTheString(string $value, string $suffix): void
    {
        $css = self::FONT.'html {hyphenate-character:"="} span {hyphenate-character:'.$value.'!important}';
        [$page] = $this->pages('ab<span style="hyphenate-character:auto">&shy;</span>cdefg', $css, self::PAGE);
        self::assertSame(['ab'.$suffix, 'cdefg'], array_column($page, 'text'));
    }

    public function testCustomHyphensPreserveTheSourceText(): void
    {
        $html = '<style>@page {size:180px 120px;margin:30px 0;@top-left {content:string(title)}}'
            .'h2 {font:20px Courier;width:82px;letter-spacing:2px;hyphenate-character:"XyZ";'
            .'text-transform:uppercase;string-set:title content()}</style><h2>abc&shy;defgh</h2>';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('/Title <'.bin2hex('abcdefgh').'>', $pdf);
        self::assertStringContainsString('<'.bin2hex('abcdefgh').'> Tj', $pdf);
        preg_match_all('~/ActualText \(\) >> BDC\n<([0-9a-f]+)> Tj\nEMC~', $pdf, $matches);
        self::assertSame('XyZ', hex2bin(implode('', $matches[1])));
    }

    public function testAHiddenMarkerDoesNotChangeThePdf(): void
    {
        $style = '<style>html {hyphenate-character:"/-/"}</style>';
        foreach (Font::cases() as $font) {
            self::assertSame(Pdf::html('airport', font: $font)->output(),
                Pdf::html($style.'air&shy;port', font: $font)->output());
        }
    }

    public function testTheStringUsesAtMostThirtyTwoCharacters(): void
    {
        $css = self::FONT.'body {hyphenate-character:"'.str_repeat('=', 32).'X"}';
        [$page] = $this->pages('AB&shy;'.str_repeat('C', 34), $css, '@page {size:408px 100px;margin:0}');
        self::assertSame('AB'.str_repeat('=', 32), $page[0]->text);
        self::assertSame('AB', $page[0]->sourceText());
    }

    #[TestWith(['body {hyphenate-character:"\\A"}'])]
    #[TestWith(['body {hyphenate-character:"\\AD"}'])]
    #[TestWith(['@page {hyphenate-character:auto}'])]
    #[TestWith(['@page {@top-center {hyphenate-character:"="}}'])]
    public function testUnsupportedHyphenStrings(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->pages('abc', $css, self::PAGE);
    }

    public function testSpacingAndFontChangesAffectTheWholeString(): void
    {
        $css = self::FONT.'body {letter-spacing:1px;word-spacing:2px;text-align:right}'
            .'span {font:10px Times;hyphenate-character:"- -"}';
        [$page] = $this->pages('ABC<span>&shy;</span>DEFGH', $css, self::PAGE);
        self::assertSame(['ABC- -', 'DEFGH'], array_column($page, 'text'));
        self::assertEqualsWithDelta(19.84, $page[0]->leftPx, 0.000001);
        self::assertSame([3 => Font::TimesRoman], $page[0]->fontChanges);
        self::assertSame([3 => 10], $page[0]->sizeChanges);
    }

    #[TestWith(['hyphens:none'])]
    #[TestWith(['word-break:break-all'])]
    #[TestWith(['line-break:anywhere'])]
    public function testHyphenationStillDependsOnTheWrappingRules(string $rule): void
    {
        $css = 'body {font-size:20px;hyphenate-character:"=";'.$rule.'}';
        [$page] = $this->pages('air&shy;port', $css, self::PAGE);
        self::assertSame(['airpor', 't'], array_column($page, 'text'));
    }
}
