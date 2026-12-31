<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class RunningHeaderTest extends TestCase
{
    private function margins(Pdf $pdf): array
    {
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $streams);
        $result = [];
        foreach ($streams[1] as $stream) {
            if (!str_contains($stream, '/MCID ')) {
                continue;
            }
            preg_match_all('~/Artifact << /Type /Pagination >> BDC\nBT\n(.*?)ET\nEMC~s', $stream, $boxes);
            $labels = [];
            foreach ($boxes[1] as $box) {
                preg_match_all('/<([0-9a-f]+)> Tj/', $box, $text);
                $labels[] = hex2bin(implode('', $text[1]));
            }
            $result[] = $labels;
        }
        self::assertCount(count($pdf->papers), $result);

        return $result;
    }

    #[TestWith(['string-set-001', [['hello, world']]])]
    #[TestWith(['string-set-002', [['Chapter Title']]])]
    #[TestWith(['string-set-003', [['Chapter Title']]])]
    #[TestWith(['string-set-004', [['C']]])]
    #[TestWith(['string-set-005', [['1']]])]
    #[TestWith(['string-set-006', [['before-']]])]
    #[TestWith(['string-set-007', [['-after']]])]
    #[TestWith(['string-set-008', [['Chapter Title', 'C', 'Chapter Title']]])]
    #[TestWith(['string-set-009', [['1 of 1']]])]
    #[TestWith(['string-set-010', [['Chapter Title']]])]
    #[TestWith(['string-set-011', [['Chapter One Title'], ['Chapter Two Title']]])]
    #[TestWith(['string-set-012', [['Hello, World']]])]
    #[TestWith(['using-strings-001', [['Section One']]])]
    #[TestWith(['using-strings-002', [['Section Six']]])]
    #[TestWith(['using-strings-003', [[], ['Section Two'], ['Section Four']]])]
    #[TestWith(['using-strings-004', [[], ['Chapter Title'], ['Chapter Title'], ['Chapter Title']]])]
    #[TestWith(['using-strings-005', [['Section One'], ['Section Three'], ['Section Six']]])]
    public function testUpstreamRunningTitles(string $name, array $expected): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-gcpm/'.$name.'.html');
        self::assertIsString($source);
        self::assertSame(1, preg_match('~<style[^>]*>(.*?)</style>~s', $source, $style));
        preg_match_all('~<h[12][^>]*>.*?</h[12]>|<p\b[^>]*>.*?</p>|</?div\b[^>]*>~s', $source, $blocks);
        $html = '<style>'.$style[1].'</style>';
        foreach ($blocks[0] as $block) {
            $html .= str_starts_with($block, '<p') ? '<p>X</p>' : $block;
        }
        self::assertSame($expected, $this->margins(Pdf::html($html)));
    }

    public function testGeneratedHeadingNumberAndInlineSuffix(): void
    {
        $path = __DIR__.'/../proof/fixtures/generated-content-';
        $fixture = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($fixture);
        self::assertIsString($reference);
        $pdf = Pdf::html($fixture);
        self::assertSame([['3. Returns']], $this->margins($pdf));
        self::assertStringContainsString('/Title <'.bin2hex('Returns').'>', $pdf->output());
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith(['  One  ', '[ One ]'])]
    #[TestWith(['&nbsp;One&nbsp;', '[ One ]'])]
    #[TestWith(['&nbsp;&nbsp;One&nbsp;&nbsp;', '[  One  ]'])]
    #[TestWith(['One<br>', '[One]'])]
    #[TestWith(['One<span> Two</span> ', '[One Two ]'])]
    #[TestWith(['One<span><br></span>Two', '[One Two]'])]
    public function testGeneratedTextPreservesRunningTitleBoundaries(string $body, string $expected): void
    {
        $html = '<style>@page {@top-center {content:"[" string(t) "]"}} div {white-space:pre;string-set:t content()}'
            .'</style><div>'.$body.'</div>';
        $rules = '<style>div::before {content:"#"} div::after {content:"!"} span::before {content:"\a "}</style>';
        self::assertSame([[$expected]], $this->margins(Pdf::html($html)));
        self::assertSame([[$expected]], $this->margins(Pdf::html($rules.$html)));
    }

    #[TestWith(['uppercase'])]
    #[TestWith(['lowercase'])]
    public function testGeneratedTextDoesNotEnterOriginalTitles(string $case): void
    {
        $html = '<style>@page {@top-center {content:"[" string(t) "]"}}'
            .'h2 {text-transform:'.$case.'; string-set:t content()} h2::before {content:"# "}</style>'
            .'<h2>Mixed Case</h2>';
        self::assertSame([['[Mixed Case]']], $this->margins(Pdf::html($html)));
    }

    public function testOnlyTheInitialIncludesGeneratedBreaksAndText(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-center { content:"[" string(i) "]" string(t) "/" string(inner) } }
              span {white-space:pre; string-set:i content(first-letter), t content()}
              span::before {content:"\a Intro "}
              em {string-set:inner content(before) ":" content()}
              em::before {content:"1. "}
              em::after {content:"\a "}
            </style>
            <p><span>One<em>Two</em>Three</span></p>
            HTML;
        self::assertSame([['[]OneTwoThree/1.:Two']], $this->margins(Pdf::html($html)));
    }

    public function testGeneratedTextIsSeparateFromElementTextAndPartOfTheInitial(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-center { content:string(a) "/" string(b) "/" string(c) } }
              section {string-set:a content() }
              h2 {string-set:b content(first-letter) ":" contents ":" content(after)}
              h2::after {content:"  End   here  "}
              span {string-set:c content(first-letter) ":" content() ":" attr(title,content(BEFORE))}
              span:before {content:"No.  "}
            </style>
            <section><h2><span>Three</span> Orders</h2><p>More</p></section>
            HTML;
        self::assertSame([['Three Orders More/N:Three Orders:End here/N:Three:No.']], $this->margins(Pdf::html($html)));
    }

    public function testGeneratedStylesAffectTheFirstLineAndPreserveTheSourceCaseOfRunningTitles(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-center { content:string(t) } }
              span::before {content:"\a code "; text-transform:uppercase; white-space:pre-wrap}
              span::after {content:" end"; text-transform:uppercase}
              span {string-set:t "[" content(first-letter) "]" content(before) "/" content() "/" content(after)}
            </style>
            <p>Item <span>Three</span></p>
            HTML;
        self::assertSame([['[]code/Three/end']], $this->margins(Pdf::html($html)));
    }

    public function testUnprintedElementsHaveNoGeneratedText(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-center { content:string(t) } }
              p {display:none; string-set:t "[" content(before) content() content(after) "]"}
              p::before, p::after, span::after {content:"X"}
            </style>
            <p>Hidden<span> title</span></p><div>Text</div>
            HTML;
        self::assertSame([['[Hidden title]']], $this->margins(Pdf::html($html)));
    }

    public function testInlineItemRangesOnThreeSheets(): void
    {
        $path = __DIR__.'/../proof/fixtures/inline-headers-';
        $fixture = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($fixture);
        self::assertIsString($reference);
        $pdf = Pdf::html($fixture);
        self::assertSame([['A1 - B2'], ['C3 - D4'], ['E5 - F6']], $this->margins($pdf));
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith(['One <span>Two</span>'])]
    #[TestWith(['One<span> Two</span>'])]
    #[TestWith(['One <span>   Two</span>'])]
    #[TestWith(['One<wbr><span>Two</span>'])]
    #[TestWith(['One<br><span>Two</span>'])]
    #[TestWith(['One<span><wbr>Two</span>'])]
    #[TestWith(['One<span> Two</span>', 'pre-wrap'])]
    #[TestWith(['One<span> Two</span>', 'break-spaces'])]
    #[TestWith(['One<span><em> </em>Two</span>', 'pre-wrap'])]
    #[TestWith(['One<span>    Two</span>', 'break-spaces'])]
    #[TestWith(["One<span>\tTwo</span>", 'pre-wrap'])]
    #[TestWith(["One<span>\nTwo</span>", 'pre-line'])]
    #[TestWith(['One<span><br> Two</span>', 'pre-wrap'])]
    public function testInlineTitlesStartOnTheSheetThatContainsTheirFirstWord(string $body, string $mode = 'normal'): void
    {
        $html = '<style>@page {size:50px 84px; margin:30px 0;'
            .'@top-center {font:6px/8px Courier; content:string(t,start) "/" string(t)}}'
            .'p {white-space:'.$mode.'; tab-size:2} span {string-set:t content() counter(page)}</style><p>'.$body.'</p>';
        self::assertSame([['/'], ['Two2/Two2']], $this->margins(Pdf::html($html)));
    }

    public function testAWholeInlinePhraseIsAvailableOnItsFirstPage(): void
    {
        $html = <<<'HTML'
            <style>
              @page {size:110px 84px; margin:30px 0; @top-left {font:6px/8px Courier; content:string(t)}}
              @page :first {size:70px 84px}
              span {string-set:t content() " " counter(page); text-transform:uppercase}
            </style>
            <p>One two <span>three <em>four</em> five six</span> seven</p>
            HTML;
        self::assertSame([[], ['three four five six 2'], ['three four five six 2'], ['three four five six 2']],
            $this->margins(Pdf::html($html)));
    }

    public function testInlineAssignmentsPreserveNestingAndSourceOrder(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left { content:string(t) "/" string(t,last) "/" string(label) "/" string(day) } }
              h1 {string-set: t "Start"}
              span {string-set: label content(), t "Outer"}
              time {string-set: t content(), day attr(datetime)}
            </style>
            <h1>Due <span>by <time datetime="2027-03-05">Friday</time><em hidden>Draft</em></span></h1>
            HTML;
        $pdf = Pdf::html($html);
        self::assertSame([['Start/Friday/by Friday/2027-03-05']], $this->margins($pdf));
        self::assertStringContainsString('/Title <'.bin2hex('Due by Friday').'>', $pdf->output());
    }

    #[TestWith(['normal', '[T]Text'])]
    #[TestWith(['pre-line', '[]Text'])]
    #[TestWith(['pre-wrap', '[]Text'])]
    public function testInlineInitialRespectsInheritedNewlines(string $mode, string $expected): void
    {
        $html = '<style>@page {@top-left {content:"[" string(i) "]" string(t)}} p {white-space:'.$mode.'}'
            .'span {string-set:i content(first-letter), t content()}</style><p>One<span><em>'
            ."\n".'Text</em></span></p>';
        self::assertSame([[$expected]], $this->margins(Pdf::html($html)));
    }

    #[TestWith(['span {white-space:pre-line}', ''])]
    #[TestWith(['span {white-space:pre-wrap}', ''])]
    #[TestWith(['p {white-space:pre-line}', ''])]
    #[TestWith(['p {white-space:break-spaces}', ''])]
    #[TestWith(['em {white-space:pre}', ''])]
    #[TestWith(['p {white-space:pre-line} span {white-space:normal}', 'T'])]
    #[TestWith(['span {white-space:pre-wrap} em {white-space:normal}', 'T'])]
    public function testHiddenInlineInitialUsesTheWhitespaceModeOfItsText(string $rules, string $initial): void
    {
        $html = '<style>@page {@top-left {content:"[" string(i) "]" string(t)}}'.$rules
            .'span {display:none; string-set:i content(first-letter), t content()}</style>'
            ."<p>One<span><em>\nTwo</em></span></p>";
        self::assertSame([['['.$initial.']Two']], $this->margins(Pdf::html($html)));
    }

    #[TestWith(['<br>'])]
    #[TestWith(["\n"])]
    public function testHiddenInlineInitialStopsReadingAtTheFirstBreak(string $break): void
    {
        $html = '<style>@page {@top-left {content:string(i)}} span {display:none; white-space:pre-line;'
            .'string-set:i content(first-letter)}</style><p>One<span>Two<em>'.$break.'Caf&eacute;</em></span></p>';
        self::assertSame([['T']], $this->margins(Pdf::html($html)));
    }

    public function testInlineTitlesKeepTheirTextAcrossBreaksAndPageWidths(): void
    {
        $html = '<style>@page {size:320px 84px; margin:30px 0; @top-left {font:8px Courier;'
            .'content:string(t) "/" string(i) "/" string(inner)}} @page :first {size:300px 84px}'
            .'ins {string-set:t content() counter(page), i content(first-letter)}'
            .'em {string-set:inner content() counter(page)}</style>'
            .'<ins><p lang="nl">IJssel</p>Next<br><em>Last</em></ins>';
        self::assertSame([['IJssel Next Last1/IJ/'], ['IJssel Next Last1/IJ/'], ['IJssel Next Last1/IJ/Last3']],
            $this->margins(Pdf::html($html)));
    }

    public function testNestedInlineTitlesHaveIndependentRangesAndLanguages(): void
    {
        $html = '<style>@page {@top-left {content:string(a) "/" string(b) "/" string(c) "/" string(d)}}'
            .'span {string-set:a content(), b content(first-letter)}'
            .'em {string-set:c content(), d content(first-letter)}</style>'
            .'<p lang="nl"><span>IJssel <em>I<b lang="en">J</b>&nbsp;&nbsp;Bay</em> End</span></p>';
        self::assertSame([['IJssel IJ  Bay End/IJ/IJ  Bay/I']], $this->margins(Pdf::html($html)));
    }

    #[TestWith(['content()'])]
    #[TestWith(['content(first-letter)'])]
    public function testNestedInlineTitlesUseBoundedMemory(string $value): void
    {
        $html = '<style>@page :first {@top-left {content:string(t,first-except) "Start"}} span {string-set:t '.$value.'}'
            .'</style><p>'.str_repeat('<span>', 100).'One<br>'.str_repeat(str_repeat('word ', 100).'<br>', 400)
            .str_repeat('</span>', 100).'</p>';

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $pdf = Pdf::html($html);
        self::assertLessThan(12 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame(['Start'], $this->margins($pdf)[0]);
    }

    public function testInlineInitialUsesTheLanguageOfTheElement(): void
    {
        $html = '<style>@page {@top-left {content:string(t)}}'
            .'span {string-set:t attr(title,content(first-letter))}</style>'
            .'<p>River <span lang="nl">I<b>J</b>ssel</span></p>';
        self::assertSame([['IJ']], $this->margins(Pdf::html($html)));
    }

    public function testOnlyAnInlineAssignmentAtTheStartReplacesTheEntryValue(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-center { content:string(t,start) "/" string(t) "/" string(t,first-except) } }
              p + p {break-before:page}
              span {string-set:t content()}
            </style>
            <p><span>Start</span> here</p>
            <p>New <span>Title</span></p>
            <p>More</p>
            HTML;
        self::assertSame([['Start/Start/'], ['Start/Title/'], ['Title/Title/Title']], $this->margins(Pdf::html($html)));
    }

    public function testInlineSourceDoesNotChangeJoiningOrWrapping(): void
    {
        $style = '<style>@page {@top-left {content:string(t)}} span {string-set:t content()}</style>';
        $pdf = Pdf::html($style.'<p>Ship<span>pin</span>g</p>');
        self::assertSame(Pdf::html(str_replace('string(t)', '"pin"', $style).'<p>Shipping</p>')->output(), $pdf->output());
    }

    public function testAnEmptyInlineElementCanSupplyAnAttribute(): void
    {
        $html = '<style>@page {@top-left {content:string(t)}} span {string-set:t attr(title)}</style>'
            .'<p>Text<span title="Label"></span></p>';
        self::assertSame([['Label']], $this->margins(Pdf::html($html)));
    }

    public function testInlineDisplayNoneCanSetAStringWithoutPrintingItsSource(): void
    {
        $style = '<style>@page {@top-left {content:string(t)}} span {string-set:t content()}</style>';
        $pdf = Pdf::html($style.'<p>Ship<span style="display:none">Short</span>ping<span hidden>Draft</span></p>');
        self::assertSame(Pdf::html(str_replace('string(t)', '"Short"', $style).'<p>Shipping</p>')->output(), $pdf->output());
    }

    public function testSectionAttributesAndPageCountersSurviveAutomaticBreaks(): void
    {
        $path = __DIR__.'/../proof/fixtures/section-headers-';
        $fixture = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($fixture);
        self::assertIsString($reference);
        $pdf = Pdf::html($fixture);
        self::assertSame([['Orders', 'From 1'], ['Orders', 'From 1'], ['Returns', 'From 3']], $this->margins($pdf));
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
        self::assertStringNotContainsString('/Outlines', $pdf->output());
    }

    public function testTheFirstAndLastAssignmentsIncludeNestedBlocksInDocumentOrder(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left { content:string(t) "/" string(t,last) "/" string(s) } }
              section {string-set:t attr(title), s content()}
              h1 {string-set:t content()}
              .next {break-before:page}
            </style>
            <section title="Loomings">Before<h1>Introduction</h1><p>First <em>part</em></p>After</section>
            <div class="next">Next</div>
            HTML;
        self::assertSame([
            ['Loomings/Introduction/Before Introduction First part After'],
            ['Introduction/Introduction/Before Introduction First part After'],
        ], $this->margins(Pdf::html($html)));
    }

    public function testOuterAndInnerTitlesHaveIndependentTextAndInitials(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-center { content: string(a) "/" string(b) "/" string(c) "/" string(d) } }
              article {string-set:a content(), b content(first-letter)}
              div {string-set:c content(text), d content(first-letter)}
            </style>
            <article><p>Apples</p><div lang="nl"><p>IJssel</p><p>Oil</p></div>
              <p hidden>Secret</p><p style="text-transform:uppercase">Pears</p></article>
            HTML;
        self::assertSame([['Apples IJssel Oil Pears/A/IJssel Oil/IJ']], $this->margins(Pdf::html($html)));
    }

    public function testBlockStringsFollowChangesInWidthAndNestedPageNames(): void
    {
        $html = <<<'HTML'
            <style>
              @page {size:144px 84px; margin:30px 0; @top-center { font:6px/8px Courier; content:string(t) }}
              @page :first {size:80px 84px}
              @page End {counter-set:page 7}
              section {string-set:t content() " " counter(page)}
              .last {page:End}
            </style>
            <section><p>One two three</p><p class="last">Four</p></section>
            <p class="last">Next</p>
            HTML;
        self::assertSame(array_fill(0, 4, ['One two three Four 1']), $this->margins(Pdf::html($html)));
    }

    public function testASectionWithANamedFirstChildUsesTheChildsOpeningPage(): void
    {
        $html = '<style>@page {@top-center {content:string(code)}} @page Part {counter-set:page 8}'
            .'section {string-set:code attr(data-code) counter(page)}</style>'
            .'<p>Cover</p><section data-code="Part "><p style="page:Part">Text</p></section>';
        self::assertSame([[], ['Part 8']], $this->margins(Pdf::html($html)));
    }

    public function testBodyCanProvideTheInitialValue(): void
    {
        $html = '<style>@page {@top-left {content:string(x) "/" string(x,last)}}'
            .'body {string-set:x attr(title)} section {string-set:x attr(title)}</style>'
            .'<body title="Index"><section title="Notes"><p>Details</p></section></body>';
        self::assertSame([['Index/Notes']], $this->margins(Pdf::html($html)));
    }

    public function testAnEmptyHeadingCanSupplyAnAttributeWithoutAddingABookmark(): void
    {
        $html = '<style>@page {@top-left {content:string(h)}} h1 {string-set:h attr(title)}</style>'
            .'<h1 title="Orders"></h1><p>Details</p>';
        $pdf = Pdf::html($html);
        self::assertSame([['Orders']], $this->margins($pdf));
        self::assertStringNotContainsString('/Outlines', $pdf->output());
    }

    public function testAnEmptyBlockCanClearATitleAtTheEndOfASheet(): void
    {
        $html = '<style>@page {@top-left {content:"[" string(x,last) "]"}}'
            .'p {string-set:x content()} div {string-set:x content()}</style>'
            .'<p>Start</p><div></div>';
        self::assertSame([['[]']], $this->margins(Pdf::html($html)));
    }

    #[TestWith(['', '[Title1/]'])]
    #[TestWith(['unused attr(title)', '[Title1/]'])]
    #[TestWith(['unused content()', '[Title1/]'])]
    #[TestWith(['e "E" counter(page)', '[Title1/E2]'])]
    public function testAnEmptyBlockDoesNotMoveAHiddenTitleToTheNextSheet(string $assignment, string $second): void
    {
        $html = '<style>@page {size:240px 84px; margin:30px 0; @top-left {content:"[" string(h) "/" string(e) "]"}}'
            .'h2 {display:none; string-set:h content() counter(page)}'
            .($assignment === '' ? '' : 'div {string-set:'.$assignment.'}')
            .'</style><p>First</p><div></div><h2>Title</h2><p>Next</p>';
        self::assertSame([['[Title1/]'], [$second]], $this->margins(Pdf::html($html)));
    }

    #[TestWith([''])]
    #[TestWith(['<p>Next</p>'])]
    public function testEmptyAndHiddenBlocksOnTheSameSheetKeepDocumentOrder(string $after): void
    {
        $html = '<style>@page {@top-left {content:string(h) "/" string(h,last)}}'
            .'div {string-set:h attr(title)} h2 {display:none; string-set:h content()}</style>'
            .'<p>First</p><div title="Before"></div><h2>After</h2>'.$after;
        self::assertSame([['Before/After']], $this->margins(Pdf::html($html)));
    }

    #[TestWith(['<div></div>I<em>J</em>ssel', '[IJssel/IJ]'])]
    #[TestWith(['<div>I</div>Jssel', '[I Jssel/I]'])]
    #[TestWith(['<br>IJssel', '[IJssel/]'])]
    #[TestWith(['<div><br></div>IJssel', '[IJssel/]'])]
    #[TestWith(['<p>IJssel</p><div><br></div>', '[IJssel/IJ]'])]
    public function testSectionInitialsUseTheFirstLineOfTextEvenIfItIsBlank(string $body, string $expected): void
    {
        foreach (['', 'display:none'] as $display) {
            $html = '<style>@page {@top-left {content:"[" string(x) "/" string(y) "]"}}'
                .'section {string-set:x content(), y content(first-letter);'.$display.'}</style>'
                .'<section lang="nl">'.$body.'</section><p>Body</p>';
            self::assertSame([[$expected]], $this->margins(Pdf::html($html)));
        }
    }

    public function testEachTitleKeepsItsOwnNonbreakingSpaces(): void
    {
        $html = '<style>@page {@top-left {content:"[" string(x) "/" string(y) "]"}}'
            .'section {string-set:x content()} div {string-set:y content()}</style>'
            .'<section><p>First</p><div>&nbsp;X&nbsp;&nbsp;Y&nbsp;</div><p>Last</p></section>';
        self::assertSame([['[First  X  Y  Last/ X  Y ]']], $this->margins(Pdf::html($html)));
    }

    public function testACounterOnASizedEmptyBlockUsesTheSheetThatHoldsIt(): void
    {
        $html = '<style>@page {size:200px 100px; margin:30px 0; @top-left {content:string(x)}}'
            .'div {height:16px; string-set:x "Box " counter(page)}</style><p style="height:40px">First</p>'
            .'<div></div><p>Last</p>';
        self::assertSame([[], ['Box 2']], $this->margins(Pdf::html($html)));
    }

    public function testHiddenSectionExcludesHiddenChildrenAndNestedAssignments(): void
    {
        $html = '<style>@page {@top-left {content:string(t,last)}}'
            .'section {display:none; string-set:t content()} h2 {string-set:t "Wrong"}</style>'
            .'<section><h2>Orders</h2><p hidden>Draft</p><p>Paid</p></section><p>Total</p>';
        self::assertSame([['Orders Paid']], $this->margins(Pdf::html($html)));
    }

    public function testFirstLetterOfAHiddenSectionUsesTheFirstNonemptyChild(): void
    {
        $html = '<style>@page {@top-left {content:string(t)}}'
            .'section {display:none; string-set:t content(first-letter)}</style>'
            .'<section> <div></div><p lang="nl">IJssel</p><p>Next</p></section><p>Summary</p>';
        self::assertSame([['IJ']], $this->margins(Pdf::html($html)));
    }

    public function testAWrappedHeadingAndItsParentKeepSeparateText(): void
    {
        $html = '<style>@page {size:150px 84px; margin:30px 0; @top-left {font:4px/6px Courier;'
            .'content:string(a) "/" string(b)}} @page :first {size:90px 84px}'
            .'section {string-set:a content()} h1 {string-set:b content()}</style>'
            .'<section><h1>One two three</h1><p>More</p></section>';
        self::assertSame(array_fill(0, 3, ['One two three More/One two three']), $this->margins(Pdf::html($html)));
    }

    public function testContainerTextIncludesTheFirstLineOnlyOnceAfterRewrapping(): void
    {
        $html = '<style>@page {size:160px 84px; margin:30px 0; @top-center {font:6px/8px Courier; content:string(t)}}'
            .'@page :first {size:100px 84px} div {string-set:t contents}</style>'
            .'<div>First part and second part</div>';
        self::assertSame(array_fill(0, 2, ['First part and second part']), $this->margins(Pdf::html($html)));
    }

    public function testHiddenTitlesDoNotAddTagsOrOutlineEntries(): void
    {
        $fixture = file_get_contents(__DIR__.'/../proof/fixtures/hidden-headers-print.html');
        self::assertIsString($fixture);
        $pdf = Pdf::html($fixture);
        self::assertSame([['North', 'From 1'], ['South', 'From 2'], ['South', 'From 2']], $this->margins($pdf));
        self::assertStringNotContainsString('/Outlines', $pdf->output());
        self::assertStringNotContainsString('/H2 ', $pdf->output());
        self::assertSame(3, substr_count($pdf->output(), '/MCID 0 >> BDC'));
    }

    #[TestWith(['<section style="break-before:page">', ''])]
    #[TestWith(['<section style="page:Details">', ''])]
    #[TestWith(['<section>', 'break-after:page'])]
    #[TestWith(['<section>', 'height:60px'])]
    public function testSectionStartUsesItsActualSheet(string $section, string $before): void
    {
        $styles = '<style>@page {size:280px 120px; margin:30px 0; @top-center { content:string(t,start) }}'
            .'h2 {display:none; string-set:t content() " " counter(page)} @page Details {counter-set:page 2}</style>';
        $pdf = Pdf::html($styles.'<p style="'.$before.'">Cover</p>'.$section.'<h2>New</h2><p>Details</p></section>');
        self::assertSame([[], ['New 2']], $this->margins($pdf));
    }

    public function testOnlyTheFirstHiddenAssignmentCanSetTheStartValueForItsName(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left {content:"[" string(x,start) "/" string(y,start) "/" string(z,start) "]"
                  string(x) "/" string(y) "/" string(z)} }
              h1 {display:none; string-set:x content()}
              h2 {display:none; string-set:y content()}
              p {string-set:z content()}
              section {break-before:page}
            </style>
            <h1>A</h1><h2>B</h2><p>C</p>
            <section><h1>D</h1><h2>E</h2><p>F</p></section>
            HTML;
        self::assertSame([['[A//]A/B/C'], ['[D/B/C]D/E/F']], $this->margins(Pdf::html($html)));
    }

    #[TestWith(['x content()', '[]Body'])]
    #[TestWith(['x attr(data-code raw-string)', '[Body]Body'])]
    #[TestWith(['none', '[Body]Body'])]
    public function testAnUnusedHiddenTitleCountsForStartWithoutReadingItsText(string $value, string $label): void
    {
        $html = '<style>@page {@top-left {content:"[" string(y,start) "]" string(y)}}'
            .'h2 {display:none;string-set:'.$value.'} p {string-set:y content()}</style>'
            .'<h2>Caf&eacute;</h2><p>Body</p>';
        self::assertSame([[$label]], $this->margins(Pdf::html($html)));
    }

    #[TestWith(['<section><h2>B</h2></section><p style="break-before:page">Next</p>'])]
    #[TestWith(['<section><h2>B</h2></section><p style="page:Details">Next</p>'])]
    #[TestWith(['<article><section><h2>B</h2></section><p style="break-before:page">Next</p></article>'])]
    #[TestWith(['<section style="break-after:page"><div><h2>B</h2></div></section><p>Next</p>'])]
    #[TestWith(['<section><h2>B</h2><div style="break-before:page"></div></section><p>Next</p>'])]
    public function testEmptySectionDoesNotMoveItsTitleAcrossALaterBreak(string $body): void
    {
        $style = '<style>@page {@top-left {content:"[" string(t,last) "]"}}'
            .'h2 {display:none;string-set:t content() counter(page)}</style>';
        self::assertSame([['[B1]'], ['[B1]']], $this->margins(Pdf::html($style.'<p>Cover</p>'.$body)));
    }

    #[TestWith(['<p style="break-after:page">Cover</p><section><h2>B</h2></section>', '[]'])]
    #[TestWith(['<p>Cover</p><section style="break-before:page"><h2>B</h2></section>', '[]'])]
    #[TestWith(['<p>Cover</p><section><h2>A</h2><div style="break-before:page"><h2>B</h2></div></section>', '[A1]'])]
    public function testEmptySectionPreservesBreaksBeforeItsTitle(string $body, string $cover): void
    {
        $style = '<style>@page {@top-left {content:"[" string(t,last) "]"}}'
            .'h2 {display:none;string-set:t content() counter(page)}</style>';
        self::assertSame([[$cover], ['[B2]']], $this->margins(Pdf::html($style.$body.'<p>Next</p>')));
    }

    public function testEmptyChildCannotMoveItsParentsTitleAheadOfTheFirstRow(): void
    {
        $html = <<<'HTML'
            <style>
              @page {size:240px 84px; margin:30px 0; @top-left {content:"[" string(t,start) "/" string(t,last) "]"}}
              h2 {display:none;string-set:t content() counter(page)}
            </style>
            <p>Cover</p><section><h2>A</h2><div><h2>B</h2></div><p>Next</p></section>
            HTML;
        self::assertSame([['[/]'], ['[A2/B2]']], $this->margins(Pdf::html($html)));
    }

    public function testVisibleAndHiddenTitlesFollowSourceOrder(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-center {content: string(t) "/" string(t,last) "/" string(t,start) "/" string(t,first-except)} }
              h1, h2 {string-set:t content()}
              h2 {display:none}
              .next {break-before:page}
            </style>
            <h2>First</h2><h1>Second</h1><h2>Last</h2>
            <p class="next">Text</p><h2>New</h2><h2>End</h2>
            <p class="next">More</p>
            HTML;
        self::assertSame([['First/Last/First/'], ['New/End/Last/'], ['End/End/End/End']], $this->margins(Pdf::html($html)));
    }

    public function testOnlyTheWinningExplicitDisplayNoneCanSupplyHiddenBodyText(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-center {content: string(t) "/" string(t,last)} }
              h2 {string-set:t content()}
              @media print { .label { display:none !important } }
            </style>
            <h2 hidden>Draft</h2><div hidden><h2 class="label">Internal</h2></div>
            <h2 class="label" style="display:block">Short</h2><p>Details</p>
            <h2 style="display:none; string-set:none">Removed</h2>
            <h2 hidden>Private</h2>
            HTML;
        $pdf = Pdf::html($html);
        self::assertSame([['Short/Short']], $this->margins($pdf));
        self::assertStringNotContainsString('/Outlines', $pdf->output());
    }

    public function testHiddenTextUsesOriginalCaseAndSkipsHiddenDescendants(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-center {content: string(t) "/" string(first)} }
              h2 {display:none; text-transform:uppercase; string-set:t attr(title,content()), first content(first-letter)}
            </style>
            <section lang="nl">
              <h2><span hidden>Draft</span>I<em>J</em>ssel<br>and&nbsp; We<wbr>st</h2>
              <p>Details</p>
            </section>
            HTML;
        self::assertSame([['IJssel and  West/IJ']], $this->margins(Pdf::html($html)));
    }

    public function testAnAttributeCanReplaceNonAsciiTextInAHiddenParagraph(): void
    {
        $html = '<style>@page { @top-left {content:string(x)} }'
            .'p {display:none; string-set:x attr(title, content())}</style>'
            .'<p title="Cafe">Caf&eacute;</p><div>Visible</div>';
        self::assertSame([['Cafe']], $this->margins(Pdf::html($html)));
    }

    public function testNoBodyRowsAreRequiredToSetAString(): void
    {
        $html = '<style>@page { @top-center {content:string(h)} }'
            .'h1 {display:none; string-set:h content(); page:Wide; break-before:page; height:3000px}</style><h1>Only</h1>';
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        self::assertStringContainsString('<'.bin2hex('Only').'> Tj', $pdf->output());
        self::assertStringNotContainsString('/MCID ', $pdf->output());
        self::assertStringNotContainsString('/Outlines', $pdf->output());
    }

    public function testHiddenHeadingBetweenWordsDoesNotSplitTheText(): void
    {
        $style = '<style>@page {size:200px 120px; margin:30px 0; @top-center {content:string(t)}}'
            .'h1 {display:none; string-set:t content(); break-before:page; break-after:page}</style>';
        $actual = Pdf::html($style.'<div>Ship<h1>Title</h1>ping</div>');
        $expected = Pdf::html(str_replace('string(t)', '"Title"', $style).'<div>Shipping</div>');
        self::assertSame($expected->output(), $actual->output());
    }

    public function testAChangeInWidthKeepsEachAssignmentWithItsWord(): void
    {
        $html = <<<'HTML'
            <style>
              @page {size:110px 84px; margin:30px 0; @top-center {content:string(t,last)}}
              @page :first {size:70px 84px}
              h1 {display:none; string-set:t content() counter(page)}
            </style>
            <div>One two three<h1>A</h1> four five six<h1>B</h1> seven</div>
            HTML;
        self::assertSame([[], ['A2'], ['B3'], ['B3']], $this->margins(Pdf::html($html)));
    }

    public function testHiddenTitleFollowsAPrecedingForcedBreak(): void
    {
        $html = '<style>@page {@top-left {content:string(t,last)}}'
            .'h2 {display:none; string-set:t content()}</style>'
            .'<h2>A</h2><p style="break-after:page">First</p><h2>B</h2><p>Second</p>';
        self::assertSame([['A'], ['B']], $this->margins(Pdf::html($html)));
    }

    public function testAHiddenInitialRespectsTheFirstBreakAndInlineLanguage(): void
    {
        $html = '<style>@page {@top-left {content:string(t) "/" string(t,last)}}'
            .'h2 {display:none; string-set:t content(first-letter)}</style>'
            .'<h2 lang="nl">I<span lang="en">J</span>ssel</h2><h2><br>Second</h2><p>Body</p>';
        self::assertSame([['I/']], $this->margins(Pdf::html($html)));
    }

    public function testHeadingAfterTheLastRowChangesOnlyTheLastSheet(): void
    {
        $html = '<style>@page {size:200px 84px; margin:30px 0; @top-center {content:string(t,last)}}'
            .'h2 {display:none; string-set:t content()}</style><p>A</p><p>B</p><section><h2>End</h2></section>';
        self::assertSame([[], ['End']], $this->margins(Pdf::html($html)));
    }

    public function testTitleAndAuthorCanBeRepeatedWithoutChangingTheDocumentProperties(): void
    {
        $fixture = file_get_contents(__DIR__.'/../proof/fixtures/metadata-headers-print.html');
        self::assertIsString($fixture);
        $pdf = Pdf::html($fixture);
        self::assertSame([
            ['Stock & orders', '1', 'North Shop'],
            ['Returns', '2', 'North Shop'],
            ['Returns', '3', 'North Shop'],
        ], $this->margins($pdf));
        self::assertStringContainsString('/Title <'.bin2hex('Stock & orders').'> /Author <'.bin2hex('North Shop').'>',
            $pdf->output());
        preg_match_all('~/Title <([0-9a-f]+)> /Parent ~', $pdf->output(), $bookmarks);
        self::assertSame(['Returns'], array_map(hex2bin(...), $bookmarks[1]));
    }

    public function testHeadAssignmentsPrecedeTheBodyAndFollowDocumentOrder(): void
    {
        $html = <<<'HTML'
            <html lang="nl"><head>
              <title>  IJssel   report </title>
              <meta name=author content="North">
              <meta name=author content="South">
              <style>
                @page { @top-left {content:string(Title, start) "/" string(Title, last) "/" string(Letter)
                    "/" string(By) "/" string(By, last) "/" string(By, first-except)} }
                meta[name=author] {string-set:By attr(content)}
                h1 {string-set:Title content()}
                title {string-set:Title contents, Letter content(first-letter)}
                p {break-before:page}
              </style>
            </head><body><h1>Cover</h1><p>Next</p></body></html>
            HTML;
        $pdf = Pdf::html($html);
        self::assertSame([['IJssel report/Cover/IJ/North/South/'], ['Cover/Cover/IJ/South/South/South']],
            $this->margins($pdf));
        self::assertStringContainsString('/Author <'.bin2hex('North, South').'>', $pdf->output());
    }

    public function testFirstSheetCounterValuesAreCapturedEvenWhenOnlyLaterSheetsHaveLabels(): void
    {
        $html = <<<'HTML'
            <title>North</title>
            <style>
              @page :first {counter-set:page 8}
              @page :left { @top-center {content:string(Name) " " counter(page)} }
              title {string-set: Name content() " " counter(page) "/" counter(pages)}
              p + p {break-before:page}
            </style>
            <p>First</p><p>Next</p>
            HTML;
        self::assertSame([[], ['North 8/2 9']], $this->margins(Pdf::html($html)));
    }

    public function testPrintCascadeAndMetadataFallbacks(): void
    {
        $html = <<<'HTML'
            <title data-short="Short">Caf&eacute;</title>
            <meta name="region" content="North &amp; West">
            <style>
              @page { @top-left {content:string(Title) " - " string(Area)} }
              title {string-set:Title content()}
              @media print {head > title {string-set: Title attr(data-short,content())}}
              @media screen {title {string-set:Title "Screen" !important}}
              meta {string-set: Area content() attr(content)}
            </style>
            <p>Text</p>
            HTML;
        self::assertSame([['Short - North & West']], $this->margins(Pdf::html($html)));
    }

    #[TestWith(['', []])]
    #[TestWith(['@page { @top-left {content:"fixed"} }', ['fixed']])]
    #[TestWith(['@page { @top-left {content:counter(page)} }', ['1']])]
    #[TestWith(['@page { @top-left {content:string(x); content:"fixed"} }', ['fixed']])]
    #[TestWith(['@page { @top-left {content:string(other)} }', ['Short']])]
    public function testUnusedMetadataStringsDoNotRestrictThePdfTitle(string $page, array $expected): void
    {
        $html = '<title>Caf&eacute;</title><meta name="region" content="Qu&eacute;bec">'
            .'<style>title {string-set:x content(), other "Short"} meta {string-set:place attr(content)}'
            .$page.'</style><p>Hi</p>';
        $pdf = Pdf::html($html);
        self::assertStringContainsString('/Title <feff00430061006600e9>', $pdf->output());
        self::assertSame([$expected], $this->margins($pdf));
    }

    public function testMissingRequiredAttributeCancelsAllMetadataAssignmentsBeforeValidation(): void
    {
        $html = '<title>Caf&eacute;</title><style>title {string-set:x content(), y attr(data-code raw-string)}'
            .'@page { @top-left {content:"[" string(x) "]"} }</style><p>Hi</p>';
        self::assertSame([['[]']], $this->margins(Pdf::html($html)));
    }

    #[TestWith(['nld', 'IJ'])]
    #[TestWith(['dut-BE', 'IJ'])]
    #[TestWith(['en', 'I'])]
    public function testMetadataInitialsKeepNonbreakingSpacesAfterPunctuation(string $language, string $initial): void
    {
        $html = '<html lang="'.$language.'"><title>&nbsp;"&nbsp;&nbsp;IJssel</title>'
            .'<style>title {string-set:x content(first-letter)}'
            .'@page { @top-left {content:"[" string(x) "]"} }</style><p>Hi</p>';
        self::assertSame([['["  '.$initial.']']], $this->margins(Pdf::html($html)));
    }

    public function testMetadataSetsTheStartValueBeforeAnUnrelatedFirstParagraph(): void
    {
        $html = <<<'HTML'
            <title>Report</title>
            <style>
              @page { @top-left { content: string(x, start) "/" string(x, first) "/" string(x, last) "/" string(x, first-except) } }
              title, h1 { string-set: x content() }
              p + p { break-before: page }
            </style>
            <p>Cover</p><h1>West</h1><p>Summary</p><p>Next</p>
            HTML;
        self::assertSame([['Report/Report/West/'], ['West/West/West/West']], $this->margins(Pdf::html($html)));
    }

    #[TestWith(['<title>Caf&eacute;</title>', 'title {string-set:x content()}'])]
    #[TestWith(['<title>Caf&eacute;</title>', 'title {string-set:x content(first-letter)}'])]
    #[TestWith(['<meta name="region" content="Qu&eacute;bec">', 'meta {string-set:x attr(content)}'])]
    public function testUnprintableMetadataIsRejectedWhenUsedAsMarginText(string $head, string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('named strings');
        Pdf::html($head.'<style>'.$rule.'@page {@top-center {content:string(x)}}</style>X');
    }

    public function testEmptyBodyStillHasAMetadataHeader(): void
    {
        $html = '<title>Empty</title><style>title {string-set:x content()}'
            .'@page {@top-center {content:string(x)}}</style>';
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        self::assertStringContainsString('<'.bin2hex('Empty').'> Tj', $pdf->output());
        self::assertStringNotContainsString('/MCID ', $pdf->output());
    }

    #[TestWith(['<body><meta name=author content=South>'])]
    #[TestWith(['<body><title>Late</title>'])]
    public function testMetadataSourcesMustBeInTheDocumentHead(string $body): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('string-set');
        Pdf::html('<style>title, meta {string-set:Text content()}</style>'.$body);
    }

    public function testNamedPagesAndViewerLabels(): void
    {
        $path = __DIR__.'/../proof/fixtures/running-headers-';
        $source = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($source);
        self::assertIsString($reference);
        $pdf = Pdf::html($source);
        $fixed = Pdf::html($reference);
        self::assertSame([
            ['North', 'South', 'North / i'],
            ['South', 'East', 'East / ii'],
            ['East', 'East', 'East / iii', 'East'],
        ], $this->margins($pdf));
        self::assertStringContainsString('/PageLabels << /Nums [0 << /S /r', $pdf->output());
        preg_match_all('~/Title <([0-9a-f]+)> /Parent ~', $pdf->output(), $bookmarks);
        self::assertSame(['North', 'South', 'Eastern hills'], array_map(hex2bin(...), $bookmarks[1]));
        preg_match_all('/^stream\n(.*?)endstream/ms', $fixed->output(), $expected);
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $actual);
        self::assertSame($expected[1], $actual[1]);
    }

    public function testInlineTitlesReadTheElementCounterAndKeepItAcrossPages(): void
    {
        $html = <<<'HTML'
            <style>
              @page {
                counter-increment:n 10;
                @top-left {content:string(x, first) "/" string(x, last) "/" counter(n)}
              }
              @counter-style Code {system:extends decimal; pad:2 "0"}
              span {counter-increment:n; string-set:x counter(n, Code) " " content()}
              p + p {break-before:page}
            </style>
            <p><span>Red</span> <span>Blue</span></p><p>Next</p>
            HTML;
        self::assertSame([['01 Red/02 Blue/10'], ['02 Blue/02 Blue/20']], $this->margins(Pdf::html($html)));
    }

    public function testTitleInTheHeadCanReadTheRootCounter(): void
    {
        $html = '<title>Names</title><style>html {counter-reset:n 8} body {counter-increment:n}'
            .'title {string-set:t counter(n) " " content()} @page {@top-center {content:string(t)}}'
            .'</style><p>First</p>';
        self::assertSame([['8 Names']], $this->margins(Pdf::html($html)));
    }

    public function testHiddenHeadKeepsRootCountersForTitleAndMeta(): void
    {
        $html = <<<'HTML'
            <title>Names</title><meta name="author" content="Ada">
            <style>
              @page {counter-set:n 42; @top-center {content:string(t) "/" string(a) "/" string(b)}}
              html {counter-reset:n 8}
              head {display:none}
              title {string-set:t counter(n) " " content()}
              meta {string-set:a counter(n) " " attr(content)}
              body {counter-increment:n; string-set:b counter(n)}
            </style>
            <p>First</p>
            HTML;
        self::assertSame([['8 Names/8 Ada/9']], $this->margins(Pdf::html($html)));
    }

    public function testNestedCounterSeparatorsUseTheAdjustedSpaceWidth(): void
    {
        $html = '<style>@page {size:84px 100px; margin:30px 0; @top-left {font:20px Courier; word-spacing:-11px;'
            .'content:string(h)}} body, section, p {counter-reset:n 1}'
            .'p {string-set:h counters(n,"'.str_repeat("\u{00a0}", 24).'")}</style><section><p>X</p></section>';
        self::assertSame([['1'.str_repeat(' ', 24).'1'.str_repeat(' ', 24).'1']], $this->margins(Pdf::html($html)));
    }

    #[TestWith([0, 30])]
    #[TestWith([-12, 65535])]
    public function testOversizedCounterSeparatorsUseBoundedMemory(int $spacing, int $limit): void
    {
        $html = '<style>@page {size:360px 160px; margin:30px; @top-left {font:20px Courier; word-spacing:'.$spacing.'px;'
            .'content:string(h)}} div {counter-reset:n 1} p {string-set:h counters(n,"'.str_repeat("\u{00a0}", 60000).'")}'
            .'</style>'.str_repeat('<div>', 190).'<p>X</p>'.str_repeat('</div>', 190);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        try {
            Pdf::html($html);
            self::fail();
        } catch (InvalidArgumentException $error) {
            self::assertStringEndsWith("The complete label exceeds the {$limit}-character limit.", $error->getMessage());
        }
        self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testRepeatedCounterAssignmentsShareTheElementValues(): void
    {
        $html = '<style>@page { @top-left {content:string(x) "/" string(x, last)} } body {counter-reset:n 7}'
            .'p {counter-reset:n 2; string-set:x counter(n),'.str_repeat('x counter(n),', 400).'x counters(n,".")}'
            .'</style>'.str_repeat('<p>X</p>', 300);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $pdf = Pdf::html($html);
        self::assertLessThan(12 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame(array_fill(0, count($pdf->papers), ['2/7.2']), $this->margins($pdf));
    }

    public function testSuppressedTitleReadsTheCounterWithoutChangingIt(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-center {content:string(a) "/" string(b)} }
              body {counter-reset:n 3}
              h2 {display:none; counter-increment:n; string-set:a counter(n) " " content()}
              p {counter-increment:n; string-set:b counter(n) " " content()}
            </style>
            <h2>Before</h2><p>After</p>
            HTML;
        self::assertSame([['3 Before/4 After']], $this->margins(Pdf::html($html)));
    }

    public function testNestedTitleKeepsItsOuterNumberAndCollapsesWhitespace(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-center {content:string(t, first) "/" string(t, last)} }
              body {counter-set:n 2}
              section {counter-reset:n}
              h2 {counter-increment:n}
            </style>
            <section>
              <h2 style='string-set:t counters(n, "   -   ", lower-alpha)'>One</h2>
              <h2 style='string-set:t counters(n, "   -   ", lower-alpha)'>Two</h2>
            </section>
            HTML;
        self::assertSame([['b - a/b - b']], $this->margins(Pdf::html($html)));
    }

    public function testOnlyLiveCountersDetermineViewerLabels(): void
    {
        $fixture = file_get_contents(__DIR__.'/../proof/fixtures/running-counters-print.html');
        self::assertIsString($fixture);
        $pdf = Pdf::html($fixture);
        self::assertSame([
            ['Orders - 001 / p. 1', 'i / 3'],
            ['Orders - 001 / p. 1', 'ii / 3'],
            ['Returns - 003 / p. 3', 'iii / 3'],
        ], $this->margins($pdf));
        self::assertStringContainsString('/PageLabels << /Nums [0 << /S /r >>] >>', $pdf->output());
    }

    public function testAHeadingThatSpansPagesKeepsItsFirstPageNumber(): void
    {
        $html = <<<'HTML'
            <style>
              @page {
                size: 360px 84px; margin: 30px 10px;
                @top-left { content: string(Title, first-except) }
              }
              @page :first { counter-set: page 21 }
              h2 { string-set: Title content() " / " counter(page) " of " counter(pages) }
            </style>
            <h2>North<br>West</h2><p>Report</p>
            HTML;
        $pdf = Pdf::html($html);
        self::assertSame([[], ['North West / 21 of 3'], ['North West / 21 of 3']], $this->margins($pdf));
        self::assertStringNotContainsString('/PageLabels', $pdf->output());
    }

    public function testCounterValuesAreCapturedAfterPageRulesEvenWithoutBoxes(): void
    {
        $html = <<<'HTML'
            <style>
              @page {counter-increment: Seq 2}
              @page :first {counter-reset: Seq 4; counter-set: page 7}
              @page :left { @top-left {content: string(A) "/" string(B) "/" string(C) "/" counter(Seq)} }
              h2 { string-set: A counter(page, Code), B counters(Seq, ".", upper-alpha),
                               C counter(seq) ":" counter(pages, symbols(cyclic "Less" "More")) }
              p { break-before: page }
            </style>
            <style>@counter-style Code {system: extends decimal; pad: 2 "0"}</style>
            <h2>First</h2><p>Next</p>
            HTML;
        self::assertSame([[], ['07/F/0:More/8']], $this->margins(Pdf::html($html)));
    }

    #[TestWith([' ', 'A'])]
    #[TestWith(['\200b ', 'A'])]
    #[TestWith(['\a0 ', '  A'])]
    public function testAStoredCounterUsesTheSameSpacingAsALiveCounter(string $space, string $expected): void
    {
        $symbol = str_repeat($space, $space === '\a0 ' ? 2 : 42).'A';
        $counter = 'counter(page, symbols(cyclic "'.$symbol.'"))';
        $html = '<style>@page {size:120px 80px; margin:30px 0;'
            .'@top-left {content:string(x)} @bottom-left {content:'.$counter.'}}'
            .'h1 {string-set:x '.$counter.'}</style><h1>A</h1>';
        self::assertSame([[$expected, $expected]], $this->margins(Pdf::html($html)));
    }

    #[TestWith([-6])]
    #[TestWith([-5])]
    public function testNegativeWordSpacingFitsTheSameSavedAndLiveCounter(int $spacing): void
    {
        $symbol = str_repeat(' \a0 ', 27).'A';
        $counter = 'counter(page, symbols(cyclic "'.$symbol.'"))';
        $html = '<style>@page {size:60px 80px; margin:30px 0; font:10px Courier; word-spacing:'.$spacing.'px;'
            .'@top-left {content:string(x)} @bottom-left {content:'.$counter.'}}'
            .'h1 {string-set:x '.$counter.'}</style><h1>A</h1>';
        $expected = str_repeat(' ', 53).'A';
        self::assertSame([[$expected, $expected]], $this->margins(Pdf::html($html)));
    }

    public function testSavedCounterSpacesStillCountWhenTheyExceedTheSheetWidth(): void
    {
        $symbol = str_repeat(' \a0 ', 28).'A';
        $html = '<style>@page {size:60px 80px; margin:30px 0; font:10px Courier; word-spacing:-5px;'
            .'@top-left {content:string(x)}} h1 {string-set:x counter(page, symbols(cyclic "'.$symbol.'"))}</style>'
            .'<h1>A</h1>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must fit on one line');
        Pdf::html($html);
    }

    public function testFirstAndLastTitlesKeepTheirOpeningPageAndCounterStyleFallback(): void
    {
        $html = <<<'HTML'
            <style>
              @page {
                @top-left { content: string(x, start) "/" string(x) "/" string(x, last) "/" counter(page, UPPER-LATIN) }
              }
              h2 { string-set: x content() counter(page, upper-latin) }
              p { break-before: page }
              @counter-style upper-alpha { system: extends decimal; pad: 2 "0"; range: 1 1; fallback: More }
              @counter-style More { system: extends upper-roman }
            </style>
            <h2>A</h2><h2>B</h2><p>Next</p><h2>C</h2><h2>D</h2><p>End</p>
            HTML;
        self::assertSame([['A01/A01/B01/01'], ['B01/CII/DII/II'], ['DII/DII/DII/III']], $this->margins(Pdf::html($html)));
    }

    public function testInlineAndStylesheetCountersUseTheSamePrintStyle(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left { content: string(item) } }
              h1 { string-set: item counter(page, Code) }
              p { break-before: page; string-set: item "old" }
            </style>
            <style media="print">@counter-style Code {symbols: North South}</style>
            <style media="screen">@counter-style Code {symbols: East West}</style>
            <h1>One</h1><p style="string-set: item COUNTER(page, Code)">Two</p>
            HTML;
        self::assertSame([['North'], ['South']], $this->margins(Pdf::html($html)));
    }

    public function testSplitHeadingSetsTheWholeTitleOnlyOnItsFirstSheet(): void
    {
        $html = <<<'HTML'
            <style>
              @page {
                size: 280px 84px; margin: 30px 10px;
                @top-left { content: string(h) }
                @bottom-left { content: string(h, first-except) }
              }
              h2 { string-set: h content(); text-transform: uppercase; bookmark-level: none }
            </style>
            <h2>North<span hidden>East</span><br>We<wbr>st</h2><p>Details</p>
            HTML;
        $pdf = Pdf::html($html);
        self::assertSame([['North West'], ['North West', 'North West'], ['North West', 'North West']],
            $this->margins($pdf));
        self::assertStringNotContainsString('/Outlines', $pdf->output());
        self::assertStringNotContainsString('/PageLabels', $pdf->output());
    }

    public function testNamesAreIndependentAndTheWinningDeclarationReplacesTheWholeList(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left { content: "A" STRING(Tag, FIRST) "/" string(tag) "/" string(missing) } }
              p { string-set: Tag "Old", missing "Old" }
              @media print {
                p.on { string-set: Tag attr(DATA-Code, "B, C") " " CONTENT(text), tag attr(title, content()) !important }
              }
              .next { break-before: page; string-set: none }
            </style>
            <p class="on" style="string-set: none" title="Short">Full</p>
            <p hidden>Secret</p>
            <p class="next">Next</p>
            <p class="on" data-code="D" style="break-before:page">End</p>
            HTML;
        self::assertSame([['AB, C Full/Short/'], ['AB, C Full/Short/'], ['AD End/End/']],
            $this->margins(Pdf::html($html)));
    }

    public function testAnAssignmentOnASheetWithoutMarginBoxesSurvivesAnInvalidTypedAttribute(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left { content: string(Title, last) } }
              @page :first { @top-left { content: none } }
              h1 { string-set: Title content() }
              h2 { break-before: page; string-set: Title "Other", code attr(data-code raw-string) }
            </style>
            <h1>Opening</h1><h2>Details</h2>
            HTML;
        self::assertSame([[], ['Opening']], $this->margins(Pdf::html($html)));
    }

    public function testInlineContentsAndIndependentCaseChanges(): void
    {
        $css = '<style>@page { @top-left { content: string(Head); text-transform: lowercase } }</style>';
        $pdf = Pdf::html($css.'<h1 style="string-set: Head contents; text-transform: uppercase">Mixed Case</h1>');
        self::assertSame([['mixed case']], $this->margins($pdf));
        self::assertStringContainsString('/Title <'.bin2hex('Mixed Case').'>', $pdf->output());
    }

    public function testAnEmptyValueClearsTheRunningTitle(): void
    {
        $html = '<style>@page { @top-left {content: "[" string(page, last) "]"} }'
            .'h1 {string-set:page attr(title,content())} p {break-before:page}</style>'
            .'<h1>Old</h1><h1 title="">New</h1><p>Next</p>';
        self::assertSame([['[]'], ['[]']], $this->margins(Pdf::html($html)));
    }

    public function testEachTitleCollapsesSpacesWithoutTrimmingTheJoinBetweenParts(): void
    {
        $html = '<style>@page { @top-left {content:"A" string(h) "B"} }'
            .'h1 { string-set:h attr(title) "  " content() attr(data-end,"  ") }</style>'
            .'<h1 title="   ">Red   Fox</h1>';
        self::assertSame([['A Red Fox B']], $this->margins(Pdf::html($html)));
    }

    #[TestWith([''])]
    #[TestWith(['display:none'])]
    public function testRunningTitlesRejectBlocksInsideHeadings(string $display): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Use only text and inline elements inside a heading.');
        Pdf::html('<style>@page { @top-left {content:string(x) "/" string(x, last)} }'
            .'h1 {string-set:x content();'.$display.'}</style><h1>A<div>B</div>C</h1>');
    }

    public function testOnlyTheFirstAndLastTitlesOnEachSheetAffectLaterSheets(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left {content:"[" string(x, start) "/" string(x) "/" string(x, last) "/" string(x, first-except) "]"} }
              h1 {string-set:x attr(title), x content()}
              p {break-before:page}
            </style>
            <h1 title="A">B</h1><h1 title="C">D</h1><h1 title="E">F</h1>
            <p>Next</p><h1 title="G">H</h1><h1 title="I">J</h1>
            <p>End</p>
            HTML;
        self::assertSame([['[A/A/F/]'], ['[F/G/J/]'], ['[J/J/J/J]']], $this->margins(Pdf::html($html)));
    }

    public function testUnusedAssignmentsSkipAttributeValuesButStillRequireTypedAttributes(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left {content:string(h, last)} }
              @media screen { @page { @top-right {content:string(unused)} } }
              h1 {string-set:unused attr(title), h content()}
              h2 {string-set:h attr(title), unused attr(data-code raw-string)}
            </style>
            <h1 title="Café">North</h1><h2 title="Café">South</h2>
            HTML;
        self::assertSame([['North']], $this->margins(Pdf::html($html)));
    }

    public function testCountersAloneNeedNoRunningTitles(): void
    {
        $html = '<style>@page { @top-left {content:counter(page)} }'
            .'p {string-set:x attr(title)}</style><p title="Café">Text</p>';
        self::assertSame([['1']], $this->margins(Pdf::html($html)));
    }

    #[TestWith(['"\A0 X\A0\A0 Y\A0"'])]
    #[TestWith(['attr(title)'])]
    #[TestWith(['attr(data-code, "\A0 X\A0\A0 Y\A0")'])]
    #[TestWith(['content()'])]
    public function testNonbreakingSpacesSurviveInEveryTitleSource(string $value): void
    {
        $html = '<style>@page { @top-left {content:string(h)} } h1 {string-set:h '.$value.';text-transform:uppercase}</style>'
            .'<h1 title="&nbsp;X&nbsp;&nbsp;Y&nbsp;">&nbsp;X<span>&nbsp;&nbsp;</span>Y&nbsp;</h1>';
        self::assertSame([[' X  Y ']], $this->margins(Pdf::html($html)));
    }

    public function testZeroWidthCharactersAndCollapsedSpacesDoNotExhaustTheWidthLimit(): void
    {
        $spaces = str_repeat('string(x) "\200B" ', 150);
        $html = '<style>@page { @top-left {content:'.$spaces.'} @bottom-left {content:"A" '.$spaces.'counter(page)} }'
            .'h1 {string-set:x " "}</style><h1>Title</h1>';
        self::assertSame([['A 1']], $this->margins(Pdf::html($html)));
    }

    public function testNarrowNonbreakingSpacesCanFitMoreCharactersThanCollapsedWords(): void
    {
        $html = '<style>@page {size:84px 100px; margin:30px 0; @top-left {font:20px Courier; word-spacing:-11px;'
            .'content:string(h)} } h1 {string-set:h attr(title)}</style><h1 title="'.str_repeat('&nbsp;', 80).'">X</h1>';
        self::assertSame([[str_repeat(' ', 80)]], $this->margins(Pdf::html($html)));
    }

    #[TestWith(['counter(page)', '1'])]
    #[TestWith(['string(s0) "/" string(s0, last)', 'X/X'])]
    public function testSharedAssignmentsUseBoundedMemory(string $content, string $expected): void
    {
        $assignments = [];
        for ($i = 0; $i < 400; ++$i) {
            $assignments[] = 's'.$i.' content()';
        }
        $html = '<style>@page { @top-center {content:'.$content.'} } p {string-set:'.implode(',', $assignments).'}'
            .'</style>'.str_repeat('<p>X</p>', 300);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $pdf = Pdf::html($html);
        self::assertLessThan(12 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame([$expected], $this->margins($pdf)[0]);
    }

    #[TestWith(['@page { @top-left { content:counter(page) } }', '1'])]
    #[TestWith(['@page { @top-left { content:string(unread) counter(page) } }', '1'])]
    #[TestWith(['@page :first { @top-left { content:string(t,first-except) "Start" } }', 'Start'])]
    public function testNestedTitlesShareTheSameText(string $rule, string $expected): void
    {
        $html = '<style>'.$rule.' div {string-set:t content()}</style>'.str_repeat('<div>', 100)
            .str_repeat('<p>'.str_repeat('word ', 100).'</p>', 400).str_repeat('</div>', 100);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $pdf = Pdf::html($html);
        self::assertLessThan(12 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame([$expected], $this->margins($pdf)[0]);
    }

    public function testRepeatedAssignmentsToAUsedNameDoNotAccumulateAcrossElements(): void
    {
        $html = '<style>@page { @top-left {content:string(x) "/" string(x, last)} }'
            .'p {string-set:x "First",'.str_repeat('x content(),', 400).'x "Last"}</style>'.str_repeat('<p>X</p>', 300);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $pdf = Pdf::html($html);
        self::assertLessThan(12 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame(array_fill(0, count($pdf->papers), ['First/Last']), $this->margins($pdf));
    }

    public function testAnEmptyLineBeforeAHeadingKeepsThePreviousStartValue(): void
    {
        $html = '<style>@page { @top-left {content:string(h, start) "/" string(h)} }'
            .'h1 {string-set:h content()} p {break-before:page}</style>'
            .'<h1>North</h1><p><br></p><h1>South</h1>';
        self::assertSame([['North/North'], ['North/South']], $this->margins(Pdf::html($html)));
    }

    public function testZeroAdvanceSpacesStillHaveABoundedExpansion(): void
    {
        $html = '<style>@page { @top-left {font:20px Courier; word-spacing:-12px; content:string(h)} }'
            .'h1 {string-set:h '.str_repeat('attr(title) ', 1024).'}</style>'
            .'<h1 title="'.str_repeat('&nbsp;', 64).'">X</h1>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The complete label exceeds the 65535-character limit.');
        Pdf::html($html);
    }

    public function testChangingSheetWidthKeepsTheAssignmentOnTheFirstSheet(): void
    {
        $html = <<<'HTML'
            <style>
              @page {
                size: 220px 80px; margin: 30px 10px;
                @top-left { content: string(h) }
                @bottom-left { content: string(h, first-except) }
              }
              @page :first { size: 180px 80px }
              h1 { width: 25%; string-set: h content(); text-transform: uppercase }
            </style>
            <h1>Ship<span>ping</span> rate</h1>
            HTML;
        $title = 'Shipping rate';
        self::assertSame([[$title], [$title, $title], [$title, $title]], $this->margins(Pdf::html($html)));
    }

    public function testRepeatedLongValuesMustFitTheMargin(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must fit on one line');
        Pdf::html('<style>@page { @top-center {content:string(name)} } h1 {string-set:name '
            .str_repeat('attr(title) ', 1000).'}</style><h1 title="'.str_repeat('X', 50000).'">Heading</h1>');
    }

    #[TestWith(['p { string-set: h counter() }'])]
    #[TestWith(['p { string-set: h counter(page, "x") }'])]
    #[TestWith(['p { string-set: h counter(page, Missing) }'])]
    #[TestWith(['p { string-set: h counters(page) }'])]
    #[TestWith(['p { string-set: h counters(page, upper-roman) }'])]
    #[TestWith(['@media screen { p { string-set: h counter(page, Missing) } }'])]
    #[TestWith(['@media screen { @counter-style Code { symbols: X } } p { string-set: h counter(page, Code) }'])]
    #[TestWith(['p { string-set: heading }'])]
    #[TestWith(['br { string-set: heading content() }'])]
    #[TestWith(['wbr { string-set: heading content() }'])]
    #[TestWith(['p { string-set: 1heading content() }'])]
    #[TestWith(['p { string-set: default "test" }'])]
    #[TestWith(['p { string-set: none "test" }'])]
    #[TestWith(['p { string-set: x content(), }'])]
    #[TestWith(['p { string-set: x attr(title),,y "z" }'])]
    #[TestWith(['p { string-set: x content(marker) }'])]
    #[TestWith(['p { string-set: x attr(title, "a", "b") }'])]
    #[TestWith(['@page { @top-left {content: string()} }'])]
    #[TestWith(['@page { @top-left {content: string(12)} }'])]
    #[TestWith(['@page { @top-left {content: string(inherit)} }'])]
    #[TestWith(['@page { @top-left {content: string(title,)} }'])]
    #[TestWith(['@page { @top-left {content: string(title, next)} }'])]
    #[TestWith(['@page { @top-left {content: string(title, first, last)} }'])]
    public function testUnsupportedSyntax(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>Title</span><br><wbr></p>');
    }
}
