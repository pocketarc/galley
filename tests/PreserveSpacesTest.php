<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PreserveSpacesTest extends PaginationTestCase
{
    private const string SIZE = '@page{size:120px 150px;margin:0}body{font:20px/25px Courier}';

    #[TestWith(['white-space:preserve-spaces'])]
    #[TestWith(['white-space:WRAP PRESERVE-SPACES'])]
    #[TestWith(['white-space:preserve-spaces nowrap'])]
    #[TestWith(['white-space:nowrap preserve-spaces'])]
    #[TestWith(['white-space-collapse:preserve-spaces'])]
    public function testEachTabAndLineFeedBecomesOneSpace(string $rule): void
    {
        $body = "<p>\tA \r\n\tB\rC\n\nD&#9;&#10;E&Tab;&NewLine;F&#13;\fG\t</p>";
        [$page] = $this->pages($body, 'p{tab-size:0;'.$rule.'}', '@page{margin:0}');
        self::assertSame([' A   B C  D  E  F  G '], array_column($page, 'text'));
        self::assertSame([], $page[0]->tabAdjustments);
    }

    public function testWrappingKeepsEachRunOfSpacesTogether(): void
    {
        $body = '<p>AB <span>&#9;&#10;</span>  CD&#10;</p>';
        $rules = 'p{white-space:preserve-spaces;width:5ch;text-align:end}';
        $pages = $this->pages($body, $rules, self::SIZE);
        self::assertSame([[['AB     ', 36, 18], ['CD ', 24, 43]]], $this->lines($pages));
    }

    #[TestWith(['white-space:preserve-spaces nowrap'])]
    #[TestWith(['white-space:nowrap;white-space-collapse:preserve-spaces'])]
    public function testNoWrapCountsTrailingSpaces(string $rule): void
    {
        $style = '<style>'.self::SIZE.'p{width:4ch;'.$rule.'}</style>';
        self::assertSame(Pdf::html($style.'<p>AB  </p>')->output(), Pdf::html($style.'<p>AB&#9;&#10;</p>')->output());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nowrap');
        Pdf::html($style.'<p>AB &#9;&#10;</p>');
    }

    public function testWhitespaceRulesCascadeAcrossSpansAndBlocks(): void
    {
        $body = '<p>A<span>&#10;&#9;B</span><i>  C&#10;D</i>  E</p>'
            .'<pre>F&#10;G</pre><pre style="white-space:inherit">H&#10;&#9;I</pre>';
        $rules = 'html{white-space:preserve-spaces}i{white-space:normal}';
        [$page] = $this->pages($body, $rules, self::SIZE);
        self::assertSame(['A  B C D  ', 'E', 'F', 'G', 'H  I'], array_column($page, 'text'));
    }

    public function testExplicitBreaksStillStartANewLine(): void
    {
        [$page] = $this->pages('<p>&#9;A&#10;B<br>C&#10;</p>', 'p{white-space:preserve-spaces}', self::SIZE);
        self::assertSame([' A B', 'C '], array_column($page, 'text'));
    }

    public function testGeneratedLineFeedsBecomeSpaces(): void
    {
        $css = 'p::before{white-space:preserve-spaces;content:"A\A \9 B "}';
        [$page] = $this->pages('<p>C</p>', $css, self::SIZE);
        self::assertSame(['A  B C'], array_column($page, 'text'));
    }

    #[TestWith([''])]
    #[TestWith(['h1::after{content:"C"}'])]
    public function testHeadingTextKeepsSpacesInBookmarks(string $after): void
    {
        $css = '@page{margin:30px;@top-left{content:string(Title)}}'
            .'h1{white-space:preserve-spaces;string-set:Title content()}'.$after;
        $pdf = Pdf::html('<style>'.$css.'</style><h1>A&#10; <span>&#9;B</span></h1>')->output();
        self::assertStringContainsString('/Title <'.bin2hex('A   B').'>', $pdf);
        self::assertStringContainsString('Tm <'.bin2hex('A B').'> Tj', $pdf);
    }

    public function testInlineInitialFollowsALineFeed(): void
    {
        $body = '<span id=a>&#10;&#9;Ada</span>';
        $css = '<style>span{white-space:preserve-spaces}</style>';
        $rule = '<style>nav::after{content:target-text("#a",first-letter)}</style>';
        self::assertSame(Pdf::html($css.'<nav>A</nav>'.$body)->output(),
            Pdf::html($css.$rule.'<nav></nav>'.$body)->output());
    }

    public function testLeadersCanPrecedeALineFeed(): void
    {
        $css = 'p::after{white-space:preserve-spaces;content:leader(dotted) "\A 12"}';
        [$page] = $this->pages('<p>Gate</p>', $css, self::SIZE);
        self::assertSame(['Gate... 12'], array_column($page, 'text'));
    }

    public function testPreservedSpacesSelectTheFirstNamedPage(): void
    {
        $html = '<style>@page a{size:120px 50px;margin:0}@page b{size:240px 50px;margin:0}'
            .'body{page:a;white-space:preserve-spaces}p{page:b}</style><body>&#10;&#9;<p>A</p>';
        $flow = Flow::read($html, new Paper());
        self::assertSame('a', $flow->firstPageName);
        [$first, $second] = iterator_to_array(TextLayout::pages($flow));
        self::assertSame(['  '], array_column($first, 'text'));
        self::assertSame(['A'], array_column($second, 'text'));
    }

    public function testPrintedSpacesMatchTheReference(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/preserve-spaces-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/preserve-spaces-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($input)->output());
    }

    #[TestWith(['white-space:preserve-spaces collapse'])]
    #[TestWith(['white-space:preserve-spaces preserve-spaces'])]
    #[TestWith(['white-space-collapse:preserve-spaces wrap'])]
    public function testConflictingWhitespaceKeywordsAreInvalid(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>p{'.$rule.'}</style><p>A</p>');
    }

    public function testSoftHyphensAndCaseChangesKeepSpaces(): void
    {
        $css = '<style>'.self::SIZE.'p{width:5ch;text-transform:uppercase}</style>';
        $body = '<p style="white-space:preserve-spaces">a&shy;b&#10;&#9;<b>c</b>&shy;de</p>';
        $expected = '<p style="white-space:pre-wrap">a&shy;b  <b>c</b>&shy;de</p>';
        self::assertSame(Pdf::html($css.$expected)->output(), Pdf::html($css.$body)->output());
    }

    public function testNoWrapCanBeOverridden(): void
    {
        $css = 'body{white-space:preserve-spaces nowrap}p{width:4ch;text-wrap-mode:wrap}';
        [$page] = $this->pages('<p>AB&#9;&#10;CD</p>', $css, self::SIZE);
        self::assertSame(['AB  ', 'CD'], array_column($page, 'text'));
    }
}
