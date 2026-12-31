<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class ElementCounterTest extends TestCase
{
    private static function streams(Pdf $pdf): array
    {
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $matches);

        return $matches[1];
    }

    #[TestWith(['001'])]
    #[TestWith(['002'])]
    #[TestWith(['003'])]
    public function testUpstreamCounterScope(string $id): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-lists/counters-scope-'.$id;
        $html = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $paper = new Paper(480, 288, 48);
        $actual = Pdf::html($html, $paper, Font::TimesRoman);
        $expected = Pdf::html($reference, $paper, Font::TimesRoman);
        self::assertNotEmpty(self::streams($expected));
        self::assertSame(self::streams($expected), self::streams($actual));
    }

    public function testNumberedHeadingsBookmarksAndRunningTitles(): void
    {
        $path = __DIR__.'/../proof/fixtures/section-counters-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        preg_match_all('~/Title <([0-9a-f]*)> /Parent ~', $pdf->output(), $labels);
        self::assertSame(['1 Orders', '1.1 Items', '1.2 Prices', '2 Returns', '2.1 Postage'], array_map(hex2bin(...), $labels[1]));
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    public function testReadingTheSamePrefixForHeadersAndBookmarksIncrementsOnlyOnce(): void
    {
        $html = <<<'HTML'
            <style>
              @page {size:280px 120px; margin:32px; @top-center {content:string(chapter)}}
              body {counter-reset:n}
              h2 {string-set:chapter content(before) " " content()}
              h2[data-label] {bookmark-label:content(before) " " content()}
              h2::before {counter-increment:n; content:attr(data-label raw-string) counter(n) " "}
              h2 + h2 {break-before:page}
            </style>
            <h2 data-label="A">Orders</h2><h2>Index</h2><h2 data-label="B">Returns</h2>
            HTML;
        $reference = <<<'HTML'
            <style>
              @page {size:280px 120px; margin:32px; @top-center {content:string(chapter)}}
              h2 {string-set:chapter content()}
              h2 + h2 {break-before:page}
            </style>
            <h2>A1 Orders</h2><h2>Index</h2><h2>B2 Returns</h2>
            HTML;
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    public function testNestedNumbersUseTheNamedFallbackForEachLevel(): void
    {
        $html = <<<'HTML'
            <style>
              body {counter-reset:n 1}
              p {counter-reset:n 4}
              p::before {content:counter(n, Code) "/" counters(n, ".", Code)}
              @counter-style Code {system:fixed; symbols:X; fallback:Letters}
              @counter-style Letters {system:extends upper-alpha}
            </style>
            <p></p>
            HTML;
        self::assertSame(Pdf::html('<p>D/X.D</p>')->output(), Pdf::html($html)->output());
    }

    public function testResetIncrementAndSetUseTheWinningDeclarationsInOrder(): void
    {
        $html = <<<'HTML'
            <style>
              body {counter-reset:n 1 n 3 N -2}
              p {counter-increment:n N 2 n 2}
              #first {counter-set:n 15 n 7;counter-increment:n 100 N}
              p::before {content:counter(n) "/" counter(N) " "}
              p::after {content:"/" counter(n);counter-increment:n}
              @media screen {p {counter-reset:n 20}}
              .stop {counter-increment:none !important}
            </style>
            <p id="first">A</p><p>B</p><p class="stop" style="counter-increment:n 50">C</p>
            HTML;
        self::assertSame(Pdf::html('<p>7/-1 A/8</p><p>11/1 B/12</p><p>12/1 C/13</p>')->output(), Pdf::html($html)->output());
    }

    public function testOnlyGeneratedBoxesAndVisibleElementsChangeTheCounter(): void
    {
        $html = <<<'HTML'
            <style>
              html {counter-reset:n}
              p {counter-increment:n}
              p::before {content:attr(title raw-string);counter-increment:n 10}
              p::after {content:counter(n);counter-increment:n 2}
              .empty::before {content:""}
              .none::before {content:none}
              .skip::before {display:none}
            </style>
            <p hidden>X</p><div style="display:none"><p>Y</p></div>
            <p>A</p><p title="">B</p><p class="none" title="X">C</p>
            <p class="skip" title="X">D</p><p class="empty" hidden style="display:block">E</p>
            HTML;
        $control = '<p>A3</p><p>B16</p><p>C19</p><p>D22</p><p>E35</p>';
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    public function testNestedValuesAndFollowingSiblings(): void
    {
        $html = <<<'HTML'
            <style>
              body {counter-reset:n 5}
              div {counter-reset:n 8}
              section {counter-increment:n}
              p::before {content:counters(n,".",upper-alpha) "/" counter(n)}
            </style>
            <p></p><div><section><p></p></section><p></p></div><p></p>
            <div style="counter-reset:n 1"><p></p></div><p></p>
            HTML;
        $expected = '<p>E/5</p><div><section><p>E.I/9</p></section><p>E.I/9</p></div><p>E.I/9</p>'
            .'<div><p>E.A/1</p></div><p>E.A/1</p>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output());
    }

    public function testUninitializedReferencesAndNamedStylesPreserveCase(): void
    {
        $html = <<<'HTML'
            <style>
              p::before {content:COUNTER(Part, Code) "/" counter(part) " "}
              span {counter-increment:Part}
              p::after {content:" " counter(Part, symbols(cyclic "X" "Y"))}
            </style>
            <p><span>A</span></p><p><span>B</span></p>
            <style>@counter-style Code {system:extends decimal;pad:3 "0"}</style>
            HTML;
        self::assertSame(Pdf::html('<p>000/0 <span>A</span> X</p><p>000/0 <span>B</span> X</p>')->output(),
            Pdf::html($html)->output());
    }

    public function testSetAndIncrementCanStartCountersWithoutAReset(): void
    {
        $css = '<style>p:first-child {counter-set:n 4} p {counter-increment:m} '
            .'@media print {p + p {counter-increment:n -4 m 0 !important}} '
            .'p::before {content:counter(n) "/" counter(m)}</style>';
        self::assertSame(Pdf::html('<p>4/1</p><p>0/1</p>')->output(),
            Pdf::html($css.'<p></p><p style="counter-increment:n"></p>')->output());
    }

    public function testRepeatedSeparatorsCountTowardsTheGeneratedTextLimit(): void
    {
        $css = '<style>body, div, p {counter-reset:n} p::before {content:counters(n,"'
            .str_repeat('.', 32767).'")}</style>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('65,535');
        Pdf::html($css.'<div><p></p></div>');
    }

    public function testCounterBoundsAndRepeatedIncrements(): void
    {
        $css = '<style>body {counter-reset:a 2147483647 b -2147483648}'
            .'p {counter-increment:a 2 a -1 b -2 b 1} p:before {content:counter(a) "/" counter(b)}</style>';
        self::assertSame(Pdf::html('<p>2147483646/-2147483647</p>')->output(), Pdf::html($css.'<p></p>')->output());
    }

    public function testPageCountersRemainIndependentDuringReflow(): void
    {
        $style = <<<'HTML'
            <style>
              @page {size:156px 110px; margin:25px 0; counter-increment:n 10; @top-center {content:counter(n)}}
              @page :first {size:92px 110px}
              p {break-inside:avoid}
            </style>
            HTML;
        $css = '<style>body {counter-reset:n} p {counter-increment:n} p:before {content:counter(n) ". "}</style>';
        $html = $control = '';
        for ($i = 1; $i <= 10; ++$i) {
            $html .= '<p>Two words</p>';
            $control .= '<p>'.$i.'. Two words</p>';
        }
        $pdf = Pdf::html($style.$css.$html);
        self::assertGreaterThan(2, count($pdf->papers));
        self::assertSame(Pdf::html($style.$control)->output(), $pdf->output());
    }

    #[TestWith(['p {counter-set:page}'])]
    #[TestWith(['p {counter-reset:pages 2}'])]
    #[TestWith(['p:after {content:counter(page)}'])]
    #[TestWith(['p:after {content:counters(pages,".")}'])]
    #[TestWith(['p:after {content:counter(thing, Unknown)}'])]
    #[TestWith(['p:before {counter-set:x 2147483648}'])]
    #[TestWith(['p:after {counter-reset:reversed(x)}'])]
    #[TestWith(['p {counter-increment:X none}'])]
    #[TestWith(['p {counter-increment:name+1+2}'])]
    #[TestWith(['p {counter-set:initial}'])]
    #[TestWith(['@page { @top-left {counter-increment:n} }'])]
    public function testUnsupportedDeclarationsFailEvenInInactiveRules(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">'.$css.'</style><p>Text</p>');
    }
}
