<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class NamedCounterStyleTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-counter-styles/';

    private function labels(string $css, string $text = 'X'): array
    {
        $pdf = Pdf::html('<style>'.$css.'</style>'.$text);
        preg_match_all('~/Artifact << /Type /Pagination >> BDC\nBT\n(.*?)ET\nEMC~s', $pdf->output(), $artifacts);
        preg_match_all('/<([0-9a-f]+)> Tj/', implode('', $artifacts[1]), $matches);

        return array_map(hex2bin(...), $matches[1]);
    }

    private function checkName(string $name, string $reference): void
    {
        $css = '@counter-style '.$name.' {system:cyclic; symbols:Paper}'
            .'@page {@top-left {content:counter(page, '.$reference.')}'
            .'@bottom-center {content:counters(page, ".", '.$reference.')}}';
        self::assertSame(['Paper', 'Paper'], $this->labels($css), $name);
    }

    private function rejectName(string $name): void
    {
        try {
            Pdf::html('<style media="screen">@counter-style '.$name.' {symbols:Paper}</style>X');
            self::fail($name);
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('@counter-style', $error->getMessage(), $name);
        }
    }

    #[TestWith(['\53 ide', 'Side'])]
    #[TestWith(['Side', 'S\69 de'])]
    #[TestWith(['\31 2', '\0000312'])]
    #[TestWith(['\30', '\000030'])]
    #[TestWith(['\7ae0', '章'])]
    #[TestWith(['\55 PPER-ROMAN', 'upper-roman'])]
    #[TestWith(['\63 jk-ideographic', 'trad-chinese'])]
    #[TestWith(['A\,B', 'A\2c B'])]
    #[TestWith(['A\;B\}', 'A\3b B\7d'])]
    #[TestWith(['A\ B', 'A\20 B'])]
    public function testEscapedStyleNamesMatchTheirReferences(string $name, string $reference): void
    {
        $this->checkName($name, $reference);
    }

    public function testEscapedPunctuationStaysInsideTheStyleName(): void
    {
        $css = '@counter-style symbols\(X\) {symbols:Letter}'
            .'@page {@top-left {content:counter(page, symbols\28 X\29 ) " " counter(page, symbols("B"))}}';
        self::assertSame(['Letter B'], $this->labels($css));
    }

    #[TestWith(['symbols:\!', 'symbols:"!"'])]
    #[TestWith(['symbols:\E9', 'symbols:"é"'])]
    #[TestWith(['system:numeric;symbols:\30  \31', 'system:numeric;symbols:"0" "1"'])]
    #[TestWith(['system:additive;additive-symbols:\, 1', 'system:additive;additive-symbols:1 ","'])]
    #[TestWith(['system:additive;additive-symbols:1 \;', 'system:additive;additive-symbols:1 ";"'])]
    #[TestWith(['system:extends decimal;pad:\30  3', 'system:extends decimal;pad:3 "0"'])]
    #[TestWith(['system:extends decimal;pad:3 \30', 'system:extends decimal;pad:3 "0"'])]
    #[TestWith(['system:extends decimal;negative:\( \)', 'system:extends decimal;negative:"(" ")"'])]
    public function testEscapedSymbolsMatchQuotedSymbols(string $escaped, string $quoted): void
    {
        $css = '@page {counter-set:a -1; @top-left {content:counter(page, A) "/" counter(a, A)}} @counter-style A {';
        self::assertSame($this->labels($css.$quoted.'}'), $this->labels($css.$escaped.'}'));
    }

    public function testUpstreamRuleNamesAndReferencesUseTheSameCaseRules(): void
    {
        $file = file_get_contents(self::WPT.'counter-style-at-rule/name-case-folding.html');
        self::assertIsString($file);
        self::assertSame(1, preg_match('/for \(const name of \[(.*?)\]\)/s', $file, $list));
        preg_match_all("/'([^']+)'/", $list[1], $invalid);
        self::assertCount(15, $invalid[1]);
        foreach ($invalid[1] as $name) {
            $this->rejectName($name);
        }
        preg_match_all("/test_name_serialization\('([^']+)', '([^']+)'\)/", $file, $pairs, PREG_SET_ORDER);
        self::assertCount(8, $pairs);
        foreach ($pairs as [, $name, $canonical]) {
            $this->checkName($name, $canonical);
        }
    }

    #[TestWith(['symbols:é', 'symbols:"é"'])]
    #[TestWith(['system:additive; additive-symbols:é 1', 'system:additive; additive-symbols:1 "é"'])]
    #[TestWith(['system:extends decimal; pad:é 2', 'system:extends decimal; pad:2 "é"'])]
    #[TestWith(['system:extends decimal; pad:2 é', 'system:extends decimal; pad:"é" 2'])]
    public function testUnquotedSymbolsMatchQuotedText(string $unquoted, string $quoted): void
    {
        $css = '@page { @top-left {content:counter(page, 章)} } @counter-style 章 {';
        $expected = $this->labels($css.$quoted.'}');
        self::assertSame($expected, $this->labels($css.$unquoted.'}'));
        self::assertStringContainsString("\xe9", $expected[0]);
    }

    #[TestWith(['@counter-style \64 ecimal {symbols:A}'])]
    #[TestWith(['@counter-style \44 isc {symbols:A}'])]
    #[TestWith(['@counter-style \6e one {symbols:A}'])]
    #[TestWith(['@counter-style \69 nitial {symbols:A}'])]
    #[TestWith(['@counter-style A {system:extends \69 nherit}'])]
    #[TestWith(['@counter-style A {fallback:\6e one;symbols:X}'])]
    #[TestWith(['@counter-style A {symbols:\69 nitial}'])]
    #[TestWith(['@counter-style A {symbols:\7ae0}'])]
    #[TestWith(['@counter-style A {symbols:X;pad:2 \7ae0}'])]
    #[TestWith(['@counter-style A {symbols:X;prefix:\0}'])]
    #[TestWith(['@counter-style A {symbols:X;negative:\1f}'])]
    #[TestWith(['@counter-style \53 ide {symbols:X} @page {@top-left {content:counter(page,side)}}'])]
    #[TestWith(['@page {@top-left {content:counter(page,symbols\(cyclic\))}}'])]
    #[TestWith(['@counter-style 章 { symbols:東京 }'])]
    #[TestWith(['@counter-style 章 { system:extends decimal; prefix:字 }'])]
    #[TestWith(['@counter-style É { symbols:A } @page { @top-left { content:counter(page, é) } }'])]
    #[TestWith(['@page { @bottom-left { content:ſtring(章) } }'])]
    #[TestWith(['@page { @bottom-left { content:string(章, firſt) } }'])]
    #[TestWith(['p { counter-reset:reverſed(章) }'])]
    #[TestWith(['p { counter-set:章 3節 }'])]
    #[TestWith(['p { counter-increment:章 1é }'])]
    #[TestWith(["p { counter-increment:章\u{a0}1 }"])]
    #[TestWith(["p { string-set:a\u{202e} content() }"])]
    #[TestWith(["p::before { content:counter(章\u{2003}) }"])]
    public function testInvalidNamesAndUnsupportedSymbolsAreRejected(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">'.$rule.'</style><p>X</p>');
    }

    public function testAllUpstreamPredefinedNamesAndAliases(): void
    {
        $file = file_get_contents(self::WPT.'predefined-counter-style-names-parsing.html');
        self::assertIsString($file);
        self::assertSame(1, preg_match('/const predefined = \[(.*?)\];/s', $file, $list));
        preg_match_all("/'([^']+)'/", $list[1], $names);
        self::assertCount(55, $names[1]);
        foreach ($names[1] as $name) {
            if (in_array($name, ['decimal', 'disc', 'circle', 'square', 'disclosure-open', 'disclosure-closed'], true)) {
                $this->rejectName(strtoupper($name));
            } else {
                $this->checkName(strtoupper($name), $name);
                $this->checkName($name, strtoupper($name));
            }
        }
        preg_match_all("/'([^']+)': '([^']+)'/", $file, $aliases, PREG_SET_ORDER);
        self::assertCount(6, $aliases);
        foreach ($aliases as [, $alias, $canonical]) {
            $this->checkName(strtoupper($alias), $canonical);
            $this->checkName($canonical, strtoupper($alias));
        }
    }

    public function testOneRuleCanServeSeveralLabelsOnEachSheet(): void
    {
        $path = __DIR__.'/../proof/fixtures/named-counter-styles-';
        $html = file_get_contents($path.'print.html');
        $ref = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($ref);
        $pdf = Pdf::html($html);
        self::assertCount(3, $pdf->papers);
        $bytes = $pdf->output();
        self::assertStringContainsString('/PageLabels << /Nums [0 << /P <46726f6e74> >> 1 << /P <4261636b> >>'
            .' 2 << /P <46726f6e74> >>] >>', $bytes);
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $actual);
        preg_match_all('/^stream\n(.*?)endstream/ms', Pdf::html($ref)->output(), $expected);
        self::assertSame($expected[1], $actual[1]);
        foreach ([
            ['North', 'Front', '1', 'Front / 3'],
            ['South', 'Back', 'Review', 'Back / 3'],
            ['East', 'Front', 'Ship', 'Front / 3'],
        ] as $index => $row) {
            preg_match_all('/<([0-9a-f]+)> Tj/', $actual[1][$index], $matches);
            self::assertSame($row, array_map(hex2bin(...), $matches[1]));
        }
    }

    public function testNamesWithDifferentCaseDigitsAndHyphensStayDistinct(): void
    {
        $css = '@COUNTER-STYLE Tag_2 {SYSTEM:CYCLIC; SYMBOLS:Hi}'
            .'@counter-style tag_2 {symbols:"Hi" Lo; system:fixed}'
            .'@counter-style --2 {symbols:Left Right;system:alphabetic}'
            .'@page {counter-set:page 2;@top-left {content:counter(page, Tag_2) "/" counter(page, tag_2)'
            .' "/" counters(page, "", --2)}}';
        self::assertSame(['Hi/Lo/Right'], $this->labels($css));
    }

    public function testTheLastMatchingDefinitionReplacesEveryDescriptor(): void
    {
        $css = '@counter-style Seq {system:fixed 9; symbols:Old}'
            .'@media print {@media (min-width:800px) {@counter-style Seq {symbols:New;symbols:"X"}}}'
            .'@media (max-width:799px) {@counter-style Seq {symbols:Miss}}'
            .'@media screen {@counter-style Seq {symbols:Screen}}'
            .'@page {counter-set:page 3;@top-left {content:counter(page, Seq)}}';
        self::assertSame(['XXX'], $this->labels($css));
    }

    public function testOnlyTheWinningSystemDeterminesTheMinimumSymbolCount(): void
    {
        $css = '@counter-style Seq {system:numeric; symbols:One; system:cyclic}'
            .'@page {counter-set:page 5; @top-left {content:counter(page, Seq)}}';
        self::assertSame(['One'], $this->labels($css));
    }

    public function testFixedSequencesIncludeBothIntegerLimits(): void
    {
        $css = '@counter-style Low {system:fixed -2147483648;symbols:L}'
            .'@counter-style High {system:fixed 2147483647;symbols:H}'
            .'@page {counter-set:low -2147483648 high 2147483647;'
            .'@top-left {content:counter(low, Low) "/" counter(high, High)}}';
        self::assertSame(['L/H'], $this->labels($css));
    }

    public function testEachDocumentStartsWithTheBuiltInStyles(): void
    {
        $css = '@page {counter-set:page 4; @top-left {content:counter(page, upper-roman)}}';
        self::assertSame(['A'], $this->labels($css.'@counter-style Upper-Roman {system:cyclic;symbols:A}'));
        self::assertSame(['IV'], $this->labels($css));
    }

    public function testDisabledMediaCanContainACompleteStyleAndItsOwnReferences(): void
    {
        $css = '@media screen {@page {@top-left {content:counter(page, Seq)}} @counter-style Seq {symbols:Screen}}';
        self::assertSame([], $this->labels($css));
        $this->expectException(InvalidArgumentException::class);
        $this->labels($css.'@page {@top-left {content:counter(page, Seq)}}');
    }

    #[TestWith(['fixed -1', '-2/Low/Zero/High/2'])]
    #[TestWith(['fixed 0', '-2/-1/Low/Zero/High'])]
    #[TestWith(['fixed +1', '-2/-1/0/Low/Zero'])]
    #[TestWith(['fixed+2', '-2/-1/0/1/Low'])]
    #[TestWith(['fixed 2;system:fixed', '-2/-1/0/Low/Zero'])]
    #[TestWith(['cyclic', 'Low/Zero/High/Low/Zero'])]
    #[TestWith(['symbolic', '-2/-1/0/Low/Zero'])]
    #[TestWith(['numeric', '-High/-Zero/Low/Zero/High'])]
    #[TestWith(['alphabetic', '-2/-1/0/Low/Zero'])]
    public function testTheSystemControlsZeroAndNegativeValues(string $system, string $expected): void
    {
        $css = '@counter-style Seq {system:'.$system.'; symbols:Low "Zero" High; prefix:"("; suffix:")"}'
            .'@page {counter-set:a -2 b -1 c 0 d 1 e 2; @top-left {content:counter(a, Seq) "/" counter(b, Seq)'
            .' "/" counter(c, Seq) "/" counter(d, Seq) "/" counter(e, Seq)}}';
        self::assertSame([$expected], $this->labels($css));
    }

    #[TestWith(['@counter-style Side {symbols:A} @page {@top-left {content:counter(page, side)}}'])]
    #[TestWith(['@counter-style 2Side {symbols:A}'])]
    #[TestWith(['@counter-style "Side" {symbols:A}'])]
    #[TestWith(['@counter-style Side {system:cyclic}'])]
    #[TestWith(['@counter-style Side {symbols:A; system:numeric}'])]
    #[TestWith(['@counter-style Side {system:alphabetic; symbols:A}'])]
    #[TestWith(['@counter-style Side {system:additive; symbols:A}'])]
    #[TestWith(['@counter-style Side {system:cyclic 2; symbols:A}'])]
    #[TestWith(['@counter-style Side {system:fixed 2147483648; symbols:A}'])]
    #[TestWith(['@counter-style Side {system:fixed -2147483649; symbols:A}'])]
    #[TestWith(['@counter-style Side {symbols:A, B}'])]
    #[TestWith(['@counter-style Side {symbols:A url("B")}'])]
    #[TestWith(['@counter-style Side {symbols:A !important}'])]
    #[TestWith(['@counter-style Side {symbols:initial}'])]
    #[TestWith(['@counter-style Side {symbols:A; prefix:One Two}'])]
    #[TestWith(['@counter-style Side {symbols:A; color:red}'])]
    #[TestWith(['@page {@counter-style Side {symbols:A}}'])]
    public function testInvalidAndUnsupportedRulesFailInInactiveMedia(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->labels('@media screen {'.$css.'}');
    }
}
