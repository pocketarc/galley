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
        return $this->printedLabels(Pdf::html('<style>'.$css.'</style>'.$text)->output());
    }

    private function printedLabels(string $bytes): array
    {
        preg_match_all('~/Artifact << /Type /Pagination >> BDC\nBT\n(.*?)ET\nEMC~s', $bytes, $artifacts);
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

    #[TestWith(['upper'])]
    #[TestWith(['lower'])]
    public function testLatinStylesFollowTheMatchingAlphabeticDefinition(string $prefix): void
    {
        $css = '@counter-style '.$prefix.'-alpha {symbols:X}'
            .'@page {@top-left {content:counter(page, '.$prefix.'-alpha)}'
            .'@bottom-right {content:counters(page, ".", '.$prefix.'-latin)}}';
        $bytes = Pdf::html('<style>'.$css.'</style>Body')->output();
        self::assertSame(['X', 'X'], $this->printedLabels($bytes));
        self::assertStringContainsString('/PageLabels << /Nums [0 << /P <58> >>] >>', $bytes);
    }

    public function testAnExplicitLatinDefinitionTakesPrecedenceOverTheAlphabeticStyle(): void
    {
        $css = '@counter-style UPPER-LATIN {system:cyclic; symbols:Y}'
            .'@counter-style upper-alpha {system:cyclic; symbols:X}'
            .'@page {counter-set:page 2; @top-left {content:counter(page, upper-alpha)}'
            .'@bottom-right {content:counter(page, upper-latin)}}';
        $bytes = Pdf::html('<style>'.$css.'</style>Body')->output();
        self::assertSame(['X', 'Y'], $this->printedLabels($bytes));
        self::assertStringContainsString('/PageLabels << /Nums [0 << /S /D /St 2 >>] >>', $bytes);
    }

    #[TestWith([1, 'B', '/P <42>'])]
    #[TestWith([2, 'A', '/S /D /St 2'])]
    public function testFixedStylesMustStartAtTheSameNumberToShareAViewerLabel(int $start, string $second, string $viewer): void
    {
        $css = '@counter-style First {system:fixed 1; symbols:A B}'
            .'@counter-style Second {system:fixed '.$start.'; symbols:A B}'
            .'@page {counter-set:page 2; @top-left {content:counter(page, First)}'
            .'@bottom-right {content:counter(page, Second)}}';
        $bytes = Pdf::html('<style>'.$css.'</style>Body')->output();
        self::assertSame(['B', $second], $this->printedLabels($bytes));
        self::assertStringContainsString('/PageLabels << /Nums [0 << '.$viewer.' >>] >>', $bytes);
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
