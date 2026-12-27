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
    private const string WPT = __DIR__.'/../proof/wpt/css/css-conditional/';

    public function testUpstreamFeatureQueriesPrintGreenBoxes(): void
    {
        $tests = glob(self::WPT.'at-supports-*.html');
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

    public function testEscapedFeatureQueriesMatchUpstreamPdfs(): void
    {
        $this->assertEscapedStylesheets('css-conditional/at-supports-*.html', '/\b(?:selector|and|or|not|unknown)\b/i', 17);
    }

    #[TestWith(['css-page/*-print.html', 29])]
    #[TestWith(['css-page/margin-boxes/dimensions-00[12]-print.html', 2])]
    #[TestWith(['css-conditional/at-supports-[0-9][0-9][0-9].html', 32])]
    #[TestWith(['css-conditional/at-supports-selector-*[0-9s].html', 5])]
    #[TestWith(['css-variables/variable-reference-[0-9][0-9].html', 1])]
    #[TestWith(['css-values/*-print.html', 1])]
    public function testEscapedUnitsMatchUpstreamStylesheets(string $pattern, int $expected): void
    {
        $this->assertEscapedStylesheets($pattern, '/(?<=\d)(px|pt|em|rem|in|mm|cm|vw|vh)\b/i', $expected);
    }

    #[TestWith(['css-page/*-print.html', 27])]
    #[TestWith(['css-page/margin-boxes/dimensions-00[12]-print.html', 2])]
    #[TestWith(['css-variables/variable-declaration-[0-9][0-9].html', 8])]
    #[TestWith(['css-variables/variable-reference-[0-9][0-9].html', 1])]
    #[TestWith(['css-logical/cascading-[0-9][0-9][0-9].html', 1])]
    #[TestWith(['css-text/text-align/*-[0-9][0-9][0-9].html', 1])]
    #[TestWith(['../html/editing/the-hidden-attribute/hidden-1[a-z].html', 3])]
    public function testEscapedKeywordsMatchUpstreamStylesheets(string $pattern, int $expected): void
    {
        $names = '/:\s*\K(?:first|left|right|page|avoid|exact|none|block|initial|inherit|unset|horizontal-tb|ltr|start)(?=[\s:{};,])/i';
        $this->assertEscapedStylesheets($pattern, $names, $expected);
    }

    private function assertEscapedStylesheets(string $pattern, string $names, int $expected): void
    {
        $paths = glob(__DIR__.'/../proof/wpt/css/'.$pattern);
        self::assertIsArray($paths);
        $count = 0;
        foreach ($paths as $path) {
            if (str_ends_with($path, '-ref.html') || str_ends_with($path, '-whitespace.html')) {
                continue;
            }
            $html = file_get_contents($path);
            self::assertIsString($html);
            $escaped = preg_replace_callback('~<style\b[^>]*>.+?</style>~is', static function (array $style) use ($names): string {
                $css = preg_replace_callback($names,
                    static fn (array $name) => '\\'.dechex(ord($name[0][0])).' '.substr($name[0], 1), $style[0]);
                self::assertIsString($css);

                return $css;
            }, $html);
            self::assertIsString($escaped);
            if ($escaped === $html) {
                continue;
            }
            $paper = new Paper(480, str_contains($path, 'at-supports-selector-') ? 960 : 288, 48);
            self::assertSame(Pdf::html($html, $paper, Font::TimesRoman)->output(),
                Pdf::html($escaped, $paper, Font::TimesRoman)->output(), $path);
            ++$count;
        }
        self::assertSame($expected, $count);
    }

    public function testEscapedConditionsSelectThePrintFallback(): void
    {
        $path = __DIR__.'/../proof/fixtures/escaped-supports-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
        [$line] = $this->pages($html, pageRules: '')[0];
        self::assertSame('3 x Apples', $line->text);
        self::assertSame('000080', $line->color);
    }

    #[TestWith(['s\65 lector(p) \61 nd (color: navy)'])]
    #[TestWith(['(s\65 lector(:\69 s(p,div))) a\6e d (a\74 -rule(@p\61 ge))'])]
    #[TestWith(['selec\74 or(p) an\64  (color:red)'])]
    #[TestWith(['(color:red)\61 nd/**/(margin:0)'])]
    #[TestWith(['\6e ot/**/(display:grid)'])]
    #[TestWith(['\4e OT \75 nknown(a, {b: c;})'])]
    #[TestWith(['(\6e ot (display:grid)) \61 nd ((display:grid) \6f r (margin:0))'])]
    #[TestWith(['n\6f t é()'])]
    #[TestWith(['not \39 ()'])]
    #[TestWith(['not selector\20 (p)'])]
    #[TestWith(['not s\65 lector(:\69 s(:bad,p))'])]
    public function testEscapedFunctionsAndOperatorsKeepTheirMeaning(string $condition): void
    {
        $this->assertQuery($condition, true);
    }

    #[TestWith(['s\65 lector/**/(p)'])]
    #[TestWith(['s\65 lector\28 p\29'])]
    #[TestWith(['\6e ot(display:grid)'])]
    #[TestWith(['(color:red) an\64 (margin:0)'])]
    #[TestWith(['(display:grid) \6f r(color:green)'])]
    #[TestWith(['(color:red) \61 nd (margin:0) \6f r (display:grid)'])]
    #[TestWith(['(color:red) \61 nd\20 (margin:0)'])]
    #[TestWith(['(color:red) \61 nd/**/x (margin:0)'])]
    public function testEscapedDelimitersCannotJoinConditions(string $condition): void
    {
        $this->assertQuery($condition, false);
    }

    public function testDeepAndWideEscapedConditions(): void
    {
        $nested = str_repeat('(n\6f t ', 10000).'(color:navy)'.str_repeat(')', 10000);
        $this->assertQuery($nested, true);
        $this->assertQuery('n\6f t '.$nested, false);
        $this->assertQuery(str_repeat('(display:grid) \6f r ', 10000).'(color:navy)', true);
    }

    public function testUpstreamWhitespaceExamples(): void
    {
        $html = file_get_contents(self::WPT.'at-supports-whitespace.html');
        self::assertIsString($html);
        preg_match_all("/'@supports (.+) \{\}'/", $html, $cases);
        self::assertCount(16, $cases[1]);
        foreach ($cases[1] as $condition) {
            $this->assertQuery($condition, str_contains($condition, 'not'));
        }
    }

    #[TestWith(['(--x: 2px)'])]
    #[TestWith(['(color: var(--x))'])]
    #[TestWith(['(width: var(--x))'])]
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
    #[TestWith(['selector(a\(b)'])]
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

    #[TestWith(['supports-at-rule.html', 25])]
    #[TestWith(['CSS-supports-L4.html', 18])]
    #[TestWith(['CSS-supports-L5.html', 9])]
    public function testUpstreamAtRuleQueries(string $file, int $count): void
    {
        $html = file_get_contents(self::WPT.'js/'.$file);
        self::assertIsString($html);
        preg_match_all('/(?:test_supports\("([^"]+)"|CSS\.supports\("([^"]+)"\)), (true|false)\);/', $html, $cases, PREG_SET_ORDER);
        self::assertCount($count, $cases);
        // Browser tests require support for three additional at-rules, flex layout, and OpenType fonts.
        $unsupported = [
            'at-rule(@import)', 'at-rule(@swash)', 'at-rule(@starting-style)', 'at-rule(@media) and (display: flex)',
            'font-format(opentype)', 'font-tech(features-opentype)',
        ];
        foreach ($cases as [, $rule, $feature, $expected]) {
            $query = $rule.$feature;
            $matches = $expected === 'true' && !in_array($query, $unsupported, true);
            $this->assertQuery($query, $matches);
            $escaped = strtr($query, [
                'selector(' => 's\65 lector(', 'at-rule(' => 'a\74 -rule(', 'font-' => 'f\6f nt-',
                'not ' => 'n\6f t ', ' and ' => ' \61 nd ', ' or ' => ' \6f r ',
            ]);
            self::assertNotSame($query, $escaped);
            $this->assertQuery($escaped, $matches);
        }
    }

    #[TestWith(['css-page/*-print.html', 31])]
    #[TestWith(['css-page/margin-boxes/dimensions-00[12]-print.html', 2])]
    #[TestWith(['css-conditional/at-supports-[0-9][0-9][0-9].html', 32])]
    #[TestWith(['css-conditional/at-supports-selector-*[0-9s].html', 5])]
    public function testEscapedAtRulesMatchUpstreamPageAndFeatureQueries(string $pattern, int $expected): void
    {
        $this->assertEscapedStylesheets($pattern, '/@\K[a-z]/i', $expected);
    }

    public function testEscapedAtRulesPrintTheOrderNumberAndBothFooterLabels(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/escaped-at-rules-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        preg_match_all('/<([0-9a-f]+)> Tj/', $bytes, $matches);
        self::assertSame(['Apples', 'Order 17', 'Front', 'Pears', 'Order 17', 'Back'], array_map(hex2bin(...), $matches[1]));
        self::assertStringContainsString('/PageLabels << /Nums [0 << /P <'.bin2hex('Front').'> >> 1 << /P <'
            .bin2hex('Back').'> >>]', $bytes);
    }

    #[TestWith(['@s\75 pports(color:green){@m\65 dia/**/print{p{color:green}}}'])]
    #[TestWith(['@\000073upports not (display:grid){@media print{p{color:green}}}'])]
    #[TestWith(['@med\69 a print{@support\73  (margin:0){p{color:green}}}'])]
    #[TestWith(['@s\75 pports (display:grid){@unknown {}}/**/@m\65 dia print{p{color:green}}'])]
    #[TestWith(['@SUPP\4f RTS at-rule(@\50 AGE){p{color:green}}'])]
    #[TestWith(['@s\75 pports (color:green){@m\65 dia screen{p{color:red}} p{color:green}}'])]
    public function testEscapedAtRulesPreserveNestedConditionsAndRuleBoundaries(string $css): void
    {
        self::assertSame(Pdf::html('<p style="color:green">Text</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>Text</p>')->output());
    }

    #[TestWith(['@p\61 ge{@ {content:"X"}}'])]
    #[TestWith(['@p\61 geX{}'])]
    #[TestWith(['@m\65 dia\28 print\29 {}'])]
    #[TestWith(['@m\65/**/dia print{}'])]
    #[TestWith(['@page\3a first{}'])]
    #[TestWith(['@p\61 ge{@top\2d left\7b {content:"X"}}'])]
    #[TestWith(['@supports\+ (margin:0){}'])]
    #[TestWith(['@supportsß (color:green){}'])]
    #[TestWith(['@counter-styl\65 Side {symbols:Front}'])]
    public function testEscapedPunctuationAndLongerNamesCannotStartSupportedRules(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>X</p>');
    }

    public function testEscapedMarginBoxNamesStillRequireAPageRule(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@s\75 pports at-rule(@t\6f p-left){@t\6f p-left{content:"A"}}</style><p>B</p>');
    }

    public function testEverySupportedAtRuleMatches(): void
    {
        $rules = [
            'media', 'supports', 'page', 'counter-style',
            'top-left-corner', 'top-left', 'top-center', 'top-right', 'top-right-corner',
            'right-top', 'right-middle', 'right-bottom',
            'bottom-right-corner', 'bottom-right', 'bottom-center', 'bottom-left', 'bottom-left-corner',
            'left-bottom', 'left-middle', 'left-top',
        ];
        foreach ($rules as $rule) {
            $this->assertQuery('at-rule(@'.$rule.')', true);
            $this->assertQuery('at-rule(@\\'.dechex(ord($rule[0])).' '.substr($rule, 1).')', true);
            $this->assertQuery('AT-RULE( /**/@'.strtoupper($rule).'/**/ )', true);
            $this->assertQuery('not at-rule(@'.$rule.')', false);
        }
    }

    #[TestWith(['at-rule(@p\61 ge\3a first)'])]
    #[TestWith(['at-rule(@s\75 pportsX)'])]
    #[TestWith(['at-rule(@p\61  ge)'])]
    #[TestWith(['at-rule(\40 page)'])]
    #[TestWith(['at-rule(page)'])]
    #[TestWith(['at-rule(@ page)'])]
    #[TestWith(['at-rule(@/**/page)'])]
    #[TestWith(['at-rule(@page :first)'])]
    #[TestWith(['at-rule(@page; size: letter)'])]
    #[TestWith(['at-rule(@page, @media)'])]
    #[TestWith(['at-rule(@page @top-center)'])]
    #[TestWith(['at-rule("@page")'])]
    #[TestWith(['at-rule(@top-middle)'])]
    #[TestWith(['at-rule(@bottom)'])]
    #[TestWith(['at-rule(@font-face)'])]
    #[TestWith(['at-rule(@layer)'])]
    #[TestWith(['at-rule(@)'])]
    #[TestWith(['at-rule()'])]
    public function testUnsupportedAndMalformedAtRuleQueriesUseTheFallback(string $query): void
    {
        $this->assertQuery($query, false);
        $this->assertQuery('not '.$query, true);
    }

    public function testMarginBoxesKeepTheirPageContext(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@supports at-rule(@top-left){@top-left{content:"A"}}</style><p>B</p>');
    }

    public function testFeatureQueriesPrintTheExpectedHeaderAndFooter(): void
    {
        $path = __DIR__.'/../proof/fixtures/at-rule-queries-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
        self::assertSame(2, substr_count($pdf->output(), '50.40 60.00 Tm <'.bin2hex('Report').'> Tj'));
        foreach (['Page 1', 'Page 2'] as $label) {
            self::assertSame(1, substr_count($pdf->output(), '50.40 6.00 Tm <'.bin2hex($label).'> Tj'));
        }
        self::assertSame(4, substr_count($pdf->output(), '/Type /Pagination'));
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
    #[TestWith(['@supports (margin:0) { [title="☃"] {color:bad} }'])]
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

    public function testSelectorStringsAndGeneratedTextUseDifferentCharacterRanges(): void
    {
        $css = '@supports selector([title="☃"]) and (font-family:"明朝",serif) {'
            .'p[title="\2603"]::before {content:"A"}}'
            .'@supports (content:"☃") {p::after{content:"X"}}'
            .'@supports not (content:"\2603") {p::after{content:"C"}}';
        $this->assertPdfPages($css, '<p title="☃">B</p>', ['ABC']);
    }

    public function testGeneratedTextKeepsItsStrings(): void
    {
        $css = '@supports (content:";{}()") and selector([title="}"]) {p::before{content:"A"}}'
            .'@supports (content:"☃") {p::after{content:"X"}} p::after{content:"C"}';
        $this->assertPdfPages($css, '<p>B</p>', ['ABC']);
    }

    public function testNestedFeatureQueriesRequireEveryAlternative(): void
    {
        foreach ([':is(.a, :where(.b, :unknown))', ':has(:is(p, :bad))', ':nth-child(2 of :where(.b, :bad))',
            ':not(:is(.a,,.b))', ':where(:has(:is(:has(p), div)), p)'] as $selector) {
            $this->assertQuery('selector('.$selector.')', false);
            $this->assertQuery('not selector('.$selector.')', true);
        }
        $this->assertQuery('selector(:has(:is(p, div)):nth-child(1 of :where(.a, .b)))', true);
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
