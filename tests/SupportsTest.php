<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class SupportsTest extends PaginationTestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-conditional/at-supports-';

    public function testUpstreamFeatureQueriesPrintGreenBoxes(): void
    {
        $tests = glob(self::WPT.'*.html');
        self::assertIsArray($tests);
        $count = 0;
        foreach ($tests as $path) {
            if (str_ends_with($path, '-ref.html') || str_ends_with($path, '-whitespace.html')) {
                continue;
            }
            $html = file_get_contents($path);
            self::assertIsString($html);
            $paper = new Paper(480, str_contains($path, 'at-supports-selector-') ? 960 : 288, 48);
            $pdf = Pdf::html($html, $paper, Font::TimesRoman);
            self::assertCount(1, $pdf->papers, $path);
            self::assertStringContainsString('0.000000 0.501961 0.000000 rg', $pdf->output(), $path);
            self::assertStringNotContainsString('1.000000 0.000000 0.000000 rg', $pdf->output(), $path);
            ++$count;
        }
        self::assertSame(37, $count);
    }

    public function testUpstreamWhitespaceExamples(): void
    {
        $html = file_get_contents(self::WPT.'whitespace.html');
        self::assertIsString($html);
        preg_match_all("/'@supports (.+) \{\}'/", $html, $cases);
        self::assertCount(16, $cases[1]);
        foreach ($cases[1] as $condition) {
            $this->assertQuery($condition, str_contains($condition, 'not'));
        }
    }

    #[TestWith(['(margin: 0)'])]
    #[TestWith(['((display:block) and (color: green !important))'])]
    #[TestWith(['(color:color(srgb 0 1 0))or (color:invalid)'])]
    #[TestWith(['(FONT: bold 16px "Helvetica")'])]
    #[TestWith(['(width: calc(2in + 5px))'])]
    #[TestWith(['(content: attr(title))'])]
    #[TestWith(['(text-decoration: underline double navy)'])]
    #[TestWith(['(break-before:page) AND/**/(NOT/**/(display:grid))'])]
    #[TestWith(['not ((display:grid) or (display:flex))'])]
    #[TestWith(['((display:grid) or (color:navy)) and (padding:1px)'])]
    #[TestWith(['not unknown({ a[()] } ; )'])]
    #[TestWith(['not unknown(a\)b)'])]
    #[TestWith(['not (background:url(a\)b))'])]
    #[TestWith(['not selector(a\(b)'])]
    #[TestWith(['selector( p:has(> strong) )'])]
    #[TestWith(['(SeLeCtOr(a:link::after))'])]
    #[TestWith(['(display:block) and selector(p:is(.a, .b))'])]
    #[TestWith(['selector([title="A;{}()"]) or (foo:bar)'])]
    #[TestWith(['not selector(:where(.a, :unknown))'])]
    #[TestWith(['not (content:"\2603")'])]
    public function testSupportedDeclarationsAndSelectors(string $condition): void
    {
        $this->assertQuery($condition, true);
    }

    #[TestWith(['(display: grid)'])]
    #[TestWith(['(width: 0.5px)'])]
    #[TestWith(['(width: calc(1px/**/+ 1px))'])]
    #[TestWith(['(color: green;)'])]
    #[TestWith(['(color: green; margin: 0)'])]
    #[TestWith(['(color: green !other)'])]
    #[TestWith(['(direction:rtl)'])]
    #[TestWith(['(size:letter)'])]
    #[TestWith(['(background:url("A"))'])]
    #[TestWith(['(content:"\2603")'])]
    #[TestWith(['(content:"☃") and (display:block)'])]
    #[TestWith(['(--x: 2px)'])]
    #[TestWith(['(width: var(--x))'])]
    #[TestWith(['selector(:where(:unknown, .a))'])]
    #[TestWith(['selector(p, span)'])]
    #[TestWith(['selector(:has(:has(p)))'])]
    #[TestWith(['selector()'])]
    #[TestWith(['unknown((color:green))'])]
    #[TestWith(['(selector(p)) and (display:grid)'])]
    public function testUnsupportedFeaturesUseTheFallback(string $condition): void
    {
        $this->assertQuery($condition, false);
    }

    #[TestWith(['(color:green) and (margin:0) or (width:0)'])]
    #[TestWith(['not (display:grid) and (color:green)'])]
    #[TestWith(['(color:green) or not (display:grid)'])]
    #[TestWith(['(color:green) or'])]
    #[TestWith(['(width:1px)or(color:red)'])]
    #[TestWith(['color:green'])]
    #[TestWith(['[color:green]'])]
    #[TestWith(['(color:green))'])]
    #[TestWith(['(color:green) ()'])]
    public function testInvalidConditionsDoNotHideTheNextRule(string $condition): void
    {
        $css = '@supports '.$condition.' { p {display:none} } @supports(margin:0) {p{color:green}}';
        self::assertSame('008000', $this->pages('<p>A</p>', $css)[0][0]->color);
    }

    public function testTheCascadeKeepsTheOriginalRuleOrder(): void
    {
        $css = 'p{color:red} @supports (color:navy){p{color:navy}} p{color:green}';
        self::assertSame('008000', $this->pages('<p>A</p>', $css)[0][0]->color);
        $css .= '@SUPPORTS selector(p){ @supports not (display:flex){p{color:navy !important}} } p{color:red}';
        self::assertSame('000080', $this->pages('<p>A</p>', $css)[0][0]->color);
    }

    public function testNestedGroupsPreservePageSizeRestrictions(): void
    {
        $paper = new Paper(480, 288, 48);
        $rule = '@page{size:4in; margin:10px}';
        foreach (['@media (width:5in){@supports (margin:0){', '@supports (margin:0){@media (width:5in){'] as $open) {
            $pdf = Pdf::html('<style>'.$open.$rule.'}}</style>A', $paper);
            self::assertEquals(new Paper(480, 288, 10), $pdf->paper);
        }
        $pdf = Pdf::html('<style>@media print{@supports (margin:0){'.$rule.'}}</style>A', $paper);
        self::assertEquals(new Paper(384, 384, 10), $pdf->paper);
    }

    public function testInactiveFeatureGroupsSkipUnsupportedRules(): void
    {
        $css = <<<'CSS'
            @supports (display: grid) {
                @media invalid { .a:hover {display: grid; grid: 1fr 1fr} }
                @supports (margin:0) { @page { @top-left {content:"}"} } }
                p::after { content:"☃" }
                .b\} { transform: scale(2) }
            }
            @supports not (display: grid) { p {color:green} }
            CSS;
        self::assertSame('008000', $this->pages('<p>A</p>', $css)[0][0]->color);
    }

    #[TestWith(['@supports (color:red) { p {display:grid} }'])]
    #[TestWith(['@supports (display:inline) { p {display:inline} }'])]
    #[TestWith(['@media screen { @supports (color:red) { :unknown { color:red } } }'])]
    #[TestWith(['@supports (margin:0) { @media screen { p {display:grid} } }'])]
    #[TestWith(['@supports (color:red) { p::after {content:"☃"} }'])]
    #[TestWith(['@supports (color:red) { @page { @top-left {content:"\2603"} } }'])]
    #[TestWith(['@supports (margin:0) { [title="☃"] {color:navy} }'])]
    #[TestWith(['@supports (color:red) { p {color:green}'])]
    #[TestWith(['@supports (display:grid) { p {display:grid}'])]
    public function testMatchingFeatureGroupsStillValidateEveryRule(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>A</p>');
    }

    public function testCounterStylesAreVisibleOnlyInMatchingGroups(): void
    {
        $css = '@supports (display:grid){@counter-style Ticket{system:fixed;symbols:"X"}}'
            .'@supports (display:block){@counter-style Ticket{system:fixed;symbols:"A"}}'
            .'@supports (display:flex){@counter-style Ticket{system:fixed;symbols:"B"}}'
            .'p{counter-increment:t} p::before{content:counter(t, Ticket)}';
        $this->assertPdfPages($css, '<p>C</p>', ['AC']);
    }

    public function testGeneratedTextKeepsItsStrings(): void
    {
        $css = '@supports (content:";{}()") and selector([title="}"]) {p::before{content:"A"}}'
            .'@supports (content:"☃") {p::after{content:"X"}} p::after{content:"C"}';
        $this->assertPdfPages($css, '<p>B</p>', ['ABC']);
    }

    public function testDeepAndWideConditions(): void
    {
        $nested = str_repeat('(not ', 10000).'(color:navy)'.str_repeat(')', 10000);
        $this->assertQuery($nested, true);
        $this->assertQuery('not '.$nested, false);
        $this->assertQuery(str_repeat('(display:grid) or ', 10000).'(margin:0)', true);
    }

    private function assertQuery(string $condition, bool $matches): void
    {
        $css = 'p{color:red} @supports '.$condition.' { p{color:green} }';
        self::assertSame($matches ? '008000' : 'ff0000', $this->pages('<p>A</p>', $css)[0][0]->color, $condition);
    }
}
