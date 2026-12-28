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

final class WhiteSpaceTest extends TestCase
{
    #[TestWith(['white-space', 6, [
        'normal' => ['A B C'], 'nowrap' => ['A B C'], 'pre-line' => ['A B', 'C'],
        'pre' => ['A   B', '  C'], 'pre-wrap' => ['A   B', '  C'], 'break-spaces' => ['A   B', '  C'],
    ]])]
    #[TestWith(['white-space-collapse', 9, [
        'collapse' => ['A B C'], 'preserve-breaks' => ['A B', 'C'],
        'preserve' => ['A   B', '  C'], 'break-spaces' => ['A   B', '  C'],
        'initial' => ['A B C'], 'inherit' => ['A B', 'C'], 'unset' => ['A B', 'C'],
        'revert' => ['A B', 'C'], 'revert-layer' => ['A B', 'C'],
    ]])]
    public function testUpstreamWhiteSpaceValues(string $property, int $validCount, array $supported): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-text/parsing/'.$property;
        foreach (['valid' => $validCount, 'invalid' => 6] as $kind => $count) {
            $html = file_get_contents($path.'-'.$kind.'.html');
            self::assertIsString($html);
            preg_match_all('/test_'.$kind.'_value\("'.$property.'", "([^"]+)"/', $html, $matches);
            self::assertCount($count, $matches[1]);
            $accepted = [];
            foreach ($matches[1] as $value) {
                $css = $property.':'.$value;
                if ($kind === 'valid' && isset($supported[$value])) {
                    $input = '<body style="white-space:pre-line"><p style="'.$css.'">A   B&#10;  C</p>';
                    [$lines] = iterator_to_array(TextLayout::pages(Flow::read($input, new Paper())));
                    self::assertSame($supported[$value], array_column($lines, 'text'), $css);
                    $accepted[] = $value;
                    continue;
                }
                try {
                    Pdf::html('<style media="screen">p {'.$css.'}</style><p>A</p>');
                    self::fail($css);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString($css, $error->getMessage());
                }
            }
            self::assertEqualsCanonicalizing($kind === 'valid' ? array_keys($supported) : [], $accepted);
        }
    }

    public function testTheSecondSpanInTheUpstreamExampleDropsItsLeadingSpace(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-text/white-space/pre-line-051.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('/span#pre-line\s*\{[^}]+\}/', $html, $rule));
        self::assertSame(1, preg_match('~<div>.*?</div>~s', $html, $markup));
        $input = '<style>'.$rule[0].'</style>'.$markup[0];
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($input, new Paper())));
        self::assertSame(['AB', 'CD'], array_column($lines, 'text'));
        self::assertSame(Pdf::html('<div>AB<br>CD</div>')->output(), Pdf::html($input)->output());
    }

    public function testPreservedAndWrappedLinesOfOneAddressSpanTwoSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/pre-line-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Ada Reed', '17 Birch', 'Road'], array_column($pages[0], 'text'));
        self::assertSame(['', 'Unit 5', 'East'], array_column($pages[1], 'text'));
        $lines = array_merge(...$pages);
        self::assertEquals([60, 12, 108, 156, 84, 108], array_column($lines, 'leftPx'));
        self::assertSame([18, 43, 68, 18, 43, 68], array_column($lines, 'baselinePx'));
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
        preg_match_all('/<([0-9a-f]*)> Tj/', $pdf->output(), $text);
        self::assertSame('Ada Reed 17 Birch Road Unit 5 East', hex2bin(implode('', $text[1])));
    }

    public function testLineEndingsAreInterpretedAfterHtmlParsing(): void
    {
        $html = "<p style=\"white-space:pre-line\">\nA \r\n \t B\rC\n\nD&#10;E&#13;F&NewLine;G \n</p>";
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['', 'A', 'B', 'C', '', 'D', 'E F', 'G'], array_column($lines, 'text'));
        $expected = '<p><br>A<br>B<br>C<br><br>D<br>E F<br>G<br></p>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output());
    }

    public function testWhitespaceRulesCascadeAndInheritAcrossSpansAndBlocks(): void
    {
        $html = '<style>html {white-space:PRE-LINE} p {white-space-collapse:collapse !important}'
            .'.label {white-space-collapse:preserve-breaks; white-space:normal}'
            .'#label {white-space:normal; white-space-collapse:preserve-breaks}</style>'
            .'<div>A&#10;B<span class="label"> C&#10;D</span>&#10;E'
            .'<p style="white-space:pre-line">F&#10;G<span id="label"> H&#10;I</span> J&#10;K</p>'
            .'<span hidden>Hidden&#10;</span>L&#10;M</div>';
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['A', 'B C D', 'E', 'F G H', 'I J K', 'L', 'M'], array_column($lines, 'text'));
    }

    public function testWhitespaceInTheHeadAndAfterTheHeadDoesNotAddLinesToTheBody(): void
    {
        $html = "<html style=\"white-space:pre-line\">\n<head>\n<title>Order</title>\n</head>\n<body>A\nB</body></html>";
        $expected = '<title>Order</title><body>A<br>B</body>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output());
        $normal = str_replace('<body>', '<body style="white-space:normal">', $html);
        self::assertSame(Pdf::html('<title>Order</title>A B')->output(), Pdf::html($normal)->output());
    }

    #[TestWith(['wrap', false])]
    #[TestWith(['collapse', false])]
    #[TestWith(['collapse wrap', false])]
    #[TestWith(['wrap collapse', false])]
    #[TestWith(['preserve-breaks', true])]
    #[TestWith(['wrap preserve-breaks', true])]
    #[TestWith(["PRESERVE-BREAKS\t WRAP", true])]
    public function testShorthandWrappingValuesSetTheCollapseMode(string $value, bool $preserve): void
    {
        $input = '<body style="white-space:pre-line"><p style="white-space:'.$value.'">A&#10;B</p></body>';
        $expected = $preserve ? '<p>A<br>B</p>' : '<p>A B</p>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($input)->output());
    }

    public function testAPreservedBlankLineSelectsTheFirstNamedPageAndViewport(): void
    {
        $css = '<style>@page slip {size:120px 40px; margin:0} @page label {size:240px 40px; margin:0}'
            .'html {font-size:20px; white-space:pre-line} body {page:slip} p {page:label; margin-left:10vw}</style>';
        $input = $css.'<div><span>&#10;</span></div><p>Order</p>';
        $flow = Flow::read($input, new Paper());
        self::assertSame('slip', $flow->firstPageName);
        self::assertSame([120, 240], array_column(Pdf::html($input)->papers, 'widthPx'));
        [$first, $second] = iterator_to_array(TextLayout::pages($flow));
        self::assertSame([''], array_column($first, 'text'));
        self::assertSame(['Order'], array_column($second, 'text'));
        self::assertEquals([12], array_column($second, 'leftPx'));

        foreach (['hidden', 'style="white-space:normal"'] as $attribute) {
            $collapsed = str_replace('<span>', '<span '.$attribute.'>', $input);
            $flow = Flow::read($collapsed, new Paper());
            self::assertSame('label', $flow->firstPageName);
            self::assertSame([240], array_column(Pdf::html($collapsed)->papers, 'widthPx'));
            [$page] = iterator_to_array(TextLayout::pages($flow));
            self::assertEquals([24], array_column($page, 'leftPx'));
        }
    }

    public function testExplicitAndPreservedBreaksAgreeWhenThePageWidthChanges(): void
    {
        $css = '<style>@page {size:240px 100px; margin:0 12px} @page :first {size:144px 25px}'
            .'html {font-size:20px} p {white-space:pre-line; text-align:justify; text-align-last:end}</style>';
        $content = "<p>A B C Order 17 paid in full  \n Thank\t you<br>Next</p>";
        $reference = '<p>A B C Order 17 paid in full<br>Thank you<br>Next</p>';
        foreach ([Font::Courier, Font::TimesRoman] as $font) {
            $pdf = Pdf::html($css.$content, font: $font);
            self::assertCount(2, $pdf->papers);
            self::assertSame(Pdf::html($css.$reference, font: $font)->output(), $pdf->output());
        }
    }

    #[TestWith(['p {white-space:pre-/**/line}'])]
    #[TestWith(['p {white-space:wrap wrap}'])]
    #[TestWith(['span {white-space:normal wrap}'])]
    #[TestWith(['span {white-space-collapse:pre-line}'])]
    #[TestWith(['span {white-space-collapse:preserve-breaks wrap}'])]
    #[TestWith(['@page {white-space:pre-line}'])]
    #[TestWith(['@page {@top-left {white-space-collapse:collapse}}'])]
    public function testUnsupportedDeclarationsFailEvenInInactiveRules(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$rule.'}</style><p><span>A B</span></p>');
    }
}
