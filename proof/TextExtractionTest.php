<?php

declare(strict_types=1);

namespace PocketArc\Galley\Proof;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Pdf;

final class TextExtractionTest extends TestCase
{
    #[TestWith([Font::Courier])]
    #[TestWith([Font::TimesRoman])]
    #[TestWith([Font::Helvetica])]
    public function testCopyingTransformedTextPreservesTheOriginalCase(Font $font): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/text-transform-print.html');
        self::assertIsString($html);
        self::assertSame(["order id\nbookshop sale\nTOTAL"], $this->extractPages(Pdf::html($html, font: $font)->output()));
    }

    #[TestWith(['page-text-transform', ["Order 17\norders Paid\npage i of ii", "Paid\norders Paid\npage ii of ii"]])]
    #[TestWith(['page-text-spacing', ["Order 17\na b c\nPage 1"]])]
    #[TestWith(['css-string-spaces', ["One\nOrders\nPage 1", "Two\nOrders\nPage 2"]])]
    #[TestWith(['margin-box-padding', ["North\nABC\nP1", "South\nABC\nP2"]])]
    #[TestWith(['margin-box-borders', ["North\nOrders\nP1", "South\nOrders\nP2"]])]
    #[TestWith(['margin-box-margins', ["North\nCode\nP1", "South\nCode\nP2"]])]
    #[TestWith(['margin-box-negative-margins', ["North\nOrders", "South\nOrders"]])]
    #[TestWith(['margin-box-dimensions', ["North\nCode\nP1", "South\nCode\nP2"]])]
    #[TestWith(['margin-box-size-limits', ["North\nOrders\nP1", "South\nOrders\nP2"]])]
    #[TestWith(['margin-box-decorations', ["North\nOrders\nP1", "South\nOrders\nP2"]])]
    #[TestWith(['margin-box-outlines', ["North\nOrders\nP1", "South\nOrders\nP2"]])]
    #[TestWith(['margin-box-z-index', ["1\nNorth", "2\nSouth"]])]
    #[TestWith(['logical-page', ["North\nOrders\nP1", "South\nOrders\nP2"]])]
    #[TestWith(['page-label-indentation', ["North\nOrders\nP1", "South\nOrders\nP2"]])]
    #[TestWith(['automatic-page-margins', ["North\nOrders\nP1", "South\nOrders\nP2"]])]
    #[TestWith(['page-box-sizing', ["North\nEast\nP1", "South\nWest\nP2"]])]
    #[TestWith(['page-size-limits', ["A\nB\nC\n1/2", "D\nE\n2/2"]])]
    #[TestWith(['custom-page-counters', [
        "Summary\nSheet 01\n1/3", "North\nEast\nSheet 02\nA / 2/3", "South\nWest\nSheet 03\nB / 3/3",
    ]])]
    #[TestWith(['inline-counter-styles', [
        "North\nFront *\nPart A / 100", "South\nBack +\nPart B / 100",
        "East\nFront **\nPart AA / 100", "West\nBack ++\nPart AB / 100",
    ]])]
    #[TestWith(['named-counter-styles', [
        "North\nFront 1\nFront / 3", "South\nBack Review\nBack / 3", "East\nFront Ship\nFront / 3",
    ]])]
    #[TestWith(['padded-counter-styles', ["North\n001 (02)", "South\n002 (01)", "East\n003 0000"]])]
    #[TestWith(['counter-style-ranges', ["North\nA Front", "South\nB Back", "East\n03 Front"]])]
    #[TestWith(['additive-counter-styles', ["North\nIIII IIII / 3", "South\nV V / 3", "East\nVI VI / 3"]])]
    #[TestWith(['extended-counter-styles', ["North\nI 0001", "South\nII 0002", "East\n003 0003"]])]
    #[TestWith(['running-headers', [
        "North\nSouth\nNorth South\nNorth / i", "South coast\nEastern hills\nSouth East\nEast / ii",
        "River\nEast East\nEast / iii East",
    ]])]
    #[TestWith(['running-counters', [
        "Orders\nOrders - 001 / p. 1\ni / 3", "Quantities\nOrders - 001 / p. 1\nii / 3",
        "Returns\nReturns - 003 / p. 3\niii / 3",
    ]])]
    #[TestWith(['generated-text-styles', ["a3. Returns\nBox volume: 120 cm3.\na3."]])]
    #[TestWith(['html-input', ["Item 14\nReturns"]])]
    #[TestWith(['section-counters', ["1 Orders\n1.1 Items\n1.2 Prices\n1 Orders", "2 Returns\n2.1 Postage\n2 Returns"]])]
    #[TestWith(['counter-labels', ["Orders\nItems\n1.1 Items / 1\nI. Orders", "Prices\n1.2 Prices / 2\nI. Orders"]])]
    #[TestWith(['reversed-counters', ["3. Pack\n2. Seal\nStep 3", "1. Send\nStep 1"]])]
    #[TestWith(['inline-quotes', ['[Read (Orders) first.', 'Then (Returns) A3.]']])]
    #[TestWith(['first-letter-content', [
        "Apples\nOranges\nA - O", "IJssel\nKiwi\nIJ - K", "(P)ears\nZ-star\n(P) - Z",
    ]])]
    public function testCopiedMarginLabelsKeepTheirOriginalCaseAndWordBoundaries(string $fixture, array $expected): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/'.$fixture.'-print.html');
        self::assertIsString($html);
        self::assertSame($expected, $this->extractPages(Pdf::html($html)->output()));
    }

    public function testCopyingNestedListItemsPreservesTheirLabelsAcrossSheets(): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/ordered-list-print.html');
        self::assertIsString($html);
        self::assertSame(["3. Box\n2. Send\nA. Air", "C. Sea\n1. Done"], $this->extractPages(Pdf::html($html)->output()));
    }

    public function testCopyingNestedListsOmitsDecorativeBulletsAndPreservesNumbers(): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/bulleted-list-print.html');
        self::assertIsString($html);
        self::assertSame(["Tools\nCut\nCopy", "Text\nImage\nHelp"], $this->extractPages(Pdf::html($html)->output()));
        $mixed = '<ul><li><h2>Tools</h2><ol><li>Cut<li>Copy</ol><li>Help</ul>';
        self::assertSame(["Tools\n1. Cut\n2. Copy\nHelp"], $this->extractPages(Pdf::html($mixed)->output()));
    }

    public function testCopyingCustomMarkersKeepsItemNumbersAndAttributeValues(): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/list-markers-print.html');
        self::assertIsString($html);
        self::assertSame(["3) Pack\n3.1) Box", "3.2) Seal\nOK Send"], $this->extractPages(Pdf::html($html)->output()));
        $mixed = '<html lang="en"><style>li::marker {content:"Bonjour "}</style>'
            .'<ol><li lang="fr"><p lang="en">Hello</p></li></ol>';
        self::assertSame(['Bonjour Hello'], $this->extractPages(Pdf::html($mixed)->output()));
    }

    public function testCopyingCustomListStylesPreservesPunctuationAcrossSheets(): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/list-counter-styles-print.html');
        self::assertIsString($html);
        self::assertSame(["(A) Pack\n(B) Seal\n(03) Send", "+ Add\n- Remove\n[ ] Check"],
            $this->extractPages(Pdf::html($html)->output()));
    }

    public function testCopyingInsideMarkersKeepsEachLabelOnItsFirstLine(): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/inside-markers-print.html');
        self::assertIsString($html);
        self::assertSame(["I. Pack it\ncarefully", "[ ] Check\n[ ] Send"], $this->extractPages(Pdf::html($html)->output()));

        $split = '<style>@page {size:60px 20px;margin:0} ol {list-style:decimal inside;padding:0;'
            .'letter-spacing:1px;word-spacing:2px}</style><ol><li>Pack</ol>';
        self::assertSame(['1.', 'Pack'], $this->extractPages(Pdf::html($split)->output()));
    }

    public function testCopyingNumberedHeadingsAndSpansKeepsTheLabelsInOrder(): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/block-list-items-print.html');
        self::assertIsString($html);
        self::assertSame(["A. Start\n(2) Pack it", "well\nC. Send"], $this->extractPages(Pdf::html($html)->output()));
    }

    public function testCopyingAHeadingKeepsTheBlockSpanInReadingOrderAcrossPages(): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/block-display-print.html');
        self::assertIsString($html);
        self::assertSame(["Box\nPack it", "well\nSend"], $this->extractPages(Pdf::html($html)->output()));
    }

    public function testGeneratedBlockAndRunningTitleAppearOnTheRightSheets(): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/generated-blocks-print.html');
        self::assertIsString($html);
        self::assertSame(["A4\nShipping\nShipping", "Next\nShipping"], $this->extractPages(Pdf::html($html)->output()));

        $prefix = '<style>@page {@top-center {content:string(t)}} span {string-set:t content()}'
            .'span::before {content:"A";display:block;break-before:page}</style><p>Intro<span>Book</span></p>';
        self::assertSame(['Intro', "A\nBook\nBook"], $this->extractPages(Pdf::html($prefix)->output()));
    }

    public function testCopyingTransformedMarkersPreservesTheirOriginalCase(): void
    {
        $html = '<ol type="a" style="text-transform:uppercase;letter-spacing:1px;word-spacing:2px">'
            .'<li><h2 style="text-transform:none;letter-spacing:normal">First</h2></ol>';
        self::assertSame(['a. First'], $this->extractPages(Pdf::html($html)->output()));
    }

    public function testPopplerInfersSpacesBetweenWidelySeparatedFooterCharacters(): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/page-text-alignment-print.html');
        self::assertIsString($html);
        $narrow = str_replace('width: 120px', 'width: 40px', $html, $count);
        self::assertSame(1, $count);
        self::assertSame(["One\nA B C\nP 1 X", "Two\nA B C\nP 2 X"], $this->extractPages(Pdf::html($html)->output()));
        self::assertSame(["One\nA B C\nP1X", "Two\nA B C\nP2X"], $this->extractPages(Pdf::html($narrow)->output()));
    }

    public function testCopyingColoredTextPreservesCaseAndCollapsesFormFeedsAcrossSpans(): void
    {
        $html = '<style>@page {size:48px 25px; margin:0} p {font-size:20px; text-transform:uppercase}</style>'
            .'<p>&#12;a <span style="color:red">&#12;bc de</span>f</p>';
        self::assertSame(['a bc', 'def'], $this->extractPages(Pdf::html($html)->output()));
    }

    public function testCopyingMixedFontsPreservesCaseWhenThePageWidthChanges(): void
    {
        $html = '<style>@page {size:52px 50px; margin:0} @page:first {size:32px 25px}'
            .' p {font:20px serif; text-transform:uppercase}</style>'
            .'<p lang=en>z<code lang=fr style="color:red">abcDefg</code><strong lang=nl>abCd</strong></p>';
        self::assertSame(['za', "bcDe\nfgab", 'Cd'], $this->extractPages(Pdf::html($html)->output()));
    }

    public function testCopyingAHighlightedNumberKeepsAllTenDigitsAcrossPages(): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/inline-backgrounds-print.html');
        self::assertIsString($html);
        self::assertSame(["Order\n01234", "56789\nready"], $this->extractPages(Pdf::html($html)->output()));
    }

    public function testCopyingTextKeepsTheEnlargedLetterOnTheCover(): void
    {
        $html = '<style>@page {size:80px 20px; margin:0} @page:first {size:20px 80px}'
            .'p {break-inside:avoid; text-transform:uppercase} span {font-size:32px}</style>'
            .'X<p>Ab<span>c</span>Defg</p>';
        self::assertSame(["X\nAb\nc", 'Defg'], $this->extractPages(Pdf::html($html)->output()));
    }

    public function testCopyingSubscriptsAndSuperscriptsKeepsDigitsInReadingOrder(): void
    {
        $html = '<style>p {font:30px monospace; text-transform:uppercase}</style>'
            .'<p>H<sub>2</sub>O</p><p>Area in m<sup>2</sup></p>';
        self::assertSame(["H2O\nArea in m2"], $this->extractPages(Pdf::html($html)->output()));
    }

    public function testCopyingRaisedTextPreservesCaseWhenThePageWidthChanges(): void
    {
        $html = '<style>@page {size:48px 60px; margin:0} @page:first {size:24px 30px}'
            .'span {font:20px monospace; vertical-align:6px} p {font:10px Courier; text-transform:uppercase}</style>'
            .'<p><span>AbcdEf</span>g</p>';
        self::assertSame(['Ab', "cdEf\ng"], $this->extractPages(Pdf::html($html)->output()));
    }

    public function testCopyingTransformedTextAcrossBlockFontsPreservesTheOriginalCase(): void
    {
        $html = '<style>html {text-transform:uppercase; letter-spacing:1px}'
            .'h1 {font-family:Helvetica} p {font-family:Times}</style>'
            .'<h1>Order aBc</h1><div>Box dEf</div><p>Paid gHi</p><h1>Receipt jKl</h1>';

        self::assertSame(["Order aBc\nBox dEf\nPaid gHi\nReceipt jKl"], $this->extractPages(Pdf::html($html)->output()));
    }

    #[TestWith(['monospace'])]
    #[TestWith(['sans-serif'])]
    #[TestWith(['serif'])]
    public function testCopyingTextAcrossUprightAndSlantedFacesPreservesCase(string $family): void
    {
        $html = '<style>html {font-family:'.$family.'; text-transform:uppercase; letter-spacing:1px}'
            .'section {font-style:italic} h1 {font-weight:bold} footer {font-style:normal; font-weight:bold}</style>'
            .'<p>Order aBc</p><section><p>Box dEf</p><h1>Paid gHi</h1><footer>Receipt jKl</footer></section>';
        $pdf = Pdf::html($html)->output();

        self::assertSame(["Order aBc\nBox dEf\nPaid gHi\nReceipt jKl"], $this->extractPages($pdf));
    }

    #[TestWith([Font::Courier, 'none', "Wi\nii Wi\nii Wi\nii"])]
    #[TestWith([Font::Courier, 'lowercase', "Wi\nii Wi\nii Wi\nii"])]
    #[TestWith([Font::TimesRoman, 'none', "Wi ii\nWi ii Wi\nii"])]
    #[TestWith([Font::TimesRoman, 'lowercase', "Wi ii\nWi ii Wi\nii"])]
    #[TestWith([Font::Helvetica, 'none', "Wi ii\nWi ii Wi\nii"])]
    #[TestWith([Font::Helvetica, 'lowercase', "Wi ii Wi\nii Wi ii"])]
    public function testCopyingIndentedJustifiedTextPreservesWordsAcrossLines(
        Font $font,
        string $transform,
        string $expected,
    ): void {
        $html = '<html style="font-size:20px;text-transform:'.$transform.'">'
            .'<p style="width:70px;text-indent:12px;text-align:justify">Wi ii Wi ii Wi ii</p>';
        $pdf = Pdf::html($html, font: $font)->output();
        self::assertSame([$expected], $this->extractPages($pdf));
    }

    public function testCopyingTextWithFontSizeKeywordsKeepsTheFooterOnTheSecondPage(): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/font-size-keywords-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html(str_replace('139px', '138px', $html))->output();

        self::assertSame([
            "Order 42\n0123456789\n0123456789\nPacking slip\n1",
            "Ready to ship\nPacking slip\n2",
        ], $this->extractPages($pdf));
    }

    #[TestWith(['word-breaks', ['book', "shop sale\nBOX-123456\nNorth\nEast"]])]
    #[TestWith(['zero-width-space', ['ord-', "57a9\nABCD\nE F"]])]
    public function testCopyingAcrossAnOptionalBreakKeepsTheOriginalCaseAndOmitsTheMarker(
        string $fixture,
        array $expected,
    ): void {
        $html = file_get_contents(__DIR__.'/fixtures/'.$fixture.'-print.html');
        self::assertIsString($html);
        self::assertSame($expected, $this->extractPages(Pdf::html($html)->output()));
    }

    #[TestWith(['line-break', ['id abc', "def\nID\nABCDEF"]])]
    #[TestWith(['css-word-break', ['id abc', "def123\nID\nABCDEF\n12345678\n9"]])]
    public function testCopyingAWrappedHeadingPreservesTheOriginalCaseAcrossPages(string $fixture, array $expected): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/'.$fixture.'-print.html');
        self::assertIsString($html);
        self::assertSame($expected, $this->extractPages(Pdf::html($html)->output()));
    }

    #[TestWith([Font::Courier])]
    #[TestWith([Font::TimesRoman])]
    #[TestWith([Font::Helvetica])]
    public function testLetterAndWordSpacingPreserveOriginalCaseAndSpaces(Font $font): void
    {
        $html = '<html style="font-size:20px"><h1 style="text-transform:uppercase;letter-spacing:1px;word-spacing:2px">'
            .'Order <span>ab</span> 17</h1>';
        self::assertSame(['Order ab 17'], $this->extractPages(Pdf::html($html, font: $font)->output()));
    }

    #[TestWith([Font::Courier])]
    #[TestWith([Font::TimesRoman])]
    #[TestWith([Font::Helvetica])]
    public function testSpacedTextBreaksAcrossPagesAtASpaceAndWithinAWord(Font $font): void
    {
        $html = '<style>@page {size:72px 25px; margin:0} html {font-size:20px; text-transform:uppercase;'
            .'letter-spacing:1px; word-spacing:2px}</style><p>Box 1 Paperbacks</p>';
        $pdf = Pdf::html($html, font: $font)->output();

        self::assertSame(['Box 1', 'Paper', 'backs'], $this->extractPages($pdf));
        self::assertStringContainsString("\n0 Tw\n0 Tc\n<".bin2hex('1 ')."> Tj\nET", $pdf);
    }

    public function testCopyingAnAbbreviationAcrossPagesKeepsItsOriginalCaseAndOmitsTheExpansion(): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/abbreviation-print.html');
        self::assertIsString($html);
        self::assertSame(['asc', "ii\nUTC ETA kg"], $this->extractPages(Pdf::html($html)->output()));
    }

    public function testCopyingUnderlinedWordsAcrossPagesPreservesTheOriginalCaseAndSpaces(): void
    {
        $html = '<style>@page {size:60px 25px; margin:0} p {font:20px/25px Courier; text-transform:uppercase}</style>'
            .'<p><u>Ab cd Ef gh</u></p>';
        self::assertSame(['Ab cd', 'Ef gh'], $this->extractPages(Pdf::html($html)->output()));
    }

    private function extractPages(string $pdf): array
    {
        $process = proc_open(['pdftotext', '-raw', '-eol', 'unix', '-', '-'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        [$input, $output] = $pipes;
        try {
            $written = fwrite($input, $pdf);
            fclose($input);
            $text = stream_get_contents($output);
        } finally {
            fclose($output);
            $status = proc_close($process);
        }

        self::assertSame(strlen($pdf), $written);
        self::assertSame(0, $status);
        self::assertIsString($text);

        self::assertStringEndsWith("\f", $text);
        $pages = explode("\f", substr($text, 0, -1));

        return array_map(static fn (string $page) => rtrim($page, "\n"), $pages);
    }
}
