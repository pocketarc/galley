<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\InlineBox;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use ReflectionClass;

final class InlineFontTest extends PaginationTestCase
{
    public function testThreeFacesFitExactlyOnTheFirstLine(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/inline-fonts-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['1234CASE-7890', 0, 21], ['1234567890', 0, 51]]], $this->lines($pages));
        [[$first, $last]] = $pages;
        self::assertSame('1234case-7890', $first->original);
        self::assertSame(Font::TimesBold, $first->font);
        self::assertSame([4 => Font::CourierOblique, 9 => Font::TimesItalic], $first->fontChanges);
        self::assertSame(Font::TimesBoldItalic, $last->font);
        self::assertSame([], $last->fontChanges);
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/S /P '));
        self::assertSame(2, substr_count($pdf, ' Tm '));
        self::assertSame(1, substr_count($pdf, '/ToUnicode '));
        self::assertStringContainsString('/BaseFont /Courier-Oblique /Encoding /WinAnsiEncoding /ToUnicode ', $pdf);
    }

    #[TestWith(['strong', 'font-weight:bolder'])]
    #[TestWith(['b', 'font-weight:bolder'])]
    #[TestWith(['em', 'font-style:italic'])]
    #[TestWith(['i', 'font-style:italic'])]
    #[TestWith(['cite', 'font-style:italic'])]
    #[TestWith(['dfn', 'font-style:italic'])]
    #[TestWith(['var', 'font-style:italic'])]
    #[TestWith(['code', 'font-family:monospace'])]
    #[TestWith(['samp', 'font-family:monospace'])]
    #[TestWith(['kbd', 'font-family:monospace'])]
    public function testDefaultFormattingAndAuthorOverrides(string $tag, string $default): void
    {
        foreach (Font::cases() as $font) {
            $html = '<p>Use <'.$tag.'>this</'.$tag.'> key</p>';
            $explicit = '<p>Use <span style="'.$default.'">this</span> key</p>';
            self::assertSame(Pdf::html($explicit, font: $font)->output(), Pdf::html($html, font: $font)->output());
            $reset = '<style>p > '.$tag.' {font-style:unset; font-weight:inherit; font-family:inherit}</style>';
            self::assertSame(Pdf::html('Use this key', font: $font)->output(), Pdf::html($reset.$html, font: $font)->output());
        }
    }

    public function testRelativeWeightsUseTheComputedWeightEvenWhenTheFaceStaysTheSame(): void
    {
        $html = '<p>A<strong>B<b>C<em>D</em></b>E</strong>F</p>'
            .'<p style="font-weight:900">G<span style="font-weight:lighter">H'
            .'<span style="font-weight:lighter">I</span>J</span>K</p>';
        [[$light, $heavy]] = $this->pages($html, 'p {font:200 16px Times}', '');
        self::assertSame(Font::TimesRoman, $light->font);
        self::assertSame([2 => Font::TimesBold, 3 => Font::TimesBoldItalic, 4 => Font::TimesRoman], $light->fontChanges);
        self::assertSame(Font::TimesBold, $heavy->font);
        self::assertSame([2 => Font::TimesRoman, 3 => Font::TimesBold], $heavy->fontChanges);
    }

    public function testNestedFontsRestoreTheParentAndRespectTheCascade(): void
    {
        $html = '<style>p {font:italic bold 16px Times} p > span {font-family:Helvetica!important}'
            .'@media screen {p > span {font-family:Times!important}}</style>'
            .'<p>A<span style="font-family:monospace">B<code style="font-style:initial">C</code>'
            .'<strong hidden>skip</strong><i style="font-family:initial; font-weight:initial">D</i>E</span>F</p>';
        $flow = Flow::read($html, new Paper(), Font::CourierBold);
        [[$line]] = iterator_to_array(TextLayout::pages($flow));
        self::assertSame('ABCDEF', $line->text);
        self::assertSame(Font::TimesBoldItalic, $line->font);
        self::assertSame([1 => Font::HelveticaBoldOblique, 2 => Font::CourierBold, 3 => Font::CourierOblique,
            4 => Font::HelveticaBoldOblique, 5 => Font::TimesBoldItalic], $line->fontChanges);
    }

    public function testCollapsedSpacesKeepTheirOwnWidthsAndInheritedSpacing(): void
    {
        $html = '<p>1<code>   2</code>   3</p><p>1<code> 2</code> 3</p>';
        $css = 'p {font:20px Times; width:100px; text-align:right; letter-spacing:1px; word-spacing:3px}'
            .'p + p {text-align:justify-all}';
        [[$right, $justified]] = $this->pages($html, $css, '@page {margin:0}');
        self::assertSame('1 2 3', $right->text);
        self::assertSame([1 => Font::Courier, 3 => Font::TimesRoman], $right->fontChanges);
        self::assertSame(41, $right->leftPx);
        self::assertSame(1.0, $right->letterSpacingPx);
        self::assertSame(3.0, $right->wordSpacingPx);
        self::assertSame(23.5, $justified->wordSpacingPx);
    }

    public function testWiderSheetsRewrapFromInsideTheMonospaceRun(): void
    {
        $css = '@page {size:52px 50px; margin:0} @page:first {size:32px 25px} p {font:20px serif}';
        $body = '<p>1<code>ABCDEFG</code><strong>2345</strong></p>';
        $pages = $this->pages($body, $css, '');
        self::assertSame([
            [['1A', 0, 18]],
            [['BCDE', 0, 18], ['FG23', 0, 43]],
            [['45', 0, 18]],
        ], $this->lines($pages));
        $lines = array_merge(...$pages);
        self::assertSame([Font::TimesRoman, Font::Courier, Font::Courier, Font::TimesBold], array_column($lines, 'font'));
        self::assertSame([[1 => Font::Courier], [], [2 => Font::TimesBold], []], array_column($lines, 'fontChanges'));
        $this->assertPdfPages($css, $body, ['1A', 'BCDEFG23', '45']);
    }

    public function testAWideGlyphKeepsItsInlineStylesUntilTheCoverBreakIsKnown(): void
    {
        $body = '<p lang=en style="text-transform:uppercase">'
            .'<span lang=fr style="font-family:Times;color:red">iw<em>b</em></span>c</p>';
        $css = '@page {size:80px 40px; margin:0} @page:first {size:10px 20px}';
        $flow = Flow::read('<style>'.$css.'</style>'.$body, new Paper());
        $type = new ReflectionClass(TextLayout::class);
        $layout = $type->newInstanceWithoutConstructor();
        $type->getConstructor()->invoke($layout, $flow);
        [$first, $deferred] = iterator_to_array($type->getMethod('rows')->invoke($layout));
        self::assertSame('The next glyph is wider than the block.', $deferred->error);
        $line = $deferred->line;
        self::assertSame('WBC', $line->text);
        self::assertSame('wbc', $line->original);
        self::assertSame(Font::TimesRoman, $line->font);
        self::assertSame([1 => Font::TimesItalic, 2 => Font::Courier], $line->fontChanges);
        self::assertSame('ff0000', $line->color);
        self::assertSame([2 => '000000'], $line->colorChanges);
        self::assertSame('fr', $line->languageChanges[0]->tag);
        self::assertSame([0, 2], array_keys($line->languageChanges));
        self::assertNull($line->languageChanges[2]);
        self::assertSame($first->breaker, $deferred->breaker);

        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertSame([[['I', 0, 14]], [['WBC', 0, 14]]], $this->lines($pages));
        self::assertEquals($line->at(0, 14), $pages[1][0]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The next glyph is wider than the block.');
        Pdf::html('<style>@page {size:10px 40px; margin:0}</style>'.$body);
    }

    public function testFontChangesAndCaseMappingsShareTheHeadingAndItsLanguageMarkers(): void
    {
        $html = '<h1 style="font:20px Times;text-transform:uppercase;letter-spacing:1px">'
            .'a<strong lang=fr>b<em>c</em>d</strong><code>e</code>f</h1>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, ' Tm '));
        self::assertSame(1, substr_count($pdf, '/S /H1 '));
        self::assertStringContainsString('/Title <'.bin2hex('abcdef').'>', $pdf);
        self::assertStringContainsString('/Properties << /L1 << /Lang (fr) >> >>', $pdf);
        self::assertStringContainsString("0.750000 Tc /F4 15.00 Tf <41> Tj\n/Span /L1 BDC\n"
            ."/F6 15.00 Tf <42> Tj\n/F8 15.00 Tf <43> Tj\n/F6 15.00 Tf <44> Tj\nEMC\n"
            ."/F2 15.00 Tf <45> Tj\n/F1 15.00 Tf\n0 Tc\n/F4 15.00 Tf <46> Tj", $pdf);
        foreach (['Times-Roman', 'Times-Bold', 'Times-BoldItalic', 'Courier'] as $name) {
            self::assertStringContainsString('/BaseFont /'.$name.' /Encoding /WinAnsiEncoding /ToUnicode ', $pdf);
        }
    }

    public function testTheFirstVisibleBlockInheritsTheInlineFontAndChoosesItsNamedPage(): void
    {
        $html = '<style>@page Notes {size:200px 120px; margin:0} p {page:Notes}</style>'
            .'<div><strong hidden>X</strong><em lang=nl><p style="text-transform:capitalize">ijs</p></em></div>';
        $flow = Flow::read($html, new Paper(), Font::TimesRoman);
        self::assertSame(200, $flow->paper->widthPx);
        [[$line]] = iterator_to_array(TextLayout::pages($flow));
        self::assertSame('IJs', $line->text);
        self::assertSame(Font::TimesItalic, $line->font);
    }

    #[TestWith([[
        ['AA ', Font::Helvetica, 10], ['ii', Font::TimesItalic, 10], ['iW ', Font::Courier, 10],
        ['Z', Font::TimesRoman, 10], ['ZWi', Font::HelveticaBold, 10], ['iW a ', Font::CourierBold, 10],
        ['BBBBBB', Font::TimesBoldItalic, 10], ['BB c', Font::TimesRoman, 10],
    ]])]
    #[TestWith([[
        ['A', Font::Helvetica, 10], ['A', Font::Helvetica, 14], [' ', Font::Helvetica, 6],
        ['ii', Font::TimesItalic, 12], ['iW', Font::Courier, 16], [' ', Font::Courier, 8],
        ['ZZW', Font::Courier, 10], ['iiW a ', Font::HelveticaBold, 9],
        ['BB', Font::Helvetica, 12], ['iiiiiiiiiiii', Font::Helvetica, 3], [' c', Font::Helvetica, 10],
    ]])]
    public function testCoverEstimatesMatchGreedyWrappingAtEveryStartingLetter(array $runs): void
    {
        $text = '';
        $changes = [];
        foreach ($runs as [$run, $face, $size]) {
            $changes[strlen($text)] = new InlineBox($face, $size, 13);
            $text .= $run;
        }
        foreach ([[false, []], [true, []], [false, [6 => true, 11 => true, 21 => true]]] as [$anywhere, $breaks]) {
            $breaker = new LineBreaker(Font::Courier, 10, wordSpacingPx: -1, letterSpacingPx: 1, anywhere: $anywhere, fonts: $changes);
            foreach ([11, 19, 28, 42, 60, 90] as $width) {
                $starts = iterator_to_array($breaker->suffixStarts($text, $width, $breaks));
                for ($i = 0; $i < strlen($text); ++$i) {
                    if ($text[$i] === ' ') {
                        continue;
                    }
                    $boxes = $opportunities = [];
                    foreach ($changes as $at => $box) {
                        $boxes[max(0, $at - $i)] = $box;
                    }
                    foreach ($breaks as $at => $_) {
                        if ($at > $i) {
                            $opportunities[$at - $i] = true;
                        }
                    }
                    $suffix = new LineBreaker(Font::Courier, 10, null, -1, 1, $anywhere, $boxes);
                    $lines = iterator_to_array($suffix->wrap(substr($text, $i), $width, false, breaks: $opportunities));
                    $index = array_find_key($starts, static fn (int $start) => $start <= $i);
                    self::assertNotNull($index);
                    self::assertCount($index + 1, $lines);
                    self::assertLessThanOrEqual($breaker->maxCharactersPerLine($width), strlen($lines[0]->text));
                }
            }
        }
    }

    #[TestWith(['<p style="width:10px"><span style="font-family:Times">W</span></p>'])]
    #[TestWith(['<p style="letter-spacing:-4px"><i style="font-family:Times">X</i></p>'])]
    #[TestWith(['<p style="word-spacing:-5px"><span style="font-family:Times">A B</span></p>'])]
    #[TestWith(['<kbd style="display:inline-block">X</kbd>'])]
    #[TestWith(['<br style="font-family:Courier">'])]
    #[TestWith(['<wbr style="font-weight:bold">'])]
    #[TestWith(['<br style="font-style:italic">'])]
    public function testInvalidSpacingWidthsAndUnsupportedPropertiesFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
