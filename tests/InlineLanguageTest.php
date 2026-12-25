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
        self::assertSame([['fr', 'C'], ['fr', 'DEF']], $this->phrases($streams[1][0]));
        self::assertSame([['fr', 'GHIJKL'], ['fr', 'M'], ['de', 'NOPQR']], $this->phrases($streams[1][1]));
        self::assertSame([['de', 'ST']], $this->phrases($streams[1][2]));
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

    private function phrases(string $pdf): array
    {
        self::assertSame(substr_count($pdf, ' BDC'), substr_count($pdf, "EMC\n"));
        preg_match_all('~/Span << /Lang \(([^)]*)\) >> BDC\n(.*?)EMC\n~s', $pdf, $matches, PREG_SET_ORDER);
        self::assertCount(substr_count($pdf, '/Span <<'), $matches);
        $phrases = [];
        foreach ($matches as [, $language, $content]) {
            self::assertStringNotContainsString(' Tm ', $content);
            self::assertStringNotContainsString('ET', $content);
            preg_match_all('/<([a-f0-9]+)> Tj/', $content, $letters);
            $phrases[] = [$language, hex2bin(implode('', $letters[1]))];
        }

        return $phrases;
    }
}
