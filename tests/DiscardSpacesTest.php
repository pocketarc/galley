<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class DiscardSpacesTest extends PaginationTestCase
{
    private const string SIZE = '@page{size:120px 150px;margin:0}body{font:20px/25px Courier}';

    #[TestWith(['white-space:discard'])]
    #[TestWith(['white-space:DISCARD wrap'])]
    #[TestWith(['white-space:wrap discard'])]
    #[TestWith(['white-space:discard nowrap'])]
    #[TestWith(['white-space:nowrap discard'])]
    #[TestWith(['white-space-collapse:discard'])]
    public function testDiscardRemovesOnlyOrdinaryWhitespace(string $rule): void
    {
        $html = "<p> A \r\n\tB&#10;C&Tab;D&NewLine;E&#13;F\fG&nbsp;H \n</p>";
        [$page] = $this->pages($html, 'p{'.$rule.'}', self::SIZE);
        self::assertSame(['ABCDEFG H'], array_column($page, 'text'));
        self::assertSame([], $page[0]->tabAdjustments);
    }

    public function testDiscardMatchesTheUpstreamExample(): void
    {
        $input = '<p style="white-space-collapse:discard">All White Space In The Element Should Be Discarded.</p>';
        $expected = '<p>AllWhiteSpaceInTheElementShouldBeDiscarded.</p>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($input)->output());
    }

    public function testRemovedSpacesDoNotAllowWrapping(): void
    {
        $rule = 'p{white-space:discard;width:3ch}';
        [$page] = $this->pages('<p>AB 12</p>', $rule, self::SIZE);
        self::assertSame(['AB1', '2'], array_column($page, 'text'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('too wide');
        Pdf::html('<style>'.self::SIZE.$rule.'p{overflow-wrap:normal}</style><p>AB 12</p>');
    }

    public function testExplicitBreaksRemainAvailable(): void
    {
        $css = 'p{white-space:discard;width:3ch;overflow-wrap:normal}';
        [$page] = $this->pages('<p>AB <wbr> 12<br>CD &#8203; EF</p>', $css, self::SIZE);
        self::assertSame(['AB', '12', 'CD', 'EF'], array_column($page, 'text'));
    }

    public function testNoWrapStillApplies(): void
    {
        $css = '<style>'.self::SIZE.'p{white-space:nowrap;white-space-collapse:discard;width:3ch}</style>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nowrap');
        Pdf::html($css.'<p>AB <wbr> 12</p>');
    }

    public function testChildrenCanRestoreSpaces(): void
    {
        $body = '<p>A <span> B  C </span> D</p><pre>E F&#10;G</pre><pre style="white-space:inherit">H I&#9;J</pre>';
        [$page] = $this->pages($body, 'html{white-space:discard}span{white-space:initial}', self::SIZE);
        self::assertSame(['A B C D', 'E F', 'G', 'HIJ'], array_column($page, 'text'));
    }

    public function testDiscardedWhitespaceCannotSelectAPage(): void
    {
        $html = '<style>@page a{size:120px 50px;margin:0}@page b{size:240px 50px;margin:0}'
            .'body{page:a;white-space:discard}p{page:b;margin-left:10vw}</style>'
            .'<body><div>&#10;<span> &#9;</span></div><p>AB 12</p>';
        $flow = Flow::read($html, new Paper());
        self::assertSame('b', $flow->firstPageName);
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertCount(1, $pages);
        self::assertSame(['AB12'], array_column($pages[0], 'text'));
        self::assertEquals(24, $pages[0][0]->leftPx);
    }

    public function testDiscardRunsBeforeCapitalization(): void
    {
        $css = 'p{white-space:discard;text-transform:capitalize}';
        [[$line]] = $this->pages('<p>a b <span> c d</span> e</p>', $css, self::SIZE);
        self::assertSame('Abcde', $line->text);
        self::assertSame('abcde', $line->original);
    }

    #[TestWith(['html{white-space:discard}'])]
    #[TestWith(['body{white-space:discard}'])]
    #[TestWith(['span{white-space:discard}'])]
    #[TestWith(['h1{white-space:discard}h1::before{content:"Order "}'])]
    #[TestWith(['h1{white-space:discard}span{string-set:Title content()}'])]
    public function testRunningTitlesReadOriginalTextWithCollapsedWhitespace(string $rule): void
    {
        $css = '@page{@top-left{content:string(Title)}}h1{string-set:Title content()}'.$rule;
        $pdf = Pdf::html('<style>'.$css.'</style><h1><span>AB &#10; 12</span></h1>')->output();
        self::assertStringContainsString('/Title <'.bin2hex('AB12').'>', $pdf);
        self::assertStringContainsString('Tm <'.bin2hex('AB 12').'> Tj', $pdf);
    }

    public function testTargetReferencesReadOriginalTextWithCollapsedWhitespace(): void
    {
        $css = '<style>span{white-space:discard}</style>';
        $body = '<p id=a><span>AB &#9; 12</span></p>';
        $rule = '<style>nav::after{content:target-text("#a")}</style>';
        self::assertSame(Pdf::html($css.'<nav>AB 12</nav>'.$body)->output(),
            Pdf::html($css.$rule.'<nav></nav>'.$body)->output());
    }

    public function testGeneratedTextUsesItsOwnWhitespaceRules(): void
    {
        $css = 'p{white-space:discard}p::before{content:"A\A \9 B "}p::after{content:" D E";white-space:normal}';
        [$page] = $this->pages('<p>C</p>', $css, self::SIZE);
        self::assertSame(['ABC D E'], array_column($page, 'text'));
    }

    public function testDiscardMatchesThePrintedReference(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/discard-spaces-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/discard-spaces-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }

    #[TestWith(['white-space:discard preserve'])]
    #[TestWith(['white-space:discard discard'])]
    #[TestWith(['white-space-collapse:discard wrap'])]
    public function testConflictingKeywordsAreInvalid(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>p{'.$rule.'}</style><p>A</p>');
    }

    public function testLetterSpacingAcrossRemovedSpaces(): void
    {
        $css = '<style>p{letter-spacing:1px;word-spacing:4px}</style>';
        $body = '<p style="white-space:discard"> A &#9;<b> B </b> &#10; C </p>';
        self::assertSame(Pdf::html($css.'<p>A<b>B</b>C</p>')->output(), Pdf::html($css.$body)->output());
    }

    public function testInlineInitialsFollowDiscardedSpace(): void
    {
        $body = '<span id=a lang=nl>&#10;I <b>J</b></span>';
        $css = '<style>span{white-space:discard}</style>';
        $rule = '<style>nav::after{content:target-text("#a",first-letter)}</style>';
        self::assertSame(Pdf::html($css.'<nav>IJ</nav>'.$body)->output(),
            Pdf::html($css.$rule.'<nav></nav>'.$body)->output());
    }

    public function testEmptyRunsLeaveTheNextWordInItsOwnStyle(): void
    {
        $css = '<style>span{white-space:discard;color:red}</style>';
        $input = '<p>A<span> &#9;&#10; </span><mark>B</mark></p>';
        self::assertSame(Pdf::html('<p>A<mark>B</mark></p>')->output(), Pdf::html($css.$input)->output());
    }

    public function testLeadersIgnoreDiscardedWhitespace(): void
    {
        $css = 'p::after{white-space:discard;content:leader(dotted) "\A 1 2"}';
        [$page] = $this->pages('<p>Gate</p>', $css, self::SIZE);
        self::assertSame(['Gate....12'], array_column($page, 'text'));
    }

    public function testOptionalHyphensSurvive(): void
    {
        $css = 'p{white-space:discard;width:3ch;overflow-wrap:normal}';
        [$page] = $this->pages('<p>AB &shy; CD</p>', $css, self::SIZE);
        self::assertSame(['AB-', 'CD'], array_column($page, 'text'));
    }
}
