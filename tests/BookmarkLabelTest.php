<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BookmarkLabelTest extends TestCase
{
    private static function labels(Pdf $pdf): array
    {
        preg_match_all('~/Title <([0-9a-f]*)> /Parent ~', $pdf->output(), $matches);

        return array_map(hex2bin(...), $matches[1]);
    }

    public function testUpstreamUntypedStringFallbacks(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-values/attr-notype-fallback';
        $html = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        preg_match_all('/#(\w+)::after\s*\{\s*content: (attr\([^,]+, "[^"]*"\));/', $html, $cases, PREG_SET_ORDER);
        self::assertCount(4, $cases);
        foreach ($cases as [, $id, $value]) {
            self::assertSame(1, preg_match('/<div id="'.$id.'"([^>]*)>/', $html, $tag));
            self::assertSame(1, preg_match('/#'.$id.'::after\s*\{\s*content: "([^"]*)";/', $reference, $label));
            $markup = '<style>h1 {bookmark-label:'.$value.'}</style><h1'.$tag[1].'>Title</h1>';
            $markup = str_replace(['does-exist', 'does-not-exist'], ['data-value', 'data-absent'], $markup);
            self::assertSame([$label[1]], self::labels(Pdf::html($markup)), $id);
        }
    }

    #[TestWith(['attr(title)', ''])]
    #[TestWith(['attr(title, "Untitled")', 'Untitled'])]
    #[TestWith(['attr(title, content())', 'Orders'])]
    #[TestWith(['"A" attr(title raw-string) "B"', 'Orders'])]
    #[TestWith(['"A" attr(title) "B"', 'AB'])]
    #[TestWith(['"A" attr(title raw-string, "B") "C"', 'ABC'])]
    #[TestWith(['"[" attr(title raw-string, content(text)) "]"', '[Orders]'])]
    #[TestWith(['attr(data-key raw-string) attr(data-key) attr(title raw-string, "X")', 'AbCAbCX'])]
    #[TestWith(['attr(title, "X") attr(title raw-string)', 'Orders'])]
    #[TestWith(['attr(|DATA-KEY)', 'AbC'])]
    #[TestWith(['ATTR( /**/ DATA-Key /**/ RAW-STRING , "None" )', 'AbC'])]
    #[TestWith(['attr(id)" "attr(data-key)', 'A1 AbC'])]
    #[TestWith(['"A" "B"', 'AB'])]
    #[TestWith(['"A"content()"B"CONTENT(TeXt)', 'AOrdersBOrders'])]
    #[TestWith(['attr(title, "A; !important, {})")', 'A; !important, {})'])]
    public function testLabelPartsAndMissingAttributes(string $rule, string $expected): void
    {
        $html = '<style>h1 {bookmark-label:'.$rule.'}</style><h1 data-key="AbC" id="A1">Orders</h1>';
        self::assertSame([$expected], self::labels(Pdf::html($html)));
    }

    public function testPresentAttributesKeepTheirLiteralValueAndSpacing(): void
    {
        $html = <<<'HTML'
            <style>h2 {bookmark-label:attr(data-short, content())}</style>
            <h2 data-short="Rates">Shipping rates by region</h2>
            <h2 data-short="">Empty</h2>
            <h2 data-short>Present</h2>
            <h2 data-short="0">Zero</h2>
            <h2 data-short="  &#9;A&nbsp;B&#8203;C &amp; \41 /* literal */ !important  ">Codes</h2>
            <h2 data-short="&lt;Title&gt; &quot;()&quot; /Dest [1]">Literal</h2>
            <h2>Summary</h2>
            HTML;
        self::assertSame(['Rates', '', '', '0', '   A BC & \41 /* literal */ !important  ',
            '<Title> "()" /Dest [1]', 'Summary'], self::labels(Pdf::html($html)));
    }

    public function testEachElementUsesItsOwnWinningRuleAndAttributes(): void
    {
        $html = <<<'HTML'
            <style>
              h1, p {bookmark-label:attr(data-short, "Missing")}
              p {bookmark-level:2}
              @media print {p.total {bookmark-label: attr(title) " - " content() !important}}
              @media screen {h1 {bookmark-label: "Screen"}}
            </style>
            <h1 data-short="Orders">Order breakdown</h1>
            <p data-short="A">First order</p>
            <p data-short="B">Second order</p>
            <p class="total" style="bookmark-label:attr(data-short)" title="Month">Total</p>
            <p><span data-short="Child">Details</span></p>
            <p style="bookmark-label:attr(title, 'None')" title="Inline">More</p>
            <p hidden title="Secret">Draft</p>
            <p style="bookmark-level:none">Skipped</p>
            HTML;
        self::assertSame(['Orders', 'A', 'B', 'Month - Total', 'Missing', 'Inline'], self::labels(Pdf::html($html)));
    }

    public function testCombinedLabelsPreserveDestinationsPrintedTextAndSourceCaseAcrossPages(): void
    {
        $paper = new Paper(48, 28, 0);
        $heading = '<h1 data-code="M2" style="text-transform:uppercase">Shipping<span hidden>draft</span>'
            .'<br>costs by re<wbr>gion</h1><h2>End</h2>';
        $css = '<style>h1 {bookmark-label:attr(data-code) " - " content() " (" content(text) ")"}</style>';
        $pdf = Pdf::html($css.$heading, $paper);
        $control = Pdf::html($heading, $paper);
        self::assertCount(6, $pdf->papers);
        self::assertCount(count($control->papers), $pdf->papers);
        self::assertSame(['M2 - Shipping costs by region (Shipping costs by region)', 'End'], self::labels($pdf));
        preg_match_all('~/Dest \[.*?\]~', $control->output(), $expected);
        preg_match_all('~/Dest \[.*?\]~', $pdf->output(), $actual);
        self::assertCount(2, $actual[0]);
        self::assertSame($expected[0], $actual[0]);
        preg_match_all('/^stream\n(.*?)endstream/ms', $control->output(), $streams);
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $printed);
        self::assertSame($streams[1], $printed[1]);

        preg_match_all('~^(\d+) 0 obj\n(.+?)\nendobj~ms', $pdf->output(), $matches);
        $objects = array_combine($matches[1], $matches[2]);
        self::assertSame(1, preg_match('~/Type /Pages /Count 6 /Kids \[([^]]+)\]~', $pdf->output(), $kids));
        self::assertSame(6, preg_match_all('~(\d+) 0 R~', $kids[1], $pages));
        $text = [];
        foreach ($pages[1] as $page) {
            self::assertSame(1, preg_match('~/Contents (\d+) 0 R~', $objects[$page], $stream));
            $content = $objects[$stream[1]];
            self::assertStringContainsString('/MCID ', $content);
            preg_match_all('~<([a-f0-9]+)> Tj~', $content, $runs);
            $text[] = hex2bin(implode('', $runs[1]));
        }
        self::assertSame(['SHIPP', 'ING ', 'COSTS ', 'BY RE', 'GION', 'End'], $text);
        self::assertStringStartsWith("/Dest [{$pages[1][0]} 0 R /XYZ ", $actual[0][0]);
        self::assertStringStartsWith("/Dest [{$pages[1][5]} 0 R /XYZ ", $actual[0][1]);
    }

    public function testLengthLimitAppliesOnceToTheExpandedLabel(): void
    {
        $prefix = str_repeat('x', 65531);
        $css = '<style>h1 {bookmark-label:attr(data-tag) content() content()}</style>';
        $pdf = Pdf::html($css.'<h1 data-tag="'.$prefix.'">AB</h1><h1 data-tag="'.$prefix.'">ABC</h1>');
        self::assertSame([$prefix.'ABAB', $prefix.'A...'], self::labels($pdf));
        $css = '<style>h2 {bookmark-label:'.str_repeat('attr(data-tag) ', 500).'}</style>';
        $pdf = Pdf::html($css.'<h2 data-tag="'.$prefix.'">Short</h2>');
        self::assertSame([$prefix.'x...'], self::labels($pdf));
    }

    #[TestWith(['attr(title) attr(data-missing raw-string)'])]
    #[TestWith(['attr(data-missing raw-string) attr(title)'])]
    public function testMissingRequiredAttributeDiscardsEveryPartBeforeValidation(string $rule): void
    {
        $html = '<style>h1 {bookmark-label:"Earlier"; bookmark-label:'.$rule.'}</style><h1 title="Café">Orders</h1>';
        self::assertSame(['Orders'], self::labels(Pdf::html($html)));
    }

    #[TestWith(['<p title="Café">Orders</p>'])]
    #[TestWith(['<h1 title="Café" style="bookmark-level:none">Orders</h1>'])]
    #[TestWith(['<h1 title="Café"><span hidden>Draft</span></h1>'])]
    #[TestWith(['<h1 title="Café" style="white-space:pre">  &#9;</h1>'])]
    public function testBlocksWithoutBookmarksSkipAttributeValidation(string $block): void
    {
        $html = '<style>h1, p {bookmark-label:attr(title)}</style>'.$block.'<h2>End</h2>';
        self::assertSame(['End'], self::labels(Pdf::html($html)));
    }

    public function testEmptyRequiredAttributeKeepsTheRestOfTheLabel(): void
    {
        $html = '<style>h1 {bookmark-label:"A" attr(title raw-string) "B"}</style><h1 title="">Orders</h1>';
        self::assertSame(['AB'], self::labels(Pdf::html($html)));
    }

    public function testOnlyTheWinningAttributeValueNeedsSupportedCharacters(): void
    {
        $html = '<h1 title="Café">Orders</h1>';
        $style = '<style>h1 {bookmark-label:attr(title);bookmark-label:content()}</style>';
        self::assertSame(['Orders'], self::labels(Pdf::html($style.$html)));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('bookmark labels');
        Pdf::html('<style>h1 {bookmark-label:attr(title)}</style>'.$html);
    }

    #[TestWith(['attr()'])]
    #[TestWith(['attr(1code)'])]
    #[TestWith(['attr(title, invalid)'])]
    #[TestWith(['attr(title raw-string, )'])]
    #[TestWith(['attr(title,"a","b")'])]
    #[TestWith(['attr("title")'])]
    #[TestWith(['attr(title type(<color>))'])]
    #[TestWith(['attr(ns|title)'])]
    #[TestWith(['attr(data-title.key)'])]
    #[TestWith(['attr (title)'])]
    #[TestWith(['attr(data-title) url("x")'])]
    #[TestWith(['attr(title, content(before))'])]
    public function testUnsupportedSyntaxFailsEvenInInactiveMedia(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">h1 {bookmark-label:'.$value.'}</style>X');
    }
}
