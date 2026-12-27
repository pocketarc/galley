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

final class CustomPropertiesTest extends TestCase
{
    private function compare(string $css, string $reference, string $body = '<p>X</p>'): void
    {
        $pdf = static fn (string $rules) => Pdf::html('<style>'.$rules.'</style>'.$body)->output();
        self::assertSame($pdf($reference), $pdf($css));
    }

    public function testCustomPropertyNamesAreCaseSensitive(): void
    {
        $this->compare(':root{--Ink:navy;--ink:red;--色2:lime}p{color:VAR(--Ink);background:var(--ink);outline:solid var(--色2)}',
            'p{color:navy;background:red;outline:solid lime}');
        $this->compare('p{--\49 nk:navy;--ink:red;color:var(--I\6e k)}', 'p{color:navy}');
    }

    #[TestWith(['\2d -ink'])]
    #[TestWith(['-\2d ink'])]
    #[TestWith(['\2d \2d ink'])]
    #[TestWith(['\-\-ink'])]
    public function testEscapesCanSupplyEitherLeadingDash(string $name): void
    {
        $this->compare('p{'.$name.':green;color:var(--ink)}', 'p{color:green}');
        $this->compare('p{--ink:green;color:var('.$name.')}', 'p{color:green}');
        $this->compare('@supports ('.$name.':green){p{color:green}}', 'p{color:green}');
    }

    public function testEscapedNamesRemainCaseSensitiveAcrossScopes(): void
    {
        $this->compare(':root{\2d -Ink:navy;--ink:red}p{--ink:gold;background:var(--ink);color:var(--Ink)}',
            'p{color:navy;background:gold}');
        $this->compare('@page{\-\-ink:navy;@top-left{content:"A";color:var(--ink)}}',
            '@page{@top-left{content:"A";color:navy}}');
    }

    #[TestWith(['\2d -'])]
    #[TestWith(['-\2d'])]
    #[TestWith(['\2d \2d'])]
    #[TestWith(['\2d ink'])]
    #[TestWith(['-\61 ink'])]
    public function testEscapedNamesMustStillIdentifyCustomProperties(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="'.$name.':green">X</p>');
    }

    public function testUpstreamVariableDeclarationsProduceGreenText(): void
    {
        $paths = glob(__DIR__.'/../proof/wpt/css/css-variables/variable-declaration-[0-9][0-9].html');
        self::assertIsArray($paths);
        self::assertCount(40, $paths);
        foreach ($paths as $path) {
            $html = file_get_contents($path);
            self::assertIsString($html);
            $flow = Flow::read($html, new Paper(480, 288, 48), Font::TimesRoman);
            $pages = iterator_to_array(TextLayout::pages($flow));
            self::assertCount(1, $pages, $path);
            self::assertCount(1, $pages[0], $path);
            $line = $pages[0][0];
            self::assertSame('This text must be green.', $line->text, $path);
            self::assertSame('008000', $line->color, $path);
            self::assertSame([], $line->colorChanges, $path);
        }
    }

    public function testSpecificityAndImportanceApplyToEachCustomProperty(): void
    {
        $this->compare('p{color:var(--x);background:var(--y)}#i{--x:navy!important;--y:red}'
            .'p{--x:red!important;--y:blue}@media screen{#i{--x:red!important}}', 'p{color:navy;background:lime}',
            '<p id=i style="--x:blue;--y:lime">X</p>');
        $this->compare('p{color:var(--a);--a:red;--a:green}', 'p{color:green}');
    }

    public function testChildrenInheritComputedValues(): void
    {
        $this->compare('body{--a:navy;--b:var(--a)}p{color:var(--b);background:var(--a);--a:lime}',
            'p{color:navy;background:lime}', '<section><div><p>A</p></div><p>B</p></section>');
        $this->compare('body{--a:navy;--b:lime}p{--a:unset;--b:inherit;color:var(--a);background:var(--b)}',
            'p{color:navy;background:lime}');
        $this->compare('body{--a:green}p{--a:initial;color:var(--a, navy)}', 'p{color:navy}');
        $this->compare('div{background:navy}p{background:var(--missing,inherit)}',
            'div{background:navy}p{background:navy}', '<div><p>A</p></div>');
    }

    public function testFallbacksCanContainCommasAndOtherVariables(): void
    {
        $this->compare('p{--blue:30;color:rgb(var(--absent,10,20,var(--blue,0)));background:var(--x,var(--y,gold))}',
            'p{color:rgb(10,20,30);background:gold}');
        $this->compare('p{--c:navy;--p:25%;color:color-mix(in srgb,var(--c) var(--p),white)}',
            'p{color:#bfbfdf}');
    }

    #[TestWith(['09'])]
    #[TestWith(['10'])]
    #[TestWith(['17'])]
    public function testNestedPunctuationInVariableFallbacksPreservesTheTextColor(string $id): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-variables/variable-reference-'.$id.'.html');
        self::assertIsString($html);
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(480, 288, 48), Font::TimesRoman)));
        self::assertCount(1, $lines);
        self::assertSame('This text must be green.', $lines[0]->text);
        self::assertSame('008000', $lines[0]->color);
        self::assertSame([], $lines[0]->colorChanges);
    }

    #[TestWith(['18'])]
    #[TestWith(['19'])]
    public function testMissingVariablesInsideBalancedValuesRestoreInheritedColor(string $id): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-variables/variable-reference-'.$id.'.html');
        self::assertIsString($html);
        foreach (['green' => '008000', 'navy' => '000080'] as $color => $expected) {
            $source = str_replace('color: green;', 'color: '.$color.';', $html);
            [$lines] = iterator_to_array(TextLayout::pages(Flow::read($source, new Paper(480, 288, 48), Font::TimesRoman)));
            self::assertCount(1, $lines);
            self::assertSame('This text must be green.', $lines[0]->text);
            self::assertSame($expected, $lines[0]->color);
            self::assertSame([], $lines[0]->colorChanges);
        }
    }

    public function testNestedBlocksKeepPunctuationInsideVariableValues(): void
    {
        $this->compare('p{--ink:green;--a:[;] {color:red!important} [var(--ink)];'
            .'color:var(--ink,{[;] !important})!important;color:red;background:navy}p+p{background:gold}',
            'p{color:green;background:navy}p+p{background:gold}', '<p>A</p><p>B</p>');
        $inline = '<p style="--ink:green;color:var(--ink,[{;!}]);background:navy">X</p>';
        self::assertSame(Pdf::html('<p style="color:green;background:navy">X</p>')->output(), Pdf::html($inline)->output());
    }

    public function testPageVariablesKeepBlocksSeparateFromMarginBoxes(): void
    {
        $this->compare('@page{--ink:navy;--data:{@top-left{content:"B"};};'
            .'@top-left{content:var(--title,"A");color:var(--ink,{;!})}'
            .'--title:"A";@bottom-right{--data:[{;!}];content:var(--title,[;])}margin:48px}',
            '@page{margin:48px;@top-left{content:"A";color:navy}@bottom-right{content:"A"}}');
    }

    public function testCyclesIncludeReferencesInsideUnusedBlocks(): void
    {
        $this->compare('p{--ink:red;--a:var(--ink,[{var(--b)}]);--b:var(--a);color:var(--a,green)}',
            'p{color:green}');
    }

    public function testFeatureQueriesAcceptBalancedVariableBlocks(): void
    {
        $this->compare('@supports (--data:head {;!} tail) and (color:var(--ink,[;])) {p{color:green}}'
            .'@supports (color:var(--x) {;}) {p{color:red}}', 'p{color:green}');
    }

    #[TestWith(['--x:['])]
    #[TestWith(['--x:}'])]
    #[TestWith(['--x:{[}]'])]
    #[TestWith(['--x:[(])'])]
    #[TestWith(['color:var(--ink,[})'])]
    #[TestWith(['color:var(--ink,{[}])'])]
    #[TestWith(['color:var(--ink,[;]!)'])]
    #[TestWith(['color:var(--ink,[var(bad)])'])]
    #[TestWith(['color:var(--ink) {}'])]
    #[TestWith(['color:{var(--ink)} red'])]
    #[TestWith(['color:{var(--ink)} {}'])]
    public function testInvalidBlocksFailEvenWhenUnused(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p{--ink:green;'.$rule.'}</style><p>X</p>');
    }

    public function testQuotedAndEscapedDelimitersStayLiteral(): void
    {
        $this->compare('p{--ink:green;--data:["}" \] \{];color:var(--ink,{"]" \}})}'
            .'p::before{content:var(--label,"[}")}', 'p{color:green}p::before{content:"[}"}');
    }

    public function testVariableColorsOnGeneratedPrefixesAndSuffixes(): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-variables/variable-pseudo-element.html');
        self::assertIsString($source);
        self::assertSame(1, preg_match('~<style>.*?</style>~s', $source, $style));
        self::assertSame(3, preg_match_all('~<div id="div[1-3]">.*?</div>~s', $source, $blocks));
        $html = $style[0].implode('', $blocks[0]);
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(3, $lines);
        foreach ($lines as $index => $line) {
            self::assertSame('[before]div'.($index + 1).'[after]', $line->text);
            self::assertSame('008000', $line->color);
            self::assertSame($index === 2 ? [] : [8 => 'ff0000', 12 => '008000'], $line->colorChanges);
        }
    }

    public function testNestedPunctuationLeavesTheDeclarationPriorityIntact(): void
    {
        $this->compare('p{--ink:green;--alias:var(--ink,f((;!) !important));color:var(--alias,(!))!IMPORTANT;color:red;background:navy}',
            'p{color:green;background:navy}');
        $this->compare('@page{--ink:navy;--a:var(--ink,(;));@top-left{content:"A";color:var(--a,(!)) ! important;color:red}}',
            '@page{@top-left{content:"A";color:navy}}');
        $this->compare('p{--x:green;--f:fun(; !);color:var(--x,var(--f))}', 'p{color:green}');
        $this->compare('p{--x:green;color:var(--x,f(;color:red!important))}', 'p{color:green}');
        $this->compare('p{--x:green;color:var(--x,<!--) !important;color:red}', 'p{color:green}');
    }

    public function testFeatureQueriesDistinguishNestedAndTrailingSemicolons(): void
    {
        $this->compare('@supports (color:var(--ink,(;))) {p{color:green}}@supports (color:var(--ink,(;));) {p{color:red}}',
            'p{color:green}');
    }

    #[TestWith(['color:var(--x,;)'])]
    #[TestWith(['color:var(--x,!)'])]
    #[TestWith(['color:var(--x,!important)'])]
    #[TestWith(['--y:var(--x,!)'])]
    #[TestWith(['--y:var(--x,;)'])]
    #[TestWith(['--y:var(--x,!important)'])]
    #[TestWith(['--y:var(--x,(;)) !important !important'])]
    #[TestWith(['color:var(--x,(!)) !important !important'])]
    #[TestWith(['color:var(--x,(;)'])]
    #[TestWith(['color:var(--x,var(--y,!))'])]
    public function testInvalidFallbacksAndDuplicatePrioritiesStillFail(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>p{--x:green;'.$rule.'}</style><p>X</p>');
    }

    #[TestWith(['(;)'])]
    #[TestWith(['(!)'])]
    #[TestWith(['[;]'])]
    #[TestWith(['{;color:red!important}'])]
    #[TestWith(['f(;color:red!important)'])]
    public function testSelectedFallbacksMustMatchThePropertyGrammar(string $fallback): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="color:var(--missing,'.$fallback.')">X</p>');
    }

    public function testCyclesIncludeUnusedFallbacks(): void
    {
        $this->compare('body{--a:red}p{--c:green;--a:var(--c,var(--a));color:var(--a,navy)}', 'p{color:navy}');
        $this->compare('p{--a:var(--b,var(--c));--b:var(--a);--c:var(--b,red);--d:var(--a,green);'
            .'color:var(--c,navy);background:var(--d,red)}', 'p{color:navy;background:green}');
        $this->compare('body{--a:navy;--b:var(--a)}p{--a:var(--b);color:var(--a)}', 'p{color:navy}');
    }

    public function testMissingVariablesUseTheUnsetValue(): void
    {
        $this->compare('body{color:navy}p{color:red;background:red;color:var(--missing);background:var(--missing)}',
            'body{color:navy}');
        $this->compare('p{--c:var(--missing);color:var(--c,navy)}', 'p{color:navy}');
    }

    public function testShorthandsCompeteWithIndividualProperties(): void
    {
        $this->compare('p{--line:1px solid navy;--fill:lime content-box;--dec:underline double red;'
            .'border-right-color:gold!important;border:var(--line);border-left-color:red;'
            .'outline:var(--line);background:var(--fill);background-clip:border-box;'
            .'text-decoration:var(--dec);text-decoration-color:navy}',
            'p{border:1px solid navy;border-right-color:gold;border-left-color:red;'
            .'outline:1px solid navy;background:lime;text-decoration:underline double navy}');
        $this->compare('p{--a:red;border-inline:solid var(--a);border-inline-start-color:lime}',
            'p{border-left:solid lime;border-right:solid red}');
    }

    public function testPseudoElementsInheritAndOverrideCustomProperties(): void
    {
        $this->compare('li{--c:navy}li::marker{color:var(--c)}li::before{--c:green;content:"A";color:var(--c)}'
            .'li::after{content:"B";color:var(--c)}',
            'li::marker{color:navy}li::before{content:"A";color:green}li::after{content:"B";color:navy}',
            '<ul><li>X</li></ul>');
    }

    #[TestWith(['--n:1;border:var(--n)px solid red'])]
    #[TestWith(['--n:100;color:rgb(var(--n)% 0 0)'])]
    #[TestWith(['--n:1;color:rgb(calc(1 +var(--n)) 0 0)'])]
    #[TestWith(['--c:nav;color:var(--c)y'])]
    #[TestWith(['--c:rgb;color:var(--c)(0 0 0)'])]
    public function testVariablesPreserveTokenBoundaries(string $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="'.$declaration.'">X</p>');
    }

    public function testFeatureQueriesCheckVariableSyntax(): void
    {
        $this->compare('@supports (--ink:navy) and (color:var(--ink)){p{--ink:navy;color:var(--ink)}}'
            .'@supports (background:var(ink)){p{display:none}}', 'p{color:navy}');
    }

    #[TestWith(['--:red'])]
    #[TestWith(['--a:var(black)'])]
    #[TestWith(['--a:var(--x, var())'])]
    #[TestWith(['color:var(--)'])]
    #[TestWith(['color:var(--a --b)'])]
    #[TestWith(['color:var(--a, rgb(0 0 0)'])]
    #[TestWith(['color:var(--a))'])]
    #[TestWith(['unknown:var(--x)'])]
    public function testInvalidReferencesFailInInactiveRules(string $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p{'.$declaration.'}</style>X');
    }

    public function testVariableExpansionHasALimit(): void
    {
        $css = '--v0:red;';
        for ($i = 1; $i <= 30; ++$i) {
            $css .= '--v'.$i.':'.str_repeat('var(--v'.($i - 1).')', 2).';';
        }
        $this->compare('p{'.$css.'color:var(--v30,navy)}', 'p{color:navy}');
    }

    public function testVariablesUseTheFontSizeWhereTheColorIsApplied(): void
    {
        $this->compare(':root{--c:rgb(calc(50% + 10% * sign(1em - 10px)) 0 0)}'
            .'p{font-size:9px;color:var(--c)}p+p{font-size:11px}',
            'p{font-size:9px;color:#600}p+p{font-size:11px;color:#900}', '<p>A</p><p>B</p>');
    }

    public function testEmptyValuesAreDifferentFromMissingValues(): void
    {
        $this->compare('p{--none:;color:rgb(var(--none, 1) 0 0 255);border:1px var(--x,) solid navy}',
            'p{color:blue;border:1px solid navy}');
    }

    #[TestWith(['--a:1px;color:var(--a,red)'])]
    #[TestWith(['--a:#fff8;color:var(--a)'])]
    #[TestWith(['--a:rgb(calc(1/**/+/**/2) 0 0);color:var(--a)'])]
    public function testInvalidPaintStillFailsAfterSubstitution(string $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="'.$declaration.'">X</p>');
    }
}
