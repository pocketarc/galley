<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InlineLanguageTest extends TestCase
{
    #[TestWith(['005', 'fr'])]
    #[TestWith(['007', 'fr-CH'])]
    #[TestWith(['009', 'fr-Latn-FR'])]
    #[TestWith(['011', 'fr-Latn-FR'])]
    #[TestWith(['015', 'fr-Latn-FR'])]
    #[TestWith(['017', 'fr-Latn-FR-x-foobar'])]
    #[TestWith(['019', 'fr'])]
    public function testUpstreamSelectorsPrintOneGreenPhrase(string $number, string $language): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/selectors/selectors-4/lang-'.$number.'.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html, font: Font::TimesRoman);
        self::assertCount(1, $pdf->papers);
        self::assertStringContainsString('/Lang (en-US)', $pdf->output());
        self::assertStringContainsString("0.000000 0.501961 0.000000 rg\n", $pdf->output());
        self::assertSame([[$language, 'This should be green']], $this->phrases($pdf->output()));
    }

    public function testReturningToTheBlockLanguageAndClearingItAreDifferent(): void
    {
        $html = '<html lang=en><p>Say <span lang=fr>bonjour<span lang=EN> or </span>salut'
            .'<span lang=""> 17</span>!</span>.</p>';
        $pdf = Pdf::html($html)->output();
        self::assertSame([['fr', 'bonjour'], ['fr', 'salut'], ['', ' 17'], ['fr', '!']], $this->phrases($pdf));
        self::assertSame(1, substr_count($pdf, '/S /P '));
        self::assertSame(1, substr_count($pdf, ' Tm '));
        self::assertSame(1, substr_count($pdf, '/MCID 0 >> BDC'));
        self::assertStringContainsString("EMC\n<206f7220> Tj\n/Span", $pdf);
        self::assertStringContainsString("EMC\n<2e> Tj\nET", $pdf);
    }

    public function testAColorChangeAndTheLastLetterStayWithinTheDutchPhrase(): void
    {
        $html = '<html lang=en><p style="letter-spacing:1px;word-spacing:2px;text-transform:capitalize">'
            .'a <span lang=nl>i<span style="color:green">j</span>s</span><br>z</p>';
        $pdf = Pdf::html($html)->output();
        self::assertSame([['nl', 'IJs']], $this->phrases($pdf));
        self::assertStringContainsString("<49> Tj\n0.000000 0.501961 0.000000 rg\n<4a> Tj", $pdf);
        self::assertStringContainsString("0 Tw\n0 Tc\n0.000000 0.000000 0.000000 rg\n<73> Tj\nEMC\n<20> Tj", $pdf);
        [[$first, $second]] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['a ijs', 'z'], [$first->original, $second->original]);
        self::assertSame([], $second->languageChanges);
    }

    #[TestWith(['i<span lang=nl>js ijs</span>', 'Ijs IJs'])]
    #[TestWith(['<span lang=nl>i</span>js', 'Ijs'])]
    #[TestWith(['<span lang=nl>i<span lang="">j</span>s</span>', 'Ijs'])]
    #[TestWith(['<span lang=nl-BE>i</span><span lang=NL>js</span>', 'IJs'])]
    #[TestWith(['<span lang=nl>i</span><span lang=dut>js</span>', 'IJs'])]
    #[TestWith(['<span lang=NLD>i</span><span lang=dut-BE>js</span>', 'IJs'])]
    #[TestWith(['<span lang=dut-BE>i</span><span lang=nld>js</span>', 'IJs'])]
    #[TestWith(['<span lang=nld>i</span>js', 'Ijs'])]
    #[TestWith(['bi<span lang=nl>j</span>', 'Bij'])]
    #[TestWith(["l'<span lang=nl>ijs</span>", "L'ijs"])]
    public function testDutchCapitalizationRespectsTheLanguageOfBothLetters(string $body, string $expected): void
    {
        $html = '<p lang=en style="text-transform:capitalize">'.$body.'</p>';
        [[$line]] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame($expected, $line->text);
        self::assertSame(strtolower($expected), $line->original);
    }

    public function testWrappedLinesShareOneLanguageResourceAcrossPages(): void
    {
        $tag = 'eng'.str_repeat('-a', 32766);
        $html = '<p style="width:20px"><span lang="'.$tag.'">'.str_repeat('AB', 200).'</span></p>';
        $document = Pdf::html($html);
        self::assertGreaterThan(1, count($document->papers));
        $pdf = $document->output();
        self::assertLessThan(2 * strlen($tag), strlen($pdf));
        self::assertSame(1, substr_count($pdf, $tag));
        self::assertStringContainsString('/Properties << /L1 << /Lang ('.$tag.') >> >>', $pdf);
        self::assertSame(200, substr_count($pdf, '/Span /L1 BDC'));
    }

    public function testTheLanguageDictionaryCountsDistinctOverridesOnly(): void
    {
        $spans = '';
        for ($i = 0; $i < 4095; ++$i) {
            $spans .= '<span lang="x-'.$i.'">X</span>';
        }
        $pdf = Pdf::html($spans.'<span lang="x-0">Y</span>')->output();
        self::assertStringContainsString('/L4095 << /Lang (x-4094) >>', $pdf);
        self::assertSame(2, substr_count($pdf, '/Span /L1 BDC'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A PDF can contain up to 4,095 distinct inline language overrides.');
        Pdf::html($spans.'<span lang="x-4095">Y</span>');
    }

    public function testAHeadingKeepsOneBookmarkAsTheLanguageContinuesOnAWiderPage(): void
    {
        $html = '<style>@page {size:60px 40px; margin:0} @page :first {width:30px}</style>'
            .'<h2 lang=en>AB<span lang=fr>CDEFGHIJKLM<span lang=de>NOPQRST</span></span>U</h2>';
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        self::assertSame(1, substr_count($pdf->output(), '/S /H2 '));
        self::assertStringContainsString('/Title <'.bin2hex('ABCDEFGHIJKLMNOPQRSTU').'>', $pdf->output());
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        self::assertCount(3, $streams[1]);
        self::assertSame([['fr', 'C'], ['fr', 'DEF']], $this->phrases($pdf->output(), $streams[1][0]));
        self::assertSame([['fr', 'GHIJKL'], ['fr', 'M'], ['de', 'NOPQR']], $this->phrases($pdf->output(), $streams[1][1]));
        self::assertSame([['de', 'ST']], $this->phrases($pdf->output(), $streams[1][2]));
    }

    public function testASpanPassesItsLanguageToNestedBlocksAndRestoresTheOuterLanguage(): void
    {
        $html = '<html lang=en><div style="text-transform:capitalize"><span lang=nl>ijs'
            .'<p>ijs</p><p lang=en>ijs</p>ijs</span><p>ijs</p></div>';
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['IJs', 'IJs', 'Ijs', 'IJs', 'Ijs'], array_column($lines, 'text'));
        self::assertSame('nl', $lines[1]->language?->tag);
        self::assertSame([['nl', 'IJs'], ['nl', 'IJs']], $this->phrases(Pdf::html($html)->output()));
    }

    public function testRedundantAndEmptySpansLeaveThePdfUnchanged(): void
    {
        $plain = '<html lang=fr><p>Bonjour</p>';
        $input = '<html lang=fr><p>Bon<span lang=FR>jo</span><span lang=nl></span>ur<span lang=en hidden>!</span></p>';
        self::assertSame(Pdf::html($plain)->output(), Pdf::html($input)->output());
        self::assertSame(Pdf::html('X')->output(), Pdf::html('<span lang="">X</span>')->output());
    }

    public function testLanguageOverridesControlWhichCaseChangesArePrintable(): void
    {
        $start = '<html lang=tr><p style="text-transform:uppercase">';
        $pdf = Pdf::html($start.'<span lang=en>i</span> <span lang="">i</span></p>')->output();
        self::assertSame([['en', 'I'], ['', 'I']], $this->phrases($pdf));
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($start.'<span lang=en>i</span>i</p>');
    }

    #[TestWith(['<span lang="en&#41;">A</span>'])]
    #[TestWith(['<span lang="fr-" hidden>A</span>'])]
    #[TestWith(['<span lang=az style="text-transform:lowercase">I</span>'])]
    public function testInvalidOrUnprintableSpanLanguagesFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    private function phrases(string $pdf, ?string $stream = null): array
    {
        preg_match_all('~/L(\d+) << /Lang \(([^)]*)\) >>~', $pdf, $entries);
        $languages = array_combine($entries[1], $entries[2]);
        $stream ??= $pdf;
        self::assertSame(substr_count($stream, ' BDC'), substr_count($stream, "EMC\n"));
        preg_match_all('~/Span /L(\d+) BDC\n(.*?)EMC\n~s', $stream, $matches, PREG_SET_ORDER);
        self::assertCount(substr_count($stream, '/Span '), $matches);
        $phrases = [];
        foreach ($matches as [, $id, $content]) {
            self::assertArrayHasKey($id, $languages);
            self::assertStringNotContainsString(' Tm ', $content);
            self::assertStringNotContainsString('ET', $content);
            preg_match_all('/<([a-f0-9]+)> Tj/', $content, $letters);
            $phrases[] = [$languages[$id], hex2bin(implode('', $letters[1]))];
        }

        return $phrases;
    }
}
