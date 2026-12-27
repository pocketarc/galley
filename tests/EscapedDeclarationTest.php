<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Tokenizer;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class EscapedDeclarationTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/';

    #[TestWith(['\63 olor', '!\69 mportant'])]
    #[TestWith(['C\4F LOR', '! /**/ \49 MPORTANT'])]
    #[TestWith(['c\o\l\o\r', '!imp\ortant'])]
    #[TestWith(['co\00006Cor', '!\000069mportant'])]
    #[TestWith(["co\\6c\r\nor", "!im\\70\tortant"])]
    public function testEscapedPropertyNameAndImportantKeywordOverrideInlineColor(string $name, string $priority): void
    {
        $html = '<style>p{'.$name.':green '.$priority.';color:red}</style><p style="color:red">X</p>';
        self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['p', 'd\69 splay:\67 rid'])]
    #[TestWith(['p', '\63 olor\:green'])]
    #[TestWith(['p', '\63 olor:'])]
    #[TestWith(['p', 'display:n\6f/**/ne'])]
    #[TestWith(['p', 'display:"Grid / Test"'])]
    #[TestWith(['p', 'display:"a;b"'])]
    #[TestWith(['p', 'color:var(--ink, var(b\61 d,"x"))'])]
    #[TestWith(['p', '--bad: var(--good, var("x"))'])]
    #[TestWith(['p::before', 'content:"Apples" b\61 d()'])]
    #[TestWith(['@page', 'siz\65 :A2'])]
    public function testDeclarationErrorsShowEscapesAndQuotedStrings(string $selector, string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS declaration: '.$rule.'.');
        Pdf::html('<style media="screen">'.$selector.'{'.$rule.';color:navy}</style><p>X</p>');
    }

    public function testInlineErrorsKeepTheOriginalDeclaration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS declaration: d\69 splay:"Order \"17\"".');
        Pdf::html('<p style="d\69 splay:&quot;Order \22 17\22 &quot;">X</p>');
    }

    #[TestWith(['!\69  mportant'])]
    #[TestWith(['!im/**/portant'])]
    #[TestWith(['!bad("a;b")'])]
    #[TestWith(['!important\3b display:none'])]
    #[TestWith(['!important !important'])]
    public function testPriorityErrorsStopAtTheNextDeclaration(string $priority): void
    {
        try {
            Pdf::html('<style>p{display:block; color:green '.$priority.'; width:100px}</style>X');
            self::fail($priority);
        } catch (InvalidArgumentException $error) {
            self::assertSame('Unsupported CSS declaration: color:green '.$priority.'.', $error->getMessage());
        }
    }

    #[TestWith(['(\77 idth: 2\31 0mm)'])]
    #[TestWith(['(width: "one,two")'])]
    #[TestWith(['(width: m\61 x(1px, 100%))'])]
    #[TestWith(['(width: 1px\, 2px)'])]
    #[TestWith(['(height: 1\70 x) and (w\69 dth: 2%)'])]
    public function testMediaErrorsIdentifyTheInvalidQueryInAList(string $query): void
    {
        foreach (['<style>@media print, '.$query.', screen {}</style>',
            '<style media="print, '.htmlspecialchars($query).', screen"></style>'] as $html) {
            try {
                Pdf::html($html);
                self::fail($query);
            } catch (InvalidArgumentException $error) {
                self::assertSame('Unsupported CSS media query: '.$query.'.', $error->getMessage());
            }
        }
    }

    public function testMediaErrorsPreserveTheCaseAndSpellingOfEscapes(): void
    {
        $query = 'Print and (H\45 IGHT: 20\41 BC)';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS media query: '.$query.'.');
        Pdf::html('<style>@media '.$query.' {}</style>');
    }

    public function testStringsAndEscapesKeepTheirIndicesAcrossStyleElements(): void
    {
        $strings = [];
        $value = '"'.str_repeat('A', 32769).'"';
        $source = Tokenizer::prepare($value, $strings);
        self::assertSame($value.' "..."', Tokenizer::diagnostic($source.' '.$source, $strings));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS declaration: displ\61 y:"Third".');
        Pdf::html('<style>p{--order:"Start";--prior:"Two"}</style><p style="displ\61 y:&quot;Third&quot;">X</p>');
    }

    #[TestWith(['"\1e 123\1f "', '"\u001e123\u001f"'])]
    #[TestWith(["a\\\x1e".'b', 'a\1e b'])]
    #[TestWith(["a\\\x1f".'b', 'a\1f b'])]
    #[TestWith(["a\\\v".'b', 'a\b b'])]
    public function testQuotedControlsCannotAddParserMarkersToErrors(string $value, string $shown): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS media query: (width: '.$shown.').');
        Pdf::html('<style>@media (width: '.$value.') {}</style>');
    }

    public function testMediaCalculationsKeepTheirSpecificErrors(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Each CSS length must resolve to a whole number of pixels');
        Pdf::html('<style>@media (\77 idth:calc(19201px)) {}</style>');
    }

    public function testEscapedPunctuationDoesNotSplitAQueryOrDeclaration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS declaration: color:red\;display:none.');
        Pdf::html('<style>@media screen\,print {p{color:red\;display:none; width:0}}</style>');
    }

    public function testInvalidDeclarationsKeepTheOriginalVariableError(): void
    {
        try {
            Pdf::html('<style>p{p\6f sition:var(--x)}</style>');
            self::fail('position');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Unsupported CSS declaration: p\6f sition:var(--x).', $error->getMessage());
            self::assertSame('Unsupported CSS declaration: position:initial.', $error->getPrevious()?->getMessage());
        }
    }

    public function testEscapedAndUnescapedNamesMatchOnPagesAndElements(): void
    {
        $base = __DIR__.'/../proof/fixtures/escaped-declarations-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
        $html = '<p style="padding\2d left:8px !\69 mportant;padding:0;\63 olor:navy">X</p>';
        self::assertSame(Pdf::html('<p style="padding-left:8px;color:navy">X</p>')->output(), Pdf::html($html)->output());
    }

    public function testEscapedAndUnescapedCounterStyleDescriptorsDefineTheSameRules(): void
    {
        $css = '<style>@counter-style flag {s\79 stem:cyclic; \73 ymbols:"A"}'
            .'@page {@top-left {content:counter(page,flag)}}</style>X';
        $plain = str_replace(['s\79 stem', '\73 ymbols'], ['system', 'symbols'], $css);
        self::assertSame(Pdf::html($plain)->output(), Pdf::html($css)->output());
    }

    public function testEscapedPropertyNamesMatchUpstreamResultsForVariables(): void
    {
        $paths = glob(self::WPT.'css-variables/variable-declaration-[0-9][0-9].html');
        self::assertIsArray($paths);
        self::assertCount(40, $paths);
        foreach ($paths as $path) {
            $source = file_get_contents($path);
            self::assertIsString($source);
            $escaped = str_replace(['color:', '!important;'], ['c\6f lor:', '!\69 mportant;'], $source);
            self::assertNotSame($source, $escaped, $path);
            self::assertSame(Pdf::html($source)->output(), Pdf::html($escaped)->output(), $path);
        }
    }

    public function testCustomPropertyNamesMatchAllSixUpstreamSpellings(): void
    {
        $html = file_get_contents(self::WPT.'cssom/variable-names.html');
        self::assertIsString($html);
        self::assertSame(6, preg_match_all('/^  (\[.*\]),$/m', $html, $pairs));
        foreach ($pairs[1] as $pair) {
            [$name, $escaped] = json_decode($pair, true, flags: JSON_THROW_ON_ERROR);
            $strings = [];
            $css = Tokenizer::prepare($escaped.':green', $strings);
            self::assertSame($name, Declarations::parse($css, strings: $strings)[0][0]);
            $html = '<p style="'.$escaped.':green;\63 olor:var('.$escaped.')">X</p>';
            self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['c\6f  lor:green'])]
    #[TestWith(['c\6f/**/lor:green'])]
    #[TestWith(['\63 olor\:green'])]
    #[TestWith(['color\3b width:2px'])]
    #[TestWith(['color\3a red:var(--ink)'])]
    #[TestWith(['\70 osition:var(--p,fixed)'])]
    #[TestWith(['\63 olor:'])]
    #[TestWith(['color:green \21 important'])]
    #[TestWith(['color:green !\69  mportant'])]
    #[TestWith(['color:green !im/**/portant'])]
    #[TestWith(['color:green !\69 mportant !important'])]
    #[TestWith(['color:green !important\3b color:red'])]
    public function testEscapesCannotIntroduceSyntaxOrEnableUnsupportedProperties(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p{'.$rule.'}</style><p>X</p>');
    }

    public function testFeatureQueriesRecognizeEscapedPropertyNames(): void
    {
        $css = '@supports (p\61 dding-left:8px) {p{padding-left:8px}}'
            .'@supports (\70 osition:fixed) {p{display:none}}';
        self::assertSame(Pdf::html('<p style="padding-left:8px">X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    public function testEscapedKeywordsSetPageHeadersAndAlignOrderItems(): void
    {
        $base = __DIR__.'/../proof/fixtures/escaped-keywords-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $output = $pdf->output();
        self::assertSame(Pdf::html($reference)->output(), $output);
        foreach (['Order 17', 'Packing list'] as $label) {
            self::assertStringContainsString('<'.bin2hex($label).'> Tj', $output);
        }
        [$first, $second] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['Apples', 91.2], [$first[0]->text, $first[0]->leftPx]);
        self::assertSame(['Pears', 176], [$second[0]->text, $second[0]->leftPx]);
    }

    #[TestWith(['display:n\6f ne', 'display:none'])]
    #[TestWith(['display:bl\6f ck fl\6f w', 'display:block flow'])]
    #[TestWith(['white-space:p\72 e-line', 'white-space:pre-line'])]
    #[TestWith(['text-transform:UPP\45 RCASE', 'text-transform:uppercase'])]
    #[TestWith(['break-inside:\61 void', 'break-inside:avoid'])]
    #[TestWith(['padding:in\69 tial', 'padding:initial'])]
    #[TestWith(['text-align:c\65 nter', 'text-align:center'])]
    #[TestWith(['word-break:break-\61 ll', 'word-break:break-all'])]
    #[TestWith(['font-weight:b\6f ld', 'font-weight:bold'])]
    #[TestWith(['font-style:i\74 alic', 'font-style:italic'])]
    #[TestWith(['line-height:n\6f rmal', 'line-height:normal'])]
    #[TestWith(['direction:l\74 r', 'direction:ltr'])]
    #[TestWith(['writing-mode:horizontal-\74 b', 'writing-mode:horizontal-tb'])]
    #[TestWith(['text-wrap:n\6f wrap', 'text-wrap:nowrap'])]
    #[TestWith(['box-sizing:border-b\6f x', 'box-sizing:border-box'])]
    #[TestWith(['hyphens:m\61 nual', 'hyphens:manual'])]
    #[TestWith(['margin-left:\61 uto', 'margin-left:auto'])]
    #[TestWith(['quotes:n\6f ne', 'quotes:none'])]
    #[TestWith(['font:it\61 lic b\6f ld 16px Courier', 'font:italic bold 16px Courier'])]
    #[TestWith(['color:in\68 erit', 'color:inherit'])]
    #[TestWith(['text-align:\75 nset', 'text-align:unset'])]
    #[TestWith(['text-align:var(--place, r\69 ght)', 'text-align:right'])]
    public function testEscapedKeywordsMatchPlainInlineValues(string $escaped, string $plain): void
    {
        $body = '<div style="color:navy;text-align:center"><p style="%s">Item 17</p></div>';
        self::assertSame(Pdf::html(sprintf($body, $plain))->output(), Pdf::html(sprintf($body, $escaped))->output());
    }

    public function testEscapedKeywordsPreservePageNamesAndSpecificity(): void
    {
        $css = '@page Report\3a A:\46 IRST:\72 ight { margin-left: 32px }'
            .'@page Report\3a A:first { margin-left: 48px }'
            .'@page report\3a A:first:right { margin-left: 64px }'
            .'p { page: Report\:A }';
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read('<style>'.$css.'</style><p>Check</p>', new Paper())));
        self::assertSame(32, $lines[0]->leftPx);
    }

    #[TestWith(['display:n\6f  ne'])]
    #[TestWith(['display:n\6f/**/ne'])]
    #[TestWith(['display:block\20 flow'])]
    #[TestWith(['display:n\6f ne\3b color:red'])]
    #[TestWith(['font-weight:\37 00'])]
    #[TestWith(['display:\67 rid'])]
    #[TestWith(['display:inl\69 ne\2c block'])]
    #[TestWith(['text-align:\63 enter\21 important'])]
    public function testEscapesCannotCreateSyntaxOrUnsupportedValues(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="'.$value.'">X</p>');
    }

    #[TestWith([':\66  irst'])]
    #[TestWith([':f\69/**/rst'])]
    #[TestWith([':\62 ogus'])]
    #[TestWith(['::\6c eft'])]
    #[TestWith([':le\66 t\3a right'])]
    #[TestWith([':\66 irst x'])]
    public function testInvalidEscapedPageSelectorsAreRejected(string $selector): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS selector: '.$selector.'.');
        Pdf::html('<style>@page '.$selector.' { margin: 15px }</style>X');
    }

    public function testFeatureQueriesRecognizeEscapedKeywords(): void
    {
        $css = '@supports (display: bl\6f ck) and (break-before: p\61 ge) {p{color:green}}'
            .'@supports (display: \67 rid) {p{color:red}}';
        self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    public function testEscapedUnitsSetSheetSizeColorAndIndentation(): void
    {
        $base = __DIR__.'/../proof/fixtures/escaped-units-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertEquals([new Paper(240, 120, 16)], $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([36, 68], array_column($lines, 'leftPx'));
        self::assertSame(['008000', '008000'], array_column($lines, 'color'));
    }

    #[TestWith(['padding-left:9.6e1\70 x', 'padding-left:96px'])]
    #[TestWith(['padding-left:2.54\63 m', 'padding-left:96px'])]
    #[TestWith(['padding-left:25.4\6d m', 'padding-left:96px'])]
    #[TestWith(['padding-left:101.6\51', 'padding-left:96px'])]
    #[TestWith(['padding-left:72\70 t', 'padding-left:96px'])]
    #[TestWith(['padding-left:6p\63', 'padding-left:96px'])]
    #[TestWith(['padding-left:1\69 n', 'padding-left:96px'])]
    #[TestWith(['padding-left:1\65 m', 'padding-left:16px'])]
    #[TestWith(['padding-left:calc(1\70 x * sign(2\73  - 1000\6d s))', 'padding-left:1px'])]
    #[TestWith(['padding-left:calc(1\70 x * sign(1k\48 z - 1\48 z))', 'padding-left:1px'])]
    #[TestWith(['font-style:oblique 12\64 eg', 'font-style:oblique 12deg'])]
    #[TestWith(['font:16\70 x/20\70 x Courier', 'font:16px/20px Courier'])]
    #[TestWith(['color:hsl(.5\74 urn 100% 50%)', 'color:aqua'])]
    #[TestWith(['color:hsl(200g\72 ad 100% 50%)', 'color:aqua'])]
    #[TestWith(['color:hsl(1\72 ad 100% 50%)', 'color:hsl(1rad 100% 50%)'])]
    #[TestWith(['--Gap:1\65 m;padding-left:var(--Gap)', 'padding-left:16px'])]
    #[TestWith(['padding-left:calc(2\65 m - .5\72 em)', 'padding-left:24px'])]
    #[TestWith(['padding-left:1\6c h', 'padding-left:20px'])]
    #[TestWith(['padding-left:10c\71 w', 'padding-left:10cqw'])]
    public function testEscapedDimensionUnitsMatchTheirPlainSpellings(string $escaped, string $plain): void
    {
        self::assertSame(Pdf::html('<p style="'.$plain.'">X</p>')->output(),
            Pdf::html('<p style="'.$escaped.'">X</p>')->output());
    }

    #[TestWith(['1\65 2px'])]
    #[TestWith(['1\65 +2px'])]
    #[TestWith(['1\65-2px'])]
    #[TestWith(['1e\32 px'])]
    #[TestWith(['1\25'])]
    #[TestWith(['1\2e 5px'])]
    #[TestWith(['1/**/\70 x'])]
    #[TestWith(['1p/**/\78'])]
    #[TestWith(['1p\78 0'])]
    #[TestWith(['2\2d px'])]
    #[TestWith(['1\70 x\3b color:red'])]
    #[TestWith(['1\63 m'])]
    public function testEscapesCannotChangeTheNumberOrSplitTheUnit(string $width): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="width:'.$width.'">X</p>');
    }

    public function testEscapedUnitNamesDoNotAffectStringsOrIdentifiers(): void
    {
        $html = '<style>p{--Step2\70 x:12\70 x;--step2px:20px;padding-left:var(--Step2px)}'
            .'p::before{content:"6\70 x "}</style><p>Qty</p>';
        self::assertSame(Pdf::html('<p style="padding-left:12px">6px Qty</p>')->output(), Pdf::html($html)->output());
    }

    public function testEscapedFunctionsSetPaddingItemNumbersAndPageLabels(): void
    {
        $base = __DIR__.'/../proof/fixtures/escaped-functions-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $output = $pdf->output();
        self::assertSame(Pdf::html($reference)->output(), $output);
        foreach (['17. Apples', '21. Pears', 'Page 1', 'Page 2'] as $label) {
            self::assertStringContainsString('<'.bin2hex($label).'> Tj', $output);
        }
    }

    public function testEscapedVariablesMatchAllUpstreamVariableExamples(): void
    {
        $paths = glob(self::WPT.'css-variables/variable-*-[0-9][0-9].html');
        self::assertIsArray($paths);
        self::assertCount(64, $paths);
        foreach ($paths as $path) {
            $source = file_get_contents($path);
            self::assertIsString($source);
            $escaped = str_ireplace('var(', 'v\61 r(', $source);
            self::assertNotSame($source, $escaped, $path);
            self::assertSame(Pdf::html($source)->output(), Pdf::html($escaped)->output(), $path);
        }
    }

    #[TestWith(['c\61 lc(6px + 2px)'])]
    #[TestWith(['\4d IN(8px, 10px)'])]
    #[TestWith(['ma\78 (2px,8px)'])]
    #[TestWith(['cl\61 mp(2px,8px,12px)'])]
    #[TestWith(['r\6f und(7px,4px)'])]
    #[TestWith(['\61 bs(-8px)'])]
    #[TestWith(['m\6f d(18px,10px)'])]
    #[TestWith(['r\65 m(18px,10px)'])]
    #[TestWith(['calc(s\69 gn(12px) * 8px)'])]
    public function testEscapedMathFunctionsMatchTheirPlainNames(string $value): void
    {
        self::assertSame(Pdf::html('<p style="padding-left:8px">X</p>')->output(),
            Pdf::html('<p style="padding-left:'.$value.'">X</p>')->output());
    }

    public function testEscapedFunctionsReadRunningTitlesAndLinkTargets(): void
    {
        $css = 'h2{string-set:Title c\6f ntent()}@page{@top-left{content:s\74 ring(Title)}}'
            .'a::after{content:" " t\61 rget-text(\61 ttr(href)) " " t\61 rget-counter(\61 ttr(href),page)}';
        $body = '<a href="#part">See</a><h2 id=part>Orders</h2>';
        $plain = strtr($css, ['\6f ' => 'o', '\74 ' => 't', '\61 ' => 'a']);
        self::assertSame(Pdf::html('<style>'.$plain.'</style>'.$body)->output(),
            Pdf::html('<style>'.$css.'</style>'.$body)->output());
    }

    public function testFeatureQueriesRecognizeEscapedFunctions(): void
    {
        $css = '@supports (padding-left:c\61 lc(8px)) and (width:\76 ar(--w)){p{color:green}}'
            .'@supports (width:v\61 r/**/(--w)){p{color:red}}';
        self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    #[TestWith(['c\61  lc(8px)'])]
    #[TestWith(['c\61 lc/**/(8px)'])]
    #[TestWith(['c\61 lc\28 8px\29'])]
    #[TestWith(['m\61 x(2px\2c 8px)'])]
    #[TestWith(['v\61 r (--w,8px)'])]
    #[TestWith(['v\61 r/**/(--w,8px)'])]
    #[TestWith(['v\61 r(w,8px)'])]
    public function testEscapesKeepFunctionNamesAndPunctuationSeparate(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="padding-left:'.$value.'">X</p>');
    }

    #[TestWith([':root{--Gap:8px;--gap:16px}p{padding-left:V\41 R(--G\61 p)}'])]
    #[TestWith(['p{--Gap\,16px:8px;--gap\,16px:12px;padding-left:V\41 R(--G\61 p\2c 16px)}'])]
    public function testEscapedCallsKeepVariableNamesCaseSensitive(string $css): void
    {
        self::assertSame(Pdf::html('<p style="padding-left:8px">X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    public function testStringsAndLongerNamesDoNotCreateVariableReferences(): void
    {
        $css = 'p{--x:foo\76 ar(bad) #\76 ar(bad) @\76 ar(bad);color:green}p::before{content:"v\61 r(--x)"}';
        self::assertSame(Pdf::html('<p style="color:green">var(--x)X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    public function testTextIsGreenForTenEscapedIdentifiersFromUpstreamTests(): void
    {
        $input = static function (string $path): string {
            $html = file_get_contents($path);
            self::assertIsString($html);
            self::assertSame(1, preg_match('~<style[^>]*>.*?</style>~s', $html, $style));
            self::assertSame(1, preg_match('~<body>.*?</body>~s', $html, $body));

            return '<!doctype html>'.$style[0].$body[0];
        };
        $paths = glob(self::WPT.'CSS2/syntax/escaped-ident-*.xht');
        self::assertIsArray($paths);
        self::assertCount(10, $paths);
        $reference = $input(self::WPT.'CSS2/reference/filler-text-below-green.xht');
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($reference, new Paper())));
        self::assertSame('Filler Text', $lines[1]->text);
        self::assertSame('008000', $lines[1]->color);
        $expected = Pdf::html($reference)->output();
        foreach ($paths as $path) {
            self::assertSame($expected, Pdf::html($input($path))->output(), $path);
        }
    }
}
