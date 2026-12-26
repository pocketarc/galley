<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Selector;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class GeneratedContentTest extends TestCase
{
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
        self::assertGreaterThan(2, count($pdf->papers));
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
    #[TestWith(['p::after {display:block}'])]
    #[TestWith(['p::after {color:red}'])]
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
