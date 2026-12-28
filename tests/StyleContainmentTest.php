<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Pdf;

final class StyleContainmentTest extends PaginationTestCase
{
    private const string NUMBERS = 'body{counter-reset:n}p{counter-increment:n}p::before{content:counters(n,".")}';

    public function testContainedNumbersMatchThePlainTextReference(): void
    {
        $path = __DIR__.'/../proof/fixtures/style-containment-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $this->assertPdfPages('', $html, ['1 Orders1.1 Fees1.2 Tax2 Total']);
        self::assertSame($this->lines($this->pages($reference, '', '')), $this->lines($this->pages($html, '', '')));
    }

    public function testOnlyCounterChangesCreateANestedLevel(): void
    {
        $css = self::NUMBERS.'aside{contain:style}aside::before,aside::after{content:counters(n,".")}'
            .'p.set{counter-increment:none;counter-set:n 8}';
        $body = '<p>A</p><aside><p class=set>B</p><p>C</p></aside><p>D</p>';
        $this->assertPdfPages($css, $body, ['1A11.8B1.9C1.92D']);
    }

    public function testContainmentStartsInsideTheElement(): void
    {
        $css = 'body{counter-reset:n}div{counter-increment:n}div::before{content:counters(n,".")}';
        $body = '<div><div style="contain:style"><div></div><div></div></div><div><div></div><div></div></div></div>';
        $this->assertPdfPages($css, $body, ['122.12.2345']);
    }

    #[TestWith(['before', 'open-quote', 'A1Z'])]
    #[TestWith(['after', 'close-quote', 'AZZ'])]
    #[TestWith(['before', 'no-open-quote', 'AZ'])]
    #[TestWith(['after', 'no-close-quote', 'AZ'])]
    public function testQuoteDepthReturnsToItsOriginalValue(string $side, string $operation, string $expected): void
    {
        $css = 'div{quotes:"A" "Z" "1" "9"}div::before{content:open-quote}div::after{content:close-quote}'
            .'span{contain:style}span::'.$side.'{content:'.$operation.'}';
        $this->assertPdfPages($css, '<div><span></span></div>', [$expected]);
    }

    public function testInnerQuotesStartAtTheSurroundingDepth(): void
    {
        $css = 'body{quotes:"[" "]" "(" ")" "{" "}"}span{contain:style}span::before{content:open-quote}';
        $this->assertPdfPages($css, '<q>A<span>B<span>C</span></span>D</q><q>X</q>', ['[A(B{CD][X]']);
    }

    public function testGeneratedTextUsesTheInnerScope(): void
    {
        $css = self::NUMBERS.'aside{contain:style}aside::before{counter-increment:n 4;content:counters(n,".")}'
            .'aside::after{counter-set:n 6;content:counters(n,".")}';
        $this->assertPdfPages($css, '<p>A</p><aside><p>B</p></aside><p>C</p>', ['1A1.41.5B1.62C']);
    }

    public function testContainedStepsDoNotChangeTheReversedStart(): void
    {
        $css = 'body{counter-reset:reversed(n)}p{counter-increment:n -1}p::before{content:counters(n,".")}'
            .'aside{contain:style}aside p{counter-set:n 9}';
        $body = '<p>A</p><aside><p>B</p></aside><p>C</p>';
        $this->assertPdfPages($css, $body, ['2A2.9B1C']);
        $this->assertPdfPages($css.'aside p{counter-set:none}', $body, ['2A2.-1B1C']);
        $this->assertPdfPages($css.'aside::before{content:"";counter-reset:reversed(n)}aside p{counter-set:none}',
            $body, ['2A2.1B1C']);
    }

    public function testListMarkersUseTheLocalCounter(): void
    {
        $body = '<ol><li>A</li><li>B<div>X</div><div>Y</div></li><li>C</li></ol>';
        $css = 'li{contain:style}div{display:list-item;list-style:decimal inside}';
        $this->assertPdfPages($css, $body, ['1.A2.B1.X2.Y3.C']);
        $this->assertPdfPages($css, str_replace('<ol>', '<ol reversed>', $body), ['3.A2.B1.X2.Y1.C']);
    }

    #[TestWith(['aside{contain:style}', '1A1.1B1.2C2D'])]
    #[TestWith(['aside{--v:StYlE;contain:var(--v)}', '1A1.1B1.2C2D'])]
    #[TestWith(['aside{contain:style!important;contain:none}', '1A1.1B1.2C2D'])]
    #[TestWith(['aside{contain:style;contain:initial}', '1A2B3C4D'])]
    #[TestWith(['aside{contain:style;contain:unset}', '1A2B3C4D'])]
    #[TestWith(['aside{contain:style;contain:revert}', '1A2B3C4D'])]
    #[TestWith(['aside{contain:style;contain:var(--missing)}', '1A2B3C4D'])]
    #[TestWith(['@layer a{aside{contain:style}}@layer b{aside{contain:none;contain:revert-layer}}', '1A1.1B1.2C2D'])]
    #[TestWith(['@supports (contain:style){aside{contain:style}}', '1A1.1B1.2C2D'])]
    #[TestWith(['section{contain:style}aside{contain:inherit}', '0.1A0.1.1B0.1.2C0.2D'])]
    #[TestWith(['section{contain:style}', '0.1A0.2B0.3C0.4D'])]
    public function testContainmentFollowsTheCascade(string $css, string $expected): void
    {
        $body = '<section><p>A</p><aside><p>B</p><p>C</p></aside><p>D</p></section>';
        $this->assertPdfPages(self::NUMBERS.$css, $body, [$expected]);
    }

    public function testCounterScopesSurvivePageBreaks(): void
    {
        $css = self::NUMBERS.'@page{size:180px 40px;margin:0}aside{contain:style}';
        $body = '<p>A</p><aside><p>B</p><p>C</p></aside><p>D</p>';
        $this->assertPdfPages($css, $body, ['1A1.1B', '1.2C2D']);
    }

    public function testBookmarksUseTheLocalNumber(): void
    {
        $css = 'body{counter-reset:n}h2{counter-increment:n;bookmark-label:counters(n,".") " " content()}aside{contain:style}';
        $body = '<h2>A</h2><aside><h2>B</h2><h2>C</h2></aside><h2>D</h2>';
        $pdf = Pdf::html('<style>'.$css.'</style>'.$body)->output();
        foreach (['1 A', '1.1 B', '1.2 C', '2 D'] as $title) {
            self::assertStringContainsString('/Title <'.bin2hex($title).'>', $pdf);
        }
    }

    public function testForwardReferencesUseTheTargetsCounter(): void
    {
        $css = self::NUMBERS.'aside{contain:style}a::before{content:target-counters(attr(href),n,".")}';
        $body = '<nav><a href="#fees">X</a><a href="#total">Y</a></nav>'
            .'<p>A</p><aside><p id=fees>B</p></aside><p id=total>C</p>';
        $this->assertPdfPages($css, $body, ['1.1X2Y1A1.1B2C']);
    }

    public function testDisclosureContentsCanHaveTheirOwnScope(): void
    {
        $css = self::NUMBERS.'details::details-content{contain:style}summary{counter-increment:n}';
        $body = '<p>A</p><details open><summary>B</summary><p>C</p></details><p>D</p>';
        $this->assertPdfPages($css, $body, ['1AB2.1C3D']);
        $this->assertPdfPages($css, str_replace(' open', '', $body), ['1AB3D']);
    }

    #[TestWith(['p{contain:strict}'])]
    #[TestWith(['p{contain:style style}'])]
    #[TestWith(['p{contain:style layout}'])]
    #[TestWith(['p{contain:content}'])]
    #[TestWith(['p::before{contain:style}'])]
    #[TestWith(['@page{contain:style}'])]
    public function testUnsupportedContainmentIsRejected(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>X</p>');
    }
}
