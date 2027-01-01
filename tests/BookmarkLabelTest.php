<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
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
            $generated = '<style>div::after {content:'.$value.'}</style><div'.$tag[1].'>Value: </div>';
            $generated = str_replace(['does-exist', 'does-not-exist'], ['data-value', 'data-absent'], $generated);
            self::assertSame(Pdf::html('<div>Value: '.$label[1].'</div>')->output(), Pdf::html($generated)->output(), $id);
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

    #[TestWith(['One<span><br></span>Two', 'One Two'])]
    #[TestWith(['One<span>Two</span>Three', 'OneTwoThree'])]
    #[TestWith(['<span>  </span>One', '  One'])]
    #[TestWith(['  <br>One', 'One'])]
    #[TestWith(['One<br>', 'One'])]
    public function testGeneratedLineBreaksLeaveTheOriginalBookmarkIntact(string $body, string $expected): void
    {
        $html = '<style>h2 {white-space:pre} h2::before {content:"#"} h2::after {content:"!"}'
            .'span::before, span::after {content:"\a "}</style><h2>'.$body.'</h2>';
        self::assertSame([$expected], self::labels(Pdf::html($html)));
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

    #[TestWith(['h1 {bookmark-label:counter(page)} h1 {bookmark-label:content()}', ['West']])]
    #[TestWith(['p {bookmark-label:counter(page)}', ['West']])]
    #[TestWith(['h1 {bookmark-level:none;bookmark-label:counter(page)}', []])]
    #[TestWith(['h1 {display:none;bookmark-label:counter(page)}', []])]
    #[TestWith(['h1 {bookmark-label:counter(page) "/" counter(pages) "-" counter(Part)}', ['1/1-0']])]
    public function testBookmarkLabelsAloneNeverDeferPageRendering(string $css, array $expected): void
    {
        $html = '<style>'.$css.'</style><h1>West</h1><p>End</p>';
        self::assertFalse(Flow::read($html, new Paper())->needsPageNumbers());
        self::assertSame($expected, self::labels(Pdf::html($html)));
    }

    #[TestWith(['&nbsp;', ''])]
    #[TestWith(['  ', 'white-space:pre'])]
    #[TestWith(['&#9;', 'white-space:pre'])]
    public function testBookmarkCountersSkipLeadingWhitespaceOnlySheets(string $prefix, string $style): void
    {
        $css = '@page {size:200px 24px; margin:0} h1 {bookmark-label:content(first-letter) counter(page);'.$style.'}';
        $pdf = Pdf::html('<style>'.$css.'</style><h1>'.$prefix.'<br>West</h1>');
        self::assertCount(2, $pdf->papers);
        self::assertSame(['2'], self::labels($pdf));
        self::assertSame(2, preg_match_all('~(\d+) 0 obj\n<< /Type /Page /Parent ~', $pdf->output(), $pages));
        self::assertStringContainsString('/Dest ['.$pages[1][1].' 0 R /XYZ ', $pdf->output());
    }

    public function testOnlyVisibleBookmarksCaptureCountersAndReadTheirAttributes(): void
    {
        $html = <<<'HTML'
            <style>
              @page {size:200px 24px; margin:0; counter-increment:Part 3}
              h1 {bookmark-label:counter(Part) attr(title) "/" counter(page)}
            </style>
            <h1 title="Café">&nbsp;</h1><h1>&nbsp;<br>West</h1>
            <h1 style="bookmark-label:counter(page) attr(missing raw-string)">End</h1>
            HTML;
        self::assertSame(['9/3', 'End'], self::labels(Pdf::html($html)));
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
              h1 {bookmark-label:counter(page, symbols(cyclic "\a0 A\200b B  C\a ")) content()}
              h2 {bookmark-label:attr(data-code) counter(page, upper-roman)}
              @page {counter-set:page 8}
            </style>
            HTML;
        $prefix = str_repeat('x', 65532);
        $pdf = Pdf::html($html.'<h1>Title</h1><h2 data-code="'.$prefix.'">Long</h2>');
        self::assertSame([' AB  C Title', $prefix.'...'], self::labels($pdf));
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
