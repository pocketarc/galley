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

    public function testHtmlAttributeNamesIgnoreAsciiCaseInGeneratedText(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-content/attr-case-sensitivity-';
        $html = file_get_contents($path.'001.html');
        $reference = file_get_contents($path.'ref-001.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(1, preg_match('~<style[^>]*>(.*?)</style>~s', $html, $css));
        self::assertSame(1, preg_match('~<div [^>]*></div>~', $html, $body));
        self::assertSame(1, preg_match('~<div>[^<]*</div>~', $reference, $expected));
        $input = '<style>'.$css[1].'</style>'.$body[0];
        $input = preg_replace('/\b(foo|bar|baz)\b/i', 'data-$1', $input, count: $count);
        self::assertSame(12, $count);
        self::assertIsString($input);
        $pdf = Pdf::html($expected[0])->output();
        self::assertSame($pdf, Pdf::html($input)->output());
        $escaped = str_replace('attr(data-', 'attr(\44 ATA-', $input);
        self::assertSame($pdf, Pdf::html($escaped)->output());
    }

    #[TestWith(['attr(data-order\.id)', 'A17'])]
    #[TestWith(['attr(data-order\2e id)', 'A17'])]
    #[TestWith(['attr(|DATA-ORDER\.ID raw-string)', 'A17'])]
    #[TestWith(['attr(data-地域, "Missing")', 'West'])]
    #[TestWith(['attr(data-\5730\57df)', 'West'])]
    #[TestWith(['attr(data-missing\,x, attr(data-order\.id))', 'A17'])]
    #[TestWith(['attr(data-x\)y, "Missing")', '\41'])]
    #[TestWith(['attr(data-\1f4e6, "Missing")', 'Missing'])]
    public function testEscapedAttributeNamesReadLiteralValues(string $value, string $expected): void
    {
        $html = '<style>h1 {bookmark-label:'.$value.'}</style>'
            .'<h1 data-order.id="A17" data-地域="West" data-x)y="\41">Orders</h1>';
        self::assertSame([$expected], self::labels(Pdf::html($html)));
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
            $generated = '<style>div::after {content:'.$value.'}</style><div'.$tag[1].'>Value: </div>';
            $generated = str_replace(['does-exist', 'does-not-exist'], ['data-value', 'data-absent'], $generated);
            self::assertSame(Pdf::html('<div>Value: '.$label[1].'</div>')->output(), Pdf::html($generated)->output(), $id);
            $nested = str_replace('content:attr(', 'content:attr(data-other, attr(', $generated);
            $nested = str_replace(')}</style>', '))}</style>', $nested);
            self::assertSame(Pdf::html($generated)->output(), Pdf::html($nested)->output(), $id);
        }
    }

    #[TestWith(['attr(data-short, attr(title, content()))', 'Returns'])]
    #[TestWith(['attr(data-empty, attr(title, content()))', ''])]
    #[TestWith(['attr(data-zero, attr(title, content()))', '0'])]
    #[TestWith(['attr(data-a, attr(data-b, content(text)))', 'Orders'])]
    #[TestWith(['attr(data-a, attr(data-b, "X" "Y") "-" attr(title))', 'XY-Returns'])]
    #[TestWith(['attr(data-a, attr(title, "A")"/"attr(data-b, "B"))"!"', 'Returns/B!'])]
    #[TestWith(['"[" attr(data-a, ATTR( |TITLE RAW-STRING , "A" )) "]"', '[Returns]'])]
    #[TestWith(['attr(data-a, attr(data-a, "Same"))', 'Same'])]
    #[TestWith(['attr(title, attr(data-a raw-string))', 'Returns'])]
    #[TestWith(['attr(data-empty, attr(data-a raw-string)) "X"', 'X'])]
    #[TestWith(['"X" attr(data-a, attr(data-b raw-string))', 'Orders'])]
    #[TestWith(['attr(data-a, "(" attr(data-b, ",)") ")")', '(,))'])]
    public function testNestedFallbacksChooseTheFirstPresentAttribute(string $expression, string $expected): void
    {
        $html = '<style>h2 {bookmark-label:'.$expression.'}</style>'
            .'<h2 title="Returns" data-empty="" data-zero="0">Orders</h2>';
        self::assertSame([$expected], self::labels(Pdf::html($html)));
    }

    public function testHeadersAndBookmarksShareTheSelectedFallback(): void
    {
        $path = __DIR__.'/../proof/fixtures/attribute-fallbacks-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        self::assertSame(['Orders', 'Returns', 'Standard shipping'], self::labels($pdf));
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    public function testFallbacksKeepTheCounterValueFromTheHeading(): void
    {
        $html = <<<'HTML'
            <style>
              body { counter-reset: Part 2 }
              h2 {
                counter-increment: Part;
                bookmark-label: attr(data-short, attr(title, counter(Part, upper-roman) " " content() "/" counter(page)));
                string-set: Section attr(data-short, counters(Part, ".") " " content()), Code attr(data-key, "A");
              }
              h2::before { counter-increment: Part; content: counter(Part) ". " }
              @page { @top-left { content: string(Section) " " string(Code) } }
            </style>
            <h2>Orders</h2>
            HTML;
        $pdf = Pdf::html($html);
        self::assertSame(['III Orders/1'], self::labels($pdf));
        self::assertStringContainsString('<'.bin2hex('3 Orders A').'> Tj', $pdf->output());
    }

    public function testDeeplyNestedFallbacksUseTheInnermostValue(): void
    {
        $expression = str_repeat('attr(data-a, ', 5000).'"A"'.str_repeat(')', 5000);
        $html = '<style>h2 {bookmark-label:'.$expression.' "!"}</style><h2>Orders</h2><h2 data-a="B">Returns</h2>';
        self::assertSame(['A!', 'B!'], self::labels(Pdf::html($html)));
    }

    public function testUnusedAttributeValuesDoNotChangeTheEncoding(): void
    {
        $css = '<style>h2 {bookmark-label:attr(data-short, attr(title))}</style>';
        $heading = '<h2 title="Cafē" data-short="Orders">Other</h2>';
        self::assertSame(['Orders'], self::labels(Pdf::html($css.$heading)));
        self::assertSame([hex2bin('feff0043006100660113')], self::labels(Pdf::html($css.'<h2 title="Cafē">Orders</h2>')));
    }

    #[TestWith(['attr(title)', ''])]
    #[TestWith(['attr(title, "Untitled")', 'Untitled'])]
    #[TestWith(['attr(title, content())', 'Orders'])]
    #[TestWith(['"A" attr(title raw-string) "B"', 'Orders'])]
    #[TestWith(['"A" attr(title) "B"', 'AB'])]
    #[TestWith(['"A" attr(title raw-string, "B") "C"', 'ABC'])]
    #[TestWith(['"[" attr(title raw-string, content(text)) "]"', '[Orders]'])]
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

    #[TestWith(['normal', ' A&nbsp; B '])]
    #[TestWith(['normal', '&nbsp;A<span>  </span>B&nbsp;'])]
    #[TestWith(['normal', 'A<span style="white-space:pre">    B </span>C'])]
    #[TestWith(['pre', "  A  \n  B\tC "])]
    #[TestWith(['pre-line', "  A \n\n  B <br>  C "])]
    #[TestWith(['pre-wrap', ' A<span>  </span>B '])]
    #[TestWith(['break-spaces', '  A<span>  </span>B  '])]
    public function testGeneratedTextLeavesBookmarkSpacingIntact(string $mode, string $content): void
    {
        $html = '<section style="white-space:'.$mode.'"><h2>'.$content.'</h2></section>';
        $css = '<style>h2::before {content:"1. "} span::after {content:"!"}</style>';
        $labels = self::labels(Pdf::html($html));
        self::assertCount(1, $labels);
        self::assertSame($labels, self::labels(Pdf::html($css.$html)));
    }

    public function testGeneratedTextInBookmarks(): void
    {
        $html = <<<'HTML'
            <style>
              h2::before {content:attr(data-id) ". "}
              span::before {content:"X"}
              h2::after {content:"  Total   amount  "}
              p {bookmark-level:2}
              .custom {bookmark-label:content(first-letter) "/" attr(title,content(before)) " " content() " " content(AFTER)}
              .invalid {bookmark-label:attr(title raw-string)}
              .absent {bookmark-label:"[" content(before) content(after) "]"}
            </style>
            <h2 data-id="1">Or<span>ders</span></h2>
            <h2 class="custom" data-id="2">Mixed<span hidden>Draft</span><br>Case</h2>
            <h2 class="invalid" data-id="3">Returns</h2>
            <p>Para<span>graph</span></p>
            <p class="absent">Empty</p>
            HTML;
        self::assertSame(['Orders', '2./2. Mixed Case Total amount', 'Returns', 'Paragraph', '[]'],
            self::labels(Pdf::html($html)));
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
        self::assertGreaterThan(2, count($pdf->papers));
        self::assertCount(count($control->papers), $pdf->papers);
        self::assertSame(['M2 - Shipping costs by region (Shipping costs by region)', 'End'], self::labels($pdf));
        preg_match_all('~/Dest \[.*?\]~', $control->output(), $expected);
        preg_match_all('~/Dest \[.*?\]~', $pdf->output(), $actual);
        self::assertCount(2, $actual[0]);
        self::assertSame($expected[0], $actual[0]);
        preg_match_all('/^stream\n(.*?)endstream/ms', $control->output(), $streams);
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $printed);
        self::assertCount(6, $pdf->papers);
        self::assertCount(6, array_filter($printed[1], static fn (string $stream) => str_contains($stream, '/MCID ')));
        self::assertSame($streams[1], $printed[1]);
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

    #[TestWith(['"東京"', '東京'])]
    #[TestWith(['"\6771\4eac"', '東京'])]
    #[TestWith(['"\2027"', '‧'])]
    #[TestWith(['attr(data-label)', '注文'])]
    #[TestWith(['attr(data-missing, "文書")', '文書'])]
    #[TestWith(['attr(data-missing, attr(data-label))', '注文'])]
    #[TestWith(['attr(title)', '₩'])]
    #[TestWith(['var(--short)', '🌱'])]
    #[TestWith(['"A\a0 B\200b \ad \1f331"', 'A B🌱'])]
    #[TestWith(['counter(page, symbols(cyclic "🌱"))', '🌱'])]
    #[TestWith(['"किताब"', 'किताब'])]
    public function testBookmarksAcceptUnicodeFromCssAndHtml(string $label, string $expected): void
    {
        $html = '<style>h2{--short:"🌱";bookmark-label:'.$label.'}</style>'
            .'<h2 data-label="&#x6ce8;文" title="₩">Orders</h2>';
        self::assertSame(["\xfe\xff".mb_convert_encoding($expected, 'UTF-16BE', 'UTF-8')], self::labels(Pdf::html($html)));
    }

    #[TestWith([45, 0])]
    #[TestWith([46, 0])]
    #[TestWith([60, 0])]
    #[TestWith([61, 0])]
    #[TestWith([1, 59])]
    #[TestWith([1, 60])]
    public function testPageCounterSymbolsUseTheFullUnicodeLimit(int $emoji, int $letters): void
    {
        $symbol = str_repeat('🌱', $emoji).str_repeat('東', $letters);
        $html = '<style>h2{bookmark-label:counter(page,symbols(cyclic "'.$symbol.'"))}</style><h2>Orders</h2>';
        $expected = $emoji + $letters > 60 ? '1' : "\xfe\xff".mb_convert_encoding($symbol, 'UTF-16BE', 'UTF-8');
        self::assertSame([$expected], self::labels(Pdf::html($html)));
    }

    #[TestWith(['🌱', 60, true])]
    #[TestWith(['🌱', 61, false])]
    #[TestWith(['🌱東', 30, true])]
    #[TestWith(['🌱東', 31, false])]
    #[TestWith(['🇯🇵', 30, true])]
    #[TestWith(['🇯🇵', 31, false])]
    public function testRepeatedSymbolsFallBackAfterSixtyCodePoints(string $symbol, int $count, bool $fits): void
    {
        $html = '<style>h2{counter-reset:n '.$count.';bookmark-label:counter(n,symbols("'.$symbol.'"))}</style>'
            .'<h2>Orders</h2>';
        $expected = $fits ? "\xfe\xff".mb_convert_encoding(str_repeat($symbol, $count), 'UTF-16BE', 'UTF-8') : strval($count);
        self::assertSame([$expected], self::labels(Pdf::html($html)));
    }

    public function testTheWholeLabelUsesOneEncoding(): void
    {
        $css = '<style>h1 {text-transform:uppercase; bookmark-label:content(first-letter) " / " content() " " attr(title) " €"}</style>';
        $pdf = Pdf::html($css.'<h1 title="東京🌱">Straße</h1>');
        self::assertSame(["\xfe\xff".mb_convert_encoding('S / Straße 東京🌱 €', 'UTF-16BE', 'UTF-8')], self::labels($pdf));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheLabelKeepsItsDestinationAndPrintedHeading(bool $compress): void
    {
        $html = '<style>@page{size:160px 48px;margin:0}</style><h1>First</h1>'
            .'<h2 data-label="注文">Orders<br>by region<br>and date</h2>';
        $control = Pdf::html($html, compress: $compress);
        $pdf = Pdf::html('<style>h2{bookmark-label:attr(data-label)}</style>'.$html, compress: $compress);
        self::assertGreaterThan(1, count($pdf->papers));
        self::assertSame(['First', hex2bin('feff6ce86587')], self::labels($pdf));
        foreach (['~/Dest \[.*?\]~', '~^stream\n(.*?)endstream~ms', '~^<< /Type /StructElem .*~m'] as $pattern) {
            preg_match_all($pattern, $control->output(), $before);
            preg_match_all($pattern, $pdf->output(), $after);
            self::assertNotEmpty($before[0]);
            self::assertSame($before[0], $after[0]);
        }
    }

    public function testBookmarkLabelsCombineUnicodeWithPageNumbers(): void
    {
        $html = '<style>html,body,h2{counter-reset:n 1}h2{break-before:page;'
            .'bookmark-label:counters(n,"章") " " counter(page) "/" counter(pages)}</style><p>A</p><h2>B</h2>';
        self::assertSame(["\xfe\xff".mb_convert_encoding('1章1章1 2/2', 'UTF-16BE', 'UTF-8')], self::labels(Pdf::html($html)));
    }

    public function testUnicodeBookmarkDestinationsWhenTheFifthSheetIsTooShort(): void
    {
        $css = '@page:nth(4) {height:60px} h1 {break-inside:avoid} h2 {height:40px}';
        $body = 'A<br>B<br>C<br>D<br>E<h1 title="東京">X<br>Y</h1><h2 title="🌱">Z</h2>';
        self::assertBookmarkDestinations($css, $body, 5, [
            [4, '45.00', '東京 X Y 8/5'],
            [5, '30.00', '🌱 Z 9/5'],
        ]);
        self::assertBookmarkDestinations($css.'@page:nth(5) {height:20px}', $body, 4, [
            [3, '15.00', '東京 X Y 7/4'],
            [4, '30.00', '🌱 Z 8/4'],
        ]);
    }

    public function testUnicodeBookmarkPositionsWithAnEarlierPageBreakAndAMarginOnTheThirdSheet(): void
    {
        $css = '@page:left {height:60px} @page:nth(3) {height:20px; margin-top:20px}'
            .'@page:nth(4) {height:80px} h1 {break-after:auto} h2 {height:60px}';
        $body = 'A<br>H<br>B<br>C<h1 title="東京">D</h1><h2 title="🌱">X</h2>';
        self::assertBookmarkDestinations($css, $body, 4, [
            [3, '15.00', '東京 D 7/4'],
            [4, '60.00', '🌱 X 8/4'],
        ]);
    }

    public function testUnicodeBookmarkPageCountsWithABlankSheetBeforeANamedSection(): void
    {
        $css = '@page:nth(4) {height:60px} h1 {page:Notes; break-before:right} h2 {page:Notes; break-inside:avoid}';
        $body = 'A<h1 title="東京">X<br>Y</h1><h2 title="🌱">Z</h2>';
        self::assertBookmarkDestinations($css, $body, 4, [
            [3, '30.00', '東京 X Y 7/4'],
            [4, '45.00', '🌱 Z 8/4'],
        ]);
    }

    private static function assertBookmarkDestinations(string $css, string $body, int $pages, array $expected): void
    {
        $rules = '@page {size:40px 40px; margin:0} @page:nth(3) {counter-set:page 7}'
            .'h1, h2 {font:16px/20px Courier; bookmark-label:attr(title) " " content() " " counter(page) "/" counter(pages)}';
        foreach ([false, true] as $compress) {
            $pdf = Pdf::html('<style>'.$rules.$css.'</style>'.$body, compress: $compress);
            preg_match_all('~(\d+) 0 obj\n<< /Type /Page /Parent ~', $pdf->output(), $ids);
            preg_match_all('~/Dest \[(.*?)\]~', $pdf->output(), $destinations);
            $labels = self::labels($pdf);
            self::assertCount($pages, $ids[1]);
            self::assertCount(count($expected), $labels);
            self::assertCount(count($expected), $destinations[1]);
            foreach ($expected as $index => [$sheet, $top, $label]) {
                self::assertSame("\xfe\xff".mb_convert_encoding($label, 'UTF-16BE', 'UTF-8'), $labels[$index]);
                self::assertSame($ids[1][$sheet - 1].' 0 R /XYZ 0 '.$top.' null', $destinations[1][$index]);
            }
        }
    }

    public function testAUnicodeLabelCanReferToAnotherHeading(): void
    {
        $html = '<style>h1{bookmark-label:"注文 " target-text("#東京")}</style><h1>See</h1><h2 id="東京">Café</h2>';
        self::assertSame([hex2bin('feff6ce86587002000430061006600e9'), "Caf\xe9"], self::labels(Pdf::html($html)));
    }

    #[TestWith(['東', 32766])]
    #[TestWith(['🌱', 16383])]
    public function testUnicodeLabelsCanFillTheLastCodeUnit(string $character, int $count): void
    {
        $label = str_repeat($character, $count);
        $html = '<style>h2{bookmark-label:attr(title)}</style><h2 title="'.$label.'">Orders</h2>';
        [$bytes] = self::labels(Pdf::html($html));
        self::assertSame(65534, strlen($bytes));
        self::assertSame("\xfe\xff".mb_convert_encoding($label, 'UTF-16BE', 'UTF-8'), $bytes);
    }

    #[TestWith(['東', 32766, 32763])]
    #[TestWith(['🌱', 16383, 16381])]
    public function testLongLabelsEndAfterACompleteCharacter(string $character, int $count, int $kept): void
    {
        $css = '<style>h2{bookmark-label:attr(title) content()}</style>';
        $pdf = Pdf::html($css.'<h2 title="'.str_repeat($character, $count).'">A</h2>');
        $expected = str_repeat($character, $kept).'...';
        self::assertSame(["\xfe\xff".mb_convert_encoding($expected, 'UTF-16BE', 'UTF-8')], self::labels($pdf));
    }

    #[TestWith([65534])]
    #[TestWith([65535])]
    #[TestWith([65536])]
    public function testEscapedCharactersMatchLiteralText(int $count): void
    {
        $prefix = str_repeat('€', $count);
        $body = '<h2 data-a="'.$prefix.'" title="'.$prefix.'東">A</h2>';
        $one = Pdf::html('<style>h2{bookmark-label:attr(title)}</style>'.$body);
        $two = Pdf::html('<style>h2{bookmark-label:attr(data-a) "\6771"}</style>'.$body);
        self::assertSame($one->output(), $two->output());
        $expected = $count < 65535
            ? "\xfe\xff".str_repeat("\x20\xac", 32763)."\x00.\x00.\x00."
            : str_repeat("\xa0", 65532).'...';
        self::assertSame([$expected], self::labels($one));
    }

    public function testLongLabelsStopExpandingAtThePdfLimit(): void
    {
        $css = '<style>h2{bookmark-label:'.str_repeat('attr(title) ', 500).'}</style>';
        $pdf = Pdf::html($css.'<h2 title="'.str_repeat('文', 20000).'">A</h2>');
        self::assertSame(["\xfe\xff".str_repeat("\x65\x87", 32763)."\x00.\x00.\x00."], self::labels($pdf));
    }

    public function testHeadingTextKeepsItsOriginalBytes(): void
    {
        $html = '<h1 title="Cafē">Orders</h1>';
        $style = '<style>h1 {bookmark-label:attr(title);bookmark-label:content()}</style>';
        self::assertSame(['Orders'], self::labels(Pdf::html($style.$html)));
        $active = '<style>h1 {bookmark-label:attr(title)}</style>';
        self::assertSame([hex2bin('feff0043006100660113')], self::labels(Pdf::html($active.$html)));
    }

    #[TestWith(['string-set-005', '1'])]
    #[TestWith(['string-set-009', '1 of 1'])]
    public function testCounterExpressionsFromUpstreamNamedStrings(string $name, string $expected): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-gcpm/'.$name.'.html');
        self::assertIsString($source);
        self::assertSame(1, preg_match('/string-set:\s+title\s+([^;]+);/', $source, $expression));
        $html = '<style>h1 {bookmark-label:'.$expression[1].'}</style><h1>Chapter</h1>';
        self::assertSame([$expected], self::labels(Pdf::html($html)));
    }

    public function testPageNumbersNeedNoPrintedCounter(): void
    {
        $html = <<<'HTML'
            <style>
              h1 {bookmark-label:content() " / p. " counter(page) " of " counter(pages)}
              h1 + h1 {break-before:page}
            </style>
            <h1>North</h1><h1>South</h1><h1>East</h1>
            HTML;
        $pdf = Pdf::html($html);
        self::assertSame(['North / p. 1 of 3', 'South / p. 2 of 3', 'East / p. 3 of 3'], self::labels($pdf));
        self::assertStringNotContainsString('/PageLabels', $pdf->output());
        self::assertStringNotContainsString('/Pagination', $pdf->output());
    }

    public function testCounterValuesFollowTheDestinationEvenAfterAnEmptyLineAndAcrossSheets(): void
    {
        $html = <<<'HTML'
            <style>
              @page {size:200px 24px; margin:0; counter-increment:Ticket 2}
              @page :first {counter-set:page 9}
              h1 {bookmark-label: content() " / " counter(page) "-" counter(Ticket) " of " counter(pages)}
            </style>
            <h1><br>West<br>Coast</h1><h1>East</h1>
            HTML;
        $pdf = Pdf::html($html);
        self::assertCount(4, $pdf->papers);
        self::assertSame(['West Coast / 10-4 of 4', 'East / 12-8 of 4'], self::labels($pdf));
        preg_match_all('~(\d+) 0 obj\n<< /Type /Page /Parent ~', $pdf->output(), $ids);
        preg_match_all('~/Dest \[(\d+) 0 R~', $pdf->output(), $destinations);
        self::assertSame([$ids[1][1], $ids[1][3]], $destinations[1]);
    }

    public function testNamedStylesAndRestartsLeaveMarginsAndViewerLabelsAlone(): void
    {
        $css = <<<'CSS'
            @page {
              counter-increment: Part;
              @top-left {content:counter(page, lower-roman)}
            }
            @page Appendix {counter-set:page 7 Part 12}
            h2 {page:Appendix}
            p {bookmark-level:3}
            CSS;
        $rules = <<<'CSS'
            h1, h2, p {
              bookmark-label: counter(page, Code) " " counters(Part, ".", upper-alpha) " "
                counter(part) " " attr(data-short,content());
            }
            CSS;
        $body = <<<'HTML'
            <style>@counter-style Code {system: extends decimal; pad: 3 "0"}</style>
            <h1>North</h1><p>Coast</p>
            <h2 data-short="East">Eastern hills</h2>
            <p style='page:Appendix;bookmark-label:COUNTER(page,Code) " " content(first-letter)'>Valley</p>
            HTML;
        $pdf = Pdf::html('<style>'.$css.$rules.'</style>'.$body);
        $control = Pdf::html('<style>'.$css.'</style>'.$body);
        self::assertSame(['001 A 0 North', '001 A 0 Coast', '007 L 0 East', '007 V'], self::labels($pdf));
        foreach (['/^stream\n(.*?)endstream/ms', '~/PageLabels << /Nums .*?] >>~', '~/Dest \[.*?]~'] as $pattern) {
            preg_match_all($pattern, $control->output(), $expected);
            preg_match_all($pattern, $pdf->output(), $actual);
            self::assertNotEmpty($expected[0]);
            self::assertSame($expected[0], $actual[0]);
        }
    }

    public function testNumbersCanBeConfinedToRunningTitlesAndBookmarks(): void
    {
        $path = __DIR__.'/../proof/fixtures/counter-labels-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(['1 Orders / 1', '1.1 Items / 1', '1.2 Prices / 2'], self::labels($pdf));
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    public function testLabelCapturesTheElementValueBeforeItsPrefixAndChildren(): void
    {
        $html = <<<'HTML'
            <style>
              body {counter-reset:n}
              h2 {counter-increment:n; bookmark-label:counter(n) "/" content(before) " " content()}
              h2::before {counter-increment:n; content:counter(n)}
              span {counter-set:n 8}
            </style>
            <h2><span>First</span></h2><h2>Next</h2>
            HTML;
        self::assertSame(['1/2 First', '9/10 Next'], self::labels(Pdf::html($html)));
    }

    public function testBookmarkUsesThePageValueOutsideTheElementScope(): void
    {
        $html = <<<'HTML'
            <style>
              @page {counter-increment:Seq 9}
              h2 {bookmark-label:counter(Seq) "/" counter(seq) " " content()}
              section h2 {counter-increment:Seq; counter-set:seq 4}
            </style>
            <h2>A</h2><section><h2>B</h2><h2>C</h2></section><h2>D</h2>
            HTML;
        self::assertSame(['9/0 A', '1/4 B', '2/4 C', '9/0 D'], self::labels(Pdf::html($html)));
    }

    public function testNestedLabelsRespectTheBookmarkLimitAndNormalizeEachSeparator(): void
    {
        $css = '<style>html, body, h1 {counter-reset:n 1}'
            .'h1 {bookmark-label:counters(n,"\\a0 \\200b '.str_repeat('x', 40000).'")}</style>';
        $pdf = Pdf::html($css.'<h1>Title</h1>');
        $expected = '1 '.str_repeat('x', 40000).'1 '.str_repeat('x', 25528).'...';
        self::assertSame([$expected], self::labels($pdf));
    }

    public function testCounterSymbolsUseBookmarkWhitespaceAndTheCombinedLengthLimit(): void
    {
        $html = <<<'HTML'
            <style>
              h1 {bookmark-label:counter(page, symbols(cyclic "\a0 A\200b B\a ")) content()}
              h2 {bookmark-label:attr(data-code) counter(page, upper-roman)}
              @page {counter-set:page 8}
            </style>
            HTML;
        $prefix = str_repeat('x', 65532);
        $pdf = Pdf::html($html.'<h1>Title</h1><h2 data-code="'.$prefix.'">Long</h2>');
        self::assertSame([' AB Title', $prefix.'...'], self::labels($pdf));
    }

    #[TestWith(['counter(page, Missing)'])]
    #[TestWith(['counter(inherit)'])]
    #[TestWith(['counters(page)'])]
    #[TestWith(['counter(page, "A")'])]
    #[TestWith(['counters(page, ".", decimal, decimal)'])]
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
    #[TestWith(['attr(title, content(marker))'])]
    public function testUnsupportedSyntaxFailsEvenInInactiveMedia(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">h1 {bookmark-label:'.$value.'}</style>X');
    }
}
