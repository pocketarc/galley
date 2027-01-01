<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Selector;
use PocketArc\Galley\Css\TextSource;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class GeneratedContentTest extends TestCase
{
    public function testOriginalTitleAndBookmarkTextStayUnresolvedUntilLayout(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @top-left {content:string(section)} }
              h2 {string-set:section content(before) content(); bookmark-label:content() content(after)}
              h2::before {content:attr(data-number)}
              h2::after {content:"!"}
            </style>
            <h2 data-number="3">Returns</h2>
            HTML;
        $flow = Flow::read($html, new Paper());
        [$body] = iterator_to_array($flow);
        [$heading] = iterator_to_array($body->children);
        self::assertNotNull($heading->stringSource);
        self::assertNotNull($heading->bookmark);
        self::assertSame([['section', ['3', TextSource::Text]]], $flow->stringAssignments($heading->stringSource));
        self::assertSame([TextSource::Text, '!'], $heading->bookmark->labelParts());
    }

    public function testOriginatingElementSelectorsAndIndependentCascades(): void
    {
        $html = <<<'HTML'
            <style>
              p::before, p:after {content:"?"}
              #one::before {content:"No"}
              @media print {section > p:first-child::BEFORE {content:"One" !important}}
              @media screen {#one::after {content:"No" !important}}
              p:empty::after {content:"."}
              p:has(> b):after {content:attr(data-ending)}
              p:empty {color:green}
              p + p::before {content:"Two "}
              p + p:before {content:"Second "}
              p::before {content:"No"}
              b::before {content:"["}
              b::after {content:"]"}
            </style>
            <section><p id="one"></p><p data-ending="!"><b>Item</b></p></section>
            HTML;
        $control = '<section><p style="color:green">One.</p><p>Second <b>[Item]</b>!</p></section>';
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
        self::assertSame([0, 1, 1, 3], Selector::parse('section > p#id:empty::before')->specificity);
        self::assertSame([0, 0, 0, 1], Selector::parse(':after')->specificity);
    }

    #[TestWith(['content:none'])]
    #[TestWith(['content:NORMAL'])]
    #[TestWith(['display:none'])]
    #[TestWith(['content:"X" attr(title raw-string) "Y"'])]
    #[TestWith(['content:attr(data-empty, "A")'])]
    public function testSuppression(string $rule): void
    {
        $html = '<style>p::before {content:"Old";'.$rule.'} p::after {display:none;content:attr(title)}</style>'
            .'<p data-empty>Text</p><div hidden><p title="Café">Hidden</p></div>';
        self::assertSame(Pdf::html('<p>Text</p>')->output(), Pdf::html($html)->output());
    }

    public function testInheritsTextStylesAndPreservesLiteralAttributeValues(): void
    {
        $css = '<style>p {white-space:pre-wrap;color:navy;text-transform:uppercase} span {font:italic 14px Courier}</style>';
        $rules = <<<'HTML'
            <style>
              span::before {content:"\41  \a" ATTR(|DATA-value RAW-string) "  "}
              span::after {content:";{},!" attr(title raw-string, "End")}
            </style>
            HTML;
        $html = '<p><span data-value="&lt;b&gt;&amp;  Ab">Text</span></p>';
        $control = "<p><span>A \n&lt;b&gt;&amp;  Ab  Text;{},!End</span></p>";
        self::assertSame(Pdf::html($css.$control)->output(), Pdf::html($css.$rules.$html)->output());
    }

    public function testOnlyWinningVisibleValuesAreExpanded(): void
    {
        $html = <<<'HTML'
            <style>
              p::before {content:attr(title)}
              #winner::before {content:"0"}
              p::after {content:attr(title);display:none}
              .visible::after {display:inline;content:"!"}
            </style>
            <p id="winner" class="visible" title="Café">A</p>
            <p title="Café" style="display:none">Hidden</p>
            <section hidden><p title="Café">Hidden</p></section>
            HTML;
        self::assertSame(Pdf::html('<p>0A!</p>')->output(), Pdf::html($html)->output());
    }

    public function testGeneratedTextCanSelectTheFirstNamedSheetAndWrapAcrossSheets(): void
    {
        $css = '<style>@page {size:200px 60px; margin:0} @page Intro {size:70px 24px} div {page:Intro}</style>';
        $html = '<style>div::after {content:"One two three four"}</style><div></div><p>Body</p>';
        $pdf = Pdf::html($css.$html);
        self::assertSame(70, $pdf->papers[0]->widthPx);
        self::assertCount(4, $pdf->papers);
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        $pages = [];
        foreach ($streams[1] as $stream) {
            preg_match_all('/<([0-9a-f]+)> Tj/', $stream, $words);
            $pages[] = hex2bin(implode('', $words[1]));
        }
        self::assertSame(['One two ', 'three ', 'four', 'Body'], $pages);
        self::assertSame(Pdf::html($css.'<div>One two three four</div><p>Body</p>')->output(), $pdf->output());
    }

    public function testBodyAndNestedInlineContentWrapLikeLiteralText(): void
    {
        $paper = new Paper(104, 24, 0);
        $html = <<<'HTML'
            <style>
              body:before {content:"Start "}
              body:after {content:" stop"}
              span::before {content:"one "}
              span::after {content:" three"}
            </style>
            <span>two</span>
            HTML;
        $control = 'Start <span>one two three</span> stop';
        self::assertSame(Pdf::html($control, $paper)->output(), Pdf::html($html, $paper)->output());
    }

    public function testStyledHeadingAndSuperscript(): void
    {
        $path = __DIR__.'/../proof/fixtures/generated-text-styles-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString('/Title <'.bin2hex('Returns').'>', $bytes);
        self::assertStringContainsString('/BaseFont /Courier-Bold', $bytes);
        self::assertStringContainsString('/BaseFont /Helvetica-Oblique', $bytes);
        $selectable = str_replace('<span>A3.', '<span style="text-transform:uppercase">a3.', $reference);
        self::assertSame(Pdf::html($selectable)->output(), $bytes);
    }

    public function testStylesCascadeSeparatelyAndSelectorsCannotReachTheGeneratedText(): void
    {
        $html = <<<'HTML'
            <style>
              #id {color:green}
              #id::before {color:red;content:"A";font-weight:bold}
              p:empty::after {content:"B";font:italic 18px Courier}
              @media print {p::before, p::after {color:navy !important}}
              @media screen {#id::after {color:blue !important}}
              p::before {font-weight:normal}
              span, p:has(span) {display:none}
              span::before {content:"X"}
            </style>
            <p id="id"></p>
            HTML;
        $control = '<p style="color:navy"><b>A</b><i style="font-size:18px">B</i></p>';
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['color:currentColor; background-color:#ffc; text-decoration:underline dotted'])]
    #[TestWith(['font-size:150%;line-height:1.5; font-weight:normal; vertical-align:super'])]
    #[TestWith(['line-height:24px; vertical-align:calc(25% - 2px) baseline first'])]
    #[TestWith(['font-family:Helvetica; font-style:italic; text-transform:uppercase'])]
    #[TestWith(['font:inherit; text-transform:initial; color:unset; vertical-align:inherit'])]
    #[TestWith(['white-space:pre-wrap; tab-size:2; word-break:break-all'])]
    #[TestWith(['text-decoration:inherit; text-underline-offset:2px; color:red'])]
    #[TestWith(['text-decoration:underline calc(25% - 2px); text-underline-offset:calc(.5em - 25%)'])]
    #[TestWith(['overflow-wrap:anywhere; display:flow inline; direction:ltr'])]
    public function testNestedInlineFormattingMatchesASpan(string $rules): void
    {
        $start = '<p style="font:16px/20px Courier;color:navy;text-transform:lowercase">Box '
            .'<strong style="text-decoration:underline;vertical-align:2px">Code';
        $end = '</strong> ready.</p>';
        $css = '<style>strong::after {content:" A\9 B\a  C";'.$rules.'}</style>';
        $expected = $start.'<span style="'.$rules.'">'." A\tB\n C".'</span>'.$end;
        $paper = new Paper(112, 64, 0);
        self::assertSame(Pdf::html($expected, $paper)->output(), Pdf::html($css.$start.$end, $paper)->output());
    }

    #[TestWith(['content:""', true])]
    #[TestWith(['content:attr(title)', true])]
    #[TestWith(['content:attr(title raw-string, "")', true])]
    #[TestWith(['content:attr(title raw-string)', false])]
    #[TestWith(['content:none', false])]
    #[TestWith(['content:normal', false])]
    #[TestWith(['content:"";display:none', false])]
    #[TestWith(['color:navy', false])]
    public function testOnlyGeneratedBoxesContributeToTheLineHeight(string $css, bool $box): void
    {
        $html = '<style>p:before {font-size:48px;'.$css.'}</style><p>A</p>';
        $expected = '<p>'.($box ? '<span style="font-size:48px"></span>' : '').'A</p>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['content:""', 2])]
    #[TestWith(['content:"";color:inherit', 2])]
    #[TestWith(['content:attr(title)', 2])]
    #[TestWith(['content:attr(title raw-string)', 1])]
    #[TestWith(['content:none', 1])]
    #[TestWith(['content:"";display:none', 1])]
    public function testEmptySuffixInheritsLineHeightAfterABreak(string $rule, int $pages): void
    {
        $paper = new Paper(160, 84, 0);
        $start = '<p><span style="font-size:48px">A<br>';
        $end = '</span>B</p>';
        $html = '<style>span::after {'.$rule.'}</style>'.$start.$end;
        $expected = $start.($pages === 2 ? '<span></span>' : '').$end;
        $pdf = Pdf::html($html, $paper);
        self::assertCount($pages, $pdf->papers);
        self::assertSame(Pdf::html($expected, $paper)->output(), $pdf->output());
    }

    public function testStyledAttributesStayLiteralAndDoNotReceiveOtherSpanStyles(): void
    {
        $text = '&lt;b&gt;A &amp; B&lt;/b&gt;';
        $html = '<style>span {color:red} p::after {content:attr(title);color:navy}</style><p title="'.$text.'">Code </p>';
        $control = '<p>Code <span style="color:navy">'.$text.'</span></p>';
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    public function testPreservedPrefixSelectsTheFirstSheet(): void
    {
        $style = '<style>@page {size:200px 60px; margin:0} @page Intro {size:120px 60px} div {page:Intro}</style>';
        $input = '<style>div:before {content:"\a";white-space:pre}</style><div></div><p>Body</p>';
        $expected = '<div><span style="white-space:pre">'."\n".'</span></div><p>Body</p>';
        $pdf = Pdf::html($style.$input);
        self::assertSame(120, $pdf->papers[0]->widthPx);
        self::assertSame(Pdf::html($style.$expected)->output(), $pdf->output());
    }

    #[TestWith(['" "', ''])]
    #[TestWith(['attr(title)', ''])]
    #[TestWith(['" "', 'color:navy'])]
    #[TestWith(['attr(title)', 'font-weight:bold'])]
    #[TestWith(['counter(n, symbols(cyclic " "))', 'color:navy'])]
    #[TestWith(['no-open-quote no-close-quote', 'color:navy'])]
    public function testRepeatedPrefixesUseBoundedMemory(string $middle, string $style): void
    {
        $spaces = str_repeat(' ', 32500);
        $html = '<style>p::before {content:"'.$spaces.'" '.$middle.' "'.$spaces.'";'.$style.'}</style>'
            .str_repeat('<p title=" "></p>', 300).'<div>End</div>';

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $flow = Flow::read($html, new Paper());
        self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame('', $flow->firstPageName);
        self::assertSame(Pdf::html('<div>End</div>')->output(), Pdf::html($html)->output());
    }

    public function testEachMatchUsesItsOwnAttributeForBothSides(): void
    {
        $html = '<style>p::before {content:attr(title) ": "} p::after {content:" " attr(data-end)}</style>'
            .'<p title="First" data-end="A">Item</p><p title="Last" data-end="B">Item</p>';
        self::assertSame(Pdf::html('<p>First: Item A</p><p>Last: Item B</p>')->output(), Pdf::html($html)->output());
    }

    public function testRepeatedAttributeExpansionIsBounded(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('65,535');
        Pdf::html('<style>p::before {content:attr(title) attr(title)}</style><p title="'.str_repeat('x', 32768).'">X</p>');
    }

    #[TestWith(['p::before span {content:"x"}'])]
    #[TestWith(['p::after:hover {content:"x"}'])]
    #[TestWith(['p:before:after {content:"x"}'])]
    #[TestWith([':is(p::after) {content:"x"}'])]
    #[TestWith(['p::before {content:content()}'])]
    #[TestWith(['p::after {content:attr(title, content())}'])]
    #[TestWith(['p::after {content:counter(page)}'])]
    #[TestWith(['p::after {content:normal "text"}'])]
    #[TestWith(['p::after {content:"text", "more"}'])]
    #[TestWith(['p::after {display:inline-block}'])]
    #[TestWith(['p::after {margin:0}'])]
    #[TestWith(['.missing::before {string-set:title "x"}'])]
    #[TestWith(['.missing::after {page:Intro}'])]
    #[TestWith(['.missing::after {bookmark-level:1}'])]
    #[TestWith(['p::before {border:1px solid}'])]
    #[TestWith(['p::before {font-weight:heavy}'])]
    #[TestWith(['p, span::after {content:"text"}'])]
    #[TestWith(['span::after, p {content:"text"}'])]
    #[TestWith(['br::before {content:"text"}'])]
    #[TestWith(['html::after {content:"text"}'])]
    public function testInvalidRulesEvenInInactiveMedia(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">'.$rule.'</style><p>A<br>B</p>');
    }
}
