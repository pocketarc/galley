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

final class TextTransformTest extends TestCase
{
    public function testUpstreamParsingExamples(): void
    {
        $supported = [
            'none' => 'aB cD',
            'uppercase' => 'AB CD',
            'lowercase' => 'ab cd',
            'capitalize' => 'AB CD',
        ];
        foreach (['valid', 'invalid'] as $kind) {
            $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-text/parsing/text-transform-'.$kind.'.html');
            self::assertIsString($html);
            preg_match_all('/test_'.$kind.'_value\("text-transform", "([^"]+)"/', $html, $matches);
            self::assertCount(19, $matches[1]);
            $accepted = [];
            foreach ($matches[1] as $value) {
                $css = 'text-transform:'.$value;
                if ($kind === 'valid' && isset($supported[$value])) {
                    $input = '<html style="text-transform:lowercase"><p style="'.$css.'">aB cD</p>';
                    self::assertSame([$supported[$value]], $this->text($input));
                    foreach ([
                        '@page {'.$css.'; @top-left {content:"aB cD"}}',
                        '@page {@top-left {content:"aB cD";'.$css.'}}',
                    ] as $rule) {
                        $bytes = Pdf::html('<style>'.$rule.'</style>')->output();
                        self::assertSame([$supported[$value], 'aB cD'], $this->pdfText($bytes));
                    }
                    $accepted[] = $value;
                    continue;
                }
                try {
                    Pdf::html('<style media="screen">p {'.$css.'}</style><p>ab</p>');
                    self::fail($css);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString($css, $error->getMessage());
                }
            }
            self::assertEqualsCanonicalizing($kind === 'valid' ? array_keys($supported) : [], $accepted);
        }
    }

    public function testUpstreamCapitalizationIncludesBoundariesInsideSpans(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-text/text-transform/text-transform-capitalize-036.html');
        self::assertIsString($html);
        preg_match_all('~<div id="div\d+".*?</div>|a<span id="span1".*?</span>c~s', $html, $inputs);
        preg_match_all('/assert_equals\(div\.innerText(?:\.trim\(\))?, "([^"]+)"/', $html, $outputs);
        self::assertCount(6, $inputs[0]);
        self::assertCount(6, $outputs[1]);
        foreach ($inputs[0] as $i => $input) {
            $expected = $outputs[1][$i];
            if (str_starts_with($input, 'a<span')) {
                $expected = 'a'.$expected.'c';
            }
            self::assertSame([$expected], $this->text($input), $input);
        }
    }

    public function testThePdfMapsOnlyChangedLettersBackToTheirSourceCase(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/text-transform-print.html');
        self::assertIsString($html);
        foreach (Font::cases() as $font) {
            $pdf = Pdf::html($html, font: $font);
            self::assertCount(1, $pdf->papers);
            $bytes = $pdf->output();
            self::assertStringStartsWith("%PDF-1.4\n", $bytes);
            self::assertSame(3, substr_count($bytes, '/S /P '));
            self::assertSame(2, substr_count($bytes, '/BaseFont /'.$font->value.' '));
            self::assertSame(['ORDER idBookshop Saletotal', 'order idbookshop saleTOTAL'], $this->pdfText($bytes, $font));
        }
    }

    public function testGeneratedHeadingNumberCopiesInItsOriginalCase(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/generated-text-styles-print.html');
        self::assertIsString($html);
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, preg_match('~/H2 << /MCID \d+ >> BDC\n(.*?)\nEMC~s', $bytes, $heading));
        $runs = $this->textRuns($heading[1], $this->fontMappings($bytes));
        self::assertSame(['A', 'a', Font::CourierBold->value], $runs[0]);
        self::assertSame('A3. Returns', implode('', array_column($runs, 0)));
        self::assertSame('a3. Returns', implode('', array_column($runs, 1)));
    }

    public function testTheCascadeAndHiddenSpansDoNotIntroduceWordBoundaries(): void
    {
        $html = '<style>html {text-transform:uppercase} body {text-transform:Capitalize}'
            .'#name {text-transform:none !important} .code {text-transform:lowercase}</style>'
            .'<div>your <span id="name" style="text-transform:uppercase">e</span>mail'
            .'<p>pa<span hidden> </span>id-in-<span>full</span> <span class="code">SKU27</span></p>'
            .'<span>new</span> order<br>thank you</div>';
        self::assertSame(['Your email', 'Paid-In-Full sku27', 'New Order', 'Thank You'], $this->text($html));
    }

    public function testTimesRomanWrapsTheDisplayedLettersAndKeepsTheOriginalTextAcrossSheets(): void
    {
        $style = '<style>@page {size:156px 100px;margin:0 12px} @page :first {size:102px 25px}'
            .'html {font-size:20px; text-transform:uppercase; white-space:pre-line}</style>';
        $input = $style."<p>ii  ii Order\t17 paid in full\nThank you</p>";
        $pages = iterator_to_array(TextLayout::pages(Flow::read($input, new Paper(), Font::TimesRoman)));
        self::assertCount(2, $pages);
        self::assertSame(['II II'], array_column($pages[0], 'text'));
        self::assertSame(['ORDER 17', 'PAID IN FULL', 'THANK YOU'], array_column($pages[1], 'text'));
        $bytes = Pdf::html($input, font: Font::TimesRoman)->output();
        self::assertSame(1, substr_count($bytes, '/S /P '));
        self::assertSame(['II II ORDER 17 PAID IN FULL THANK YOU', 'ii ii Order 17 paid in full Thank you'], $this->pdfText($bytes));
        $lower = str_replace('uppercase', 'lowercase', $input);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($lower, new Paper(), Font::TimesRoman)));
        self::assertSame(['ii ii order'], array_column($pages[0], 'text'));
        self::assertSame(['17 paid in full', 'thank you'], array_column($pages[1], 'text'));
    }

    public function testSoftWrapsNeverCapitalizeTheMiddleOfAWord(): void
    {
        $html = '<style>html {font-size:20px; text-transform:capitalize} @page {size:36px 25px; margin:0}</style>'
            .'<p>bo<span>oks</span>hop<br>sale</p>';
        self::assertSame(['Boo', 'ksh', 'op', 'Sal', 'e'], $this->text($html));
        self::assertSame(['Bookshop Sale', 'bookshop sale'], $this->pdfText(Pdf::html($html)->output()));
    }

    #[TestWith(['inter-word', 'Tw'])]
    #[TestWith(['inter-character', 'Tc'])]
    public function testSpacingAndFontChangesLeaveTheExtractionSpaceIntact(string $method, string $operator): void
    {
        $html = '<p style="text-transform:uppercase; text-align:justify-all; text-justify:'.$method.'">'
            .'a bC<br>De f<br><span style="text-transform:lowercase">GH i</span></p>';
        $bytes = Pdf::html($html)->output();
        self::assertSame(6, substr_count($bytes, ' '.$operator));
        self::assertSame(['A BC DE F gh i', 'a bC De f GH i'], $this->pdfText($bytes));
    }

    public function testThePdfStringLimitStillAppliesInsideAChangedRun(): void
    {
        $text = str_repeat('I', 65536);
        $html = '<html style="font-size:1px"><p style="text-transform:lowercase">'.$text.'<br>X</p></html>';
        $bytes = Pdf::html($html, new Paper(19200, 100, 0), Font::TimesRoman)->output();
        preg_match_all('/<([0-9a-f]+)> Tj/', $bytes, $matches);
        self::assertSame([65535, 1, 1, 1], array_map('strlen', array_map('hex2bin', $matches[1])));
        self::assertSame([strtolower($text).' x', $text.' X'], $this->pdfText($bytes));
    }

    public function testAnUnchangedLineUsesTheOriginalFontAndMetadata(): void
    {
        $input = '<html lang="en"><title>Bookshop</title><style>@page {@top-left {content:"ORDER"}}</style>'
            .'<body><span hidden>hidden</span>PAID</body></html>';
        $styled = str_replace('lang="en"', 'lang="en" style="text-transform:uppercase"', $input);
        self::assertSame(Pdf::html($input)->output(), Pdf::html($styled)->output());
        self::assertStringNotContainsString('/ToUnicode', Pdf::html($styled)->output());
    }

    public function testCapitalizationLooksAcrossApostrophesAndDutchLetterPairs(): void
    {
        $html = '<html lang="nl-NL"><p style="text-transform:capitalize">i<span>js</span> ijzer'
            ."<br>john'<span>s</span> order<br>wij<span>zer</span></p></html>";
        self::assertSame(['IJs IJzer', "John's Order", 'Wijzer'], $this->text($html));
        $english = str_replace('nl-NL', 'en', $html);
        self::assertSame(['Ijs Ijzer', "John's Order", 'Wijzer'], $this->text($english));
    }

    public function testMarginLabelsPreserveTheirSourceCaseAndViewerNumbering(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/page-text-transform-print.html');
        self::assertIsString($input);
        $pdf = Pdf::html($input);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(6, substr_count($bytes, '/Type /Pagination'));
        self::assertStringContainsString('/PageLabels << /Nums [0 << /S /r >>] >>', $bytes);
        self::assertSame([
            'Order 17ORDERSPaidPAGE I OF IIPaidordersPaidpage ii of ii',
            'Order 17ordersPaidpage i of iiPaidordersPaidpage ii of ii',
        ], $this->pdfText($bytes, Font::Helvetica));
        self::assertStringContainsString('94.968000 4.50 Tm', $bytes);
        self::assertStringContainsString('107.64 4.50 Tm', $bytes);
    }

    public function testMarginWordsCanSpanStringsAndCountersInTheDocumentLanguage(): void
    {
        $html = '<html lang="nl"><style>@page {counter-set:page 9; text-transform:capitalize !important;'
            .'@top-left {content:counter(page, lower-alpha) "jsland"}'
            .'@top-center {content:"book" "shop"} @top-right {content:"id";text-transform:none !important}}'
            .'@page :first {text-transform:uppercase; @top-right {text-transform:uppercase}}'
            .'</style><body lang="en">X</body></html>';
        self::assertSame(['XIJslandBookshopid', 'Xijslandbookshopid'], $this->pdfText(Pdf::html($html)->output()));
    }

    public function testMarginOverflowUsesTheWidthOfTheDisplayedLetters(): void
    {
        $html = '<style>@page {size:24px 60px;margin:20px 0 0; font-family:Helvetica;'
            .'@top-right {content:"WW";text-transform:lowercase}}</style>X';
        self::assertSame(['Xww', 'XWW'], $this->pdfText(Pdf::html($html)->output()));
        $this->expectException(InvalidArgumentException::class);
        Pdf::html(str_replace(['WW', 'lowercase'], ['ww', 'uppercase'], $html));
    }

    #[TestWith(['<html lang=tr><style>@page {text-transform:uppercase;@top-left {content:counter(page, lower-roman)}}</style>'])]
    #[TestWith(['<html lang=az><style>@page {@top-left {content:"I";text-transform:lowercase}}</style>'])]
    #[TestWith(['<html lang="tr"><p style="text-transform:uppercase">izmir</p></html>'])]
    #[TestWith(['<html lang="AZ-latn"><p style="text-transform:lowercase">I</p></html>'])]
    #[TestWith(['<html lang="tr-TR"><p style="text-transform:capitalize">istanbul</p></html>'])]
    #[TestWith(['<style media="screen">p {text-transform:upper/**/case}</style><p>text</p>'])]
    #[TestWith(['<style media="screen">@page {text-transform:full-width}</style>'])]
    #[TestWith(['<style>@page {@top-left {text-transform:upper/**/case}}</style>'])]
    public function testUnsupportedTransformsAreRejected(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    private function text(string $html): array
    {
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));

        return array_column(array_merge(...$pages), 'text');
    }

    private function fontMappings(string $bytes): array
    {
        preg_match_all('~^(\d+) 0 obj\n(.+?)\nendobj~ms', $bytes, $matches);
        $objects = array_combine($matches[1], $matches[2]);
        self::assertSame(1, preg_match('~/Resources << /Font << ([^>]+) >>~', $bytes, $dictionary));
        preg_match_all('~/(F\d+) (\d+) 0 R~', $dictionary[1], $resources, PREG_SET_ORDER);
        $fonts = [];
        foreach ($resources as [, $name, $id]) {
            self::assertArrayHasKey($id, $objects);
            $font = $objects[$id];
            self::assertSame(1, preg_match('~/Type /Font /Subtype /Type1 /BaseFont /(\S+)~', $font, $face));
            $fonts[$name] = null;
            if (!str_contains($font, '/ToUnicode')) {
                continue;
            }
            self::assertSame(1, preg_match('~/ToUnicode (\d+) 0 R~', $font, $map));
            self::assertArrayHasKey($map[1], $objects);
            self::assertSame(1, preg_match('~\A<< /Length (\d+) >>\nstream\n(.*)endstream\z~s', $objects[$map[1]], $stream));
            self::assertSame(sprintf('%d', strlen($stream[2])), $stream[1]);
            self::assertStringContainsString("2 beginbfrange\n<41> <5A> <0061>\n<61> <7A> <0041>\nendbfrange", $stream[2]);
            $fonts[$name] = $face[1];
        }

        return $fonts;
    }

    private function pdfText(string $bytes, ?Font $mappedFace = null): array
    {
        $fonts = $this->fontMappings($bytes);
        if ($mappedFace !== null) {
            self::assertSame([$mappedFace->value], array_values(array_filter($fonts)));
        }
        $runs = $this->textRuns($bytes, $fonts);

        return [implode('', array_column($runs, 0)), implode('', array_column($runs, 1))];
    }

    private function textRuns(string $stream, array $fonts): array
    {
        preg_match_all('~/(F\d+) [\d.]+ Tf|<([0-9a-f]*)> Tj~', $stream, $matches, PREG_SET_ORDER);
        $mappedFace = null;
        $runs = [];
        foreach ($matches as $match) {
            if (!isset($match[2])) {
                self::assertArrayHasKey($match[1], $fonts);
                $mappedFace = $fonts[$match[1]];
                continue;
            }
            $text = hex2bin($match[2]);
            self::assertIsString($text);
            $original = $mappedFace === null ? $text : strtr($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz',
                'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ');
            $runs[] = [$text, $original, $mappedFace];
        }

        return $runs;
    }
}
