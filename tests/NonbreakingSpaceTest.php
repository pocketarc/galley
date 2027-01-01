<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class NonbreakingSpaceTest extends PaginationTestCase
{
    public function testTheUnitStaysWithTheNumberOnTheSecondSheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/nonbreaking-space-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['BOX', 0, 18]], [['12 KG', 0, 18], [' A  B ', 0, 43]]], $this->lines($pages));
        [[$first], [$weight, $letters]] = $pages;
        self::assertTrue($first->spaceAfter);
        self::assertSame('12 kg', $weight->original);
        self::assertSame(3.0, $weight->wordSpacingPx);
        self::assertSame(3.0, $letters->wordSpacingPx);
        self::assertEquals(['background' => [new Rectangle('ffff00', 39, 3, 24, 20)]], $weight->decorations());
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(1, substr_count($bytes, '/S /H1 '));
        self::assertStringContainsString('/Title <'.bin2hex('Box 12 kg').'>', $bytes);
        self::assertStringContainsString('2.250000 Tw <'.bin2hex('12 ').'> Tj', $bytes);
        self::assertStringContainsString('2.250000 Tw <'.bin2hex(' A  B ').'> Tj', $bytes);
    }

    #[TestWith(['&#12;&nbsp;X'])]
    #[TestWith(['<span>&#12;</span>&nbsp;X'])]
    #[TestWith(['&#12;<span>&nbsp;</span>X'])]
    public function testAFormFeedBeforeANonbreakingSpaceDoesNotAddAPage(string $body): void
    {
        $pages = $this->pages('<p>'.$body.'</p>', 'p {font:20px Courier}', '@page {size:24px 25px;margin:0}');
        self::assertSame([[[' X', 0, 18]]], $this->lines($pages));
    }

    public function testAFormFeedCollapsesAcrossAnInlineBoundaryBeforeANonbreakingSpace(): void
    {
        $html = '<style>@page {size:48px 25px;margin:0} h2 {font:20px Courier;text-transform:uppercase}</style>'
            .'<h2>a <span style="color:red">&#12;&nbsp;b</span></h2>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['A  B', 0, 18]]], $this->lines($pages));
        self::assertSame('a  b', $pages[0][0]->original);
        self::assertSame([2 => 'ff0000'], $pages[0][0]->colorChanges);
        self::assertStringContainsString('/Title <'.bin2hex('a  b').'>', Pdf::html($html)->output());
    }

    #[TestWith(['&nbsp;'])]
    #[TestWith(['&#160;'])]
    #[TestWith(['&#xA0;'])]
    #[TestWith(['&NonBreakingSpace;'])]
    #[TestWith(["\u{00a0}"])]
    #[TestWith(['<span>&nbsp;</span>'])]
    public function testTheLastOrdinarySpaceIsThePreferredBreak(string $space): void
    {
        $pages = $this->pages('Box 12'.$space.'kg', 'body {font-size:20px}', '@page {size:72px 50px;margin:0}');
        self::assertSame([[['Box', 0, 18], ['12 kg', 0, 43]]], $this->lines($pages));
        $ordinary = $this->pages('Box 12 kg', 'body {font-size:20px}', '@page {size:72px 50px;margin:0}');
        self::assertSame([[['Box 12', 0, 18], ['kg', 0, 43]]], $this->lines($ordinary));
    }

    #[TestWith(['normal'])]
    #[TestWith(['nowrap'])]
    #[TestWith(['pre'])]
    #[TestWith(['pre-line'])]
    #[TestWith(['pre-wrap'])]
    #[TestWith(['break-spaces'])]
    public function testRepeatedSpacesSurviveAtBothEdgesAndAffectAlignment(string $mode): void
    {
        $css = 'p {font:20px Courier;white-space:'.$mode.';text-align:right;word-spacing:2px}';
        [[$line]] = $this->pages('<p>&nbsp;&nbsp;X&nbsp;</p>', $css, '@page {size:60px 25px;margin:0}');
        self::assertSame('  X ', $line->text);
        self::assertEquals(6, $line->leftPx);
    }

    public function testUpstreamWordSpacingMatchesTheReferenceWidthsInCourier(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-text/word-spacing/word-spacing-002';
        $input = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(1, preg_match('/div\s+{ font-family: (.*?); font-size: (\d+px); }/', $input, $font));
        self::assertSame(1, preg_match('/\.ws { margin: -1ch; }/', $reference));
        foreach ([-12, 0, 12, 24, 12] as $index => $spacing) {
            $class = 'ws'.$index;
            self::assertSame(1, preg_match('/div\.'.$class.'\s+{ word-spacing: ([^}]+)}/', $input, $rule));
            $pattern = '~<div class="'.$class.'">(.*?)</div>~';
            self::assertSame(1, preg_match($pattern, $input, $text));
            self::assertSame(1, preg_match($pattern, $reference, $ref));
            $css = 'p {font-family:'.$font[1].';font-size:'.$font[2].';word-spacing:'.$rule[1].'}';
            $marked = preg_replace('/[A-Z][a-z]*/', '<mark>$0</mark>', $text[1]);
            [[$line]] = $this->pages('<p>'.$marked.'</p>', $css, '@page {size:264px 25px;margin:0}');
            preg_match_all('~</?span[^>]*>|[A-Z][a-z]*|&nbsp;| ~', $ref[1], $tokens);
            $column = 0;
            $starts = [];
            foreach ($tokens[0] as $token) {
                if ($token[0] === '<') {
                    --$column;
                } elseif ($token === ' ' || $token === '&nbsp;') {
                    ++$column;
                } else {
                    $starts[] = 12 * $column;
                    $column += strlen($token);
                }
            }
            self::assertCount(4, $starts);
            self::assertSame(str_replace('&nbsp;', ' ', $text[1]), $line->text);
            self::assertEquals($spacing, $line->wordSpacingPx);
            self::assertEquals($starts, array_column($line->decorations()['background'], 'leftPx'));
        }
    }

    public function testWordSpacingAndFontChangesMatchAnOrdinarySpaceInEveryFace(): void
    {
        foreach (Font::cases() as $font) {
            $html = '<h2 style="text-align:right;letter-spacing:1px;word-spacing:3px;text-transform:capitalize">'
                .'one<mark>&nbsp;<strong>two</strong></mark>&nbsp;three</h2>';
            $expected = Pdf::html(str_replace('&nbsp;', ' ', $html), font: $font);
            self::assertSame($expected->output(), Pdf::html($html, font: $font)->output(), $font->value);
        }
    }

    public function testJustificationStretchesBothKindsOfSpace(): void
    {
        [[$line]] = $this->pages('<p>A B&nbsp;C</p>', 'p {font:20px Courier;text-align:justify-all}',
            '@page {size:80px 25px;margin:0}');
        self::assertSame('A B C', $line->text);
        self::assertEquals(10, $line->wordSpacingPx);
    }

    public function testJustificationStretchesTheNonbreakingSpaceAndKeepsTheTabStop(): void
    {
        $css = 'p {font:20px Courier;white-space:pre;tab-size:24px;word-spacing:3px;'
            .'text-align:justify-all;text-transform:uppercase}';
        [[$line]] = $this->pages('<p>x&#9;a&nbsp;<mark>b</mark></p>', $css, '@page {size:108px 25px;margin:0}');
        self::assertSame('X A B', $line->text);
        self::assertSame('x a b', $line->original);
        self::assertSame(48.0, $line->wordSpacingPx);
        self::assertSame([1 => -48.0], $line->tabAdjustments);
        self::assertEquals([new Rectangle('ffff00', 96, 3, 12, 20)], $line->decorations()['background']);
    }

    #[TestWith(['A &nbsp;B', '', ['A', ' B']])]
    #[TestWith(['A&nbsp; B', '', ['A ', 'B']])]
    #[TestWith(['A&nbsp;B', '', ['A ', 'B']])]
    #[TestWith(['A&nbsp;B', 'line-break:anywhere;overflow-wrap:normal', ['A ', 'B']])]
    #[TestWith(['A<wbr>&nbsp;B', 'overflow-wrap:normal', ['A', ' B']])]
    #[TestWith(['A&nbsp;<wbr>B', 'overflow-wrap:normal', ['A ', 'B']])]
    public function testExplicitAndEmergencyBreaksRetainTheSpace(string $html, string $rule, array $expected): void
    {
        [$page] = $this->pages($html, 'body {font-size:20px;'.$rule.'}', '@page {size:24px 50px;margin:0}');
        self::assertSame($expected, array_column($page, 'text'));
    }

    #[TestWith(['<p style="white-space:nowrap">A&nbsp;B</p>'])]
    #[TestWith(['<p style="overflow-wrap:normal">A&nbsp;B</p>'])]
    #[TestWith(['<p style="overflow-wrap:normal">A<span>&nbsp;</span>B</p>'])]
    #[TestWith(['<p>caf&eacute;&nbsp;</p>'])]
    #[TestWith(['<p>&nbsp;&#x202f;</p>'])]
    public function testOtherCharacterAndWrappingLimitsStillApply(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>body {font-size:20px}</style>'.$html, new Paper(24, 50, 0));
    }
}
