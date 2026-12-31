<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Pdf;

final class ListCounterStyleTest extends PaginationTestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-counter-styles/counter-style-at-rule/';

    private function markers(string $html, string $css = ''): array
    {
        $pages = $this->pages($html, 'ol,ul,menu {padding-left:240px}'.$css, '');
        $labels = [];
        foreach (array_merge(...$pages) as $line) {
            if ($line instanceof TextLine) {
                foreach ($line->markers as $marker) {
                    $labels[] = $marker->text.($marker->spaceAfter ? ' ' : '');
                }
            }
        }

        return $labels;
    }

    #[TestWith(['system-extends', 20])]
    #[TestWith(['descriptor-fallback', 27])]
    #[TestWith(['descriptor-range', 17])]
    public function testUpstreamMarkerStrings(string $file, int $count): void
    {
        $source = file_get_contents(self::WPT.$file.'.html');
        $reference = file_get_contents(self::WPT.$file.'-ref.html');
        self::assertIsString($source);
        self::assertIsString($reference);
        self::assertSame(1, preg_match('~<style.*</ol>~s', $source, $lists));
        preg_match_all('~<div>(.*?)</div>~', $reference, $rows);
        self::assertCount($count, $rows[1]);
        self::assertSame(str_replace('&nbsp;', ' ', $rows[1]), $this->markers($lists[0]));
    }

    public function testUpstreamCyclesKeepOnlyTheAffixesOfTheDirectBase(): void
    {
        $source = file_get_contents(self::WPT.'system-extends-invalid.html');
        $reference = file_get_contents(self::WPT.'system-extends-invalid-ref.html');
        self::assertIsString($source);
        self::assertIsString($reference);
        preg_match_all('/@counter-style [a-e] \{[^}]+\}/', $source, $rules);
        preg_match_all('/<li style="list-style-type: [a-e];">/', $source, $items);
        preg_match_all('~<div>(.*?)</div>~', $reference, $rows);
        self::assertCount(5, $rows[1]);
        self::assertSame(str_replace('&nbsp;', ' ', $rows[1]),
            $this->markers('<ol>'.implode('', $items[0]).'</ol>', implode('', $rules[0])));
    }

    public function testListLabelsAndTheirPositionsAcrossSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/list-counter-styles-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertCount(2, $pages);
        $lines = array_merge(...$pages);
        $markers = array_map(static fn (TextLine $line) => $line->markers[0], $lines);
        self::assertSame(['(A)', '(B)', '(03)', '+', '-', '[ ]'], array_column($markers, 'text'));
        self::assertSame([58, 58, 46, 82, 82, 58], array_column($markers, 'leftPx'));
        self::assertSame(array_fill(0, 6, 106), array_column($lines, 'leftPx'));

        $item = ['LI', 'Lbl', ['LBody', 'P']];
        $list = ['L', $item, $item, $item];
        self::assertSame(['Document', $list, $list], $this->structure(Pdf::html($html)->output(), [6, 6]));
    }

    public function testFallbackOnlySuppliesTheNumber(): void
    {
        $css = '@counter-style Step {system:fixed;symbols:A;prefix:"[";suffix:"] ";fallback:Other}'
            .'@counter-style Other {system:extends decimal;prefix:"(";suffix:")";pad:2 "0"}'
            .'ol {list-style-type:Step} li::before {content:counter(list-item, Step) "/"}'
            .'li::after {content:counters(list-item, ".", Other)}';
        $this->assertPdfPages($css, '<ol><li>X<li>Y</ol>', ['[A]A/X01[02]02/Y02']);
    }

    public function testInheritedSignsAndPaddingStayInsideTheAffixes(): void
    {
        $css = '@counter-style Base {system:extends decimal;negative:"(" ")";pad:4 "0";prefix:L;suffix:R}'
            .'@counter-style Child {system:extends Base;suffix:"!";suffix:""}'
            .'@counter-style Grandchild {system:extends Child;prefix:""} ol {list-style-type:Base}'
            .'li:nth-child(2) {list-style-type:Child} li:last-child {list-style-type:Grandchild}';
        self::assertSame(['L(03)R', 'L(02)', '(01)'], $this->markers('<ol start="-3"><li>X<li>Y<li>Z</ol>', $css));
    }

    public function testLaterDefinitionsPreserveCaseAndRespectMediaAndInlineStyles(): void
    {
        $html = '<style>menu {list-style-type:Side}</style><menu><li>A<li style="list-style-type:side">B</menu>'
            .'<style>@counter-style Side {symbols:Old;prefix:Old}'
            .'@media print {@counter-style Side {symbols:Up}} @counter-style side {symbols:Down;system:cyclic}'
            .'@media screen {@counter-style Side {symbols:Screen}}</style>';
        self::assertSame(['Up. ', 'Down. '], $this->markers($html));
    }

    public function testRedefinedNamesApplyToHtmlTypeHintsAndCss(): void
    {
        $css = '@counter-style UPPER-ROMAN {system:extends decimal;prefix:"No. ";suffix:" "}'
            .'li:last-child {list-style-type:uPPer-RoMan}';
        self::assertSame(['No. 1 ', 'ii. ', 'No. 3 ', 'No. 4 '],
            $this->markers('<ol type=I><li>A<li type=i>B<li type=I>C<li>D</ol>', $css));
    }

    public function testHtmlAndCssAliasesUseTheSameNamedFallback(): void
    {
        $css = '@counter-style lower-alpha {system:fixed;symbols:A;prefix:"[";suffix:"] ";fallback:Other}'
            .'@counter-style Other {system:extends decimal;pad:2 "0";prefix:"(";suffix:") "}'
            .'li::before {content:counter(list-item, lower-latin)}';
        $html = '<ol type="a" start="2"><li>A<li style="list-style-type:lower-latin">B</ol>';
        self::assertSame(['[02] ', '[03] '], $this->markers($html, $css));
        $this->assertPdfPages($css, $html, ['[02]02A[03]03B']);
    }

    public function testEmptyLiteralAndNamedMarkersOmitPdfLabels(): void
    {
        $html = '<style>@counter-style Blank {system:cyclic;symbols:"";prefix:"";suffix:""}'
            .'ol {list-style-type:""} li:last-child {list-style-type:Blank}</style><ol><li>A<li>B</ol>';
        $item = ['LI', ['LBody', 'P']];
        self::assertSame(['Document', ['L', $item, $item]], $this->structure(Pdf::html($html)->output(), [2]));
    }

    #[TestWith(['"ABC"', ['ABC', 'ABC', 'ABC']])]
    #[TestWith(['"  a;!  "', ['  a;!  ', '  a;!  ', '  a;!  ']])]
    #[TestWith(['""', []])]
    #[TestWith(['"0"', ['0', '0', '0']])]
    #[TestWith(['symbols("+" "-")', ['+ ', '- ', '++ ']])]
    #[TestWith(['SyMbOlS(FIXED "A" "B")', ['A ', 'B ', '3 ']])]
    #[TestWith(['symbols(numeric "0" "1")', ['1 ', '10 ', '11 ']])]
    public function testLiteralAndInlineMarkers(string $type, array $expected): void
    {
        self::assertSame($expected, $this->markers('<ul><li>A<li>B<li>C</ul>', 'ul {list-style-type:'.$type.'}'));
    }

    public function testExplicitMarkerContentTakesPrecedenceOverTheListStyle(): void
    {
        $css = '@counter-style Tag {system:extends upper-alpha;prefix:"(";suffix:") "}'
            .'ol {list-style-type:Tag} li::marker {content:counter(list-item,Tag)}'
            .'li+li::marker {content:normal} li:last-child::marker {content:none}';
        self::assertSame(['C', '(B) '], $this->markers('<ol reversed><li>A<li>B<li>C</ol>', $css));
    }

    public function testPageLabelsIgnoreMarkerAffixes(): void
    {
        $css = '@counter-style Front {symbols:X;prefix:F} @counter-style Back {symbols:X;suffix:B}'
            .'@page {@top-left {content:counter(page,Front)} @bottom-left {content:counter(page,Back)}}';
        $bytes = Pdf::html('<style>'.$css.'</style><ol style="list-style-type:Front"><li>One</ol>')->output();
        self::assertStringContainsString('/PageLabels << /Nums [0 << /P <58> >>] >>', $bytes);
    }

    public function testLiteralLimitAppliesOnlyToVisibleMarkers(): void
    {
        $css = 'ol {list-style-type:"'.str_repeat('a', 65536).'"} li:first-child::marker {content:"X"}';
        self::assertSame(['X'], $this->markers('<ol><li>A<li hidden>B</ol>', $css));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('65,535');
        Pdf::html('<style>'.$css.'</style><ol><li>A<li>B</ol>');
    }

    public function testExpansionLimitIncludesBothAffixes(): void
    {
        $css = '@counter-style Long {system:extends decimal;prefix:"'.str_repeat('a', 65534).'";suffix:"!"}'
            .'ol {list-style-type:Long}';
        self::assertSame(['1. '], $this->markers('<ol><li hidden>X<li value=1 style="list-style-type:decimal">Y</ol>', $css));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('65,535');
        Pdf::html('<style>'.$css.'</style><ol><li>X</ol>');
    }

    #[TestWith(['ol {list-style-type:"A" "B"}'])]
    #[TestWith(['ol {list-style-type:symbols(numeric "1")}'])]
    #[TestWith(['ol {list-style-type:symbols(cyclic A B)}'])]
    #[TestWith(['ol {list-style-type:symbols(fixed "A") extra}'])]
    #[TestWith(['ol {list-style-type:"A\a B"}'])]
    #[TestWith(['ol {list-style-type:symbols("\200b")}'])]
    #[TestWith(['@counter-style Tag {symbols:X;suffix:"\a0"} ol {list-style-type:Tag}'])]
    #[TestWith(['@counter-style Tag {symbols:X} ol {list-style-type:tag}'])]
    public function testUnsupportedListTypes(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><ol><li>X</ol>');
    }
}
