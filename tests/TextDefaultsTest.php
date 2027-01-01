<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class TextDefaultsTest extends PaginationTestCase
{
    public function testHeadingAndLabelsResolveTheirOwnColorCaseAndAlignment(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/text-defaults-print.html');
        self::assertIsString($html);
        $flow = Flow::read($html, new Paper());
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertSame([[['ORDER ab-17', 84, 51], ['PAID', 168, 81], ['Order closed', 0, 111]]], $this->lines($pages));
        self::assertSame(['000080', '000080', '000000'], array_column($pages[0], 'color'));
        self::assertSame([6 => '000000'], $pages[0][0]->colorChanges);
        self::assertSame('Order ab-17', $pages[0][0]->original);
        $labels = $this->labels($flow);
        self::assertSame(['CASE 17', 'end'], array_column($labels, 'text'));
        self::assertSame(['008000', '000000'], array_column($labels, 'color'));
        self::assertEquals([132, 0], array_column($labels, 'leftPx'));
        self::assertCount(1, Pdf::html($html)->papers);
    }

    #[TestWith(['color', 'navy', 'black'])]
    #[TestWith(['text-transform', 'uppercase', 'none'])]
    #[TestWith(['word-spacing', '4px', 'normal'])]
    #[TestWith(['letter-spacing', '1px', 'normal'])]
    #[TestWith(['text-indent', '12px hanging each-line', '0'])]
    #[TestWith(['white-space', 'pre-line', 'normal'])]
    #[TestWith(['white-space-collapse', 'preserve-breaks', 'collapse'])]
    #[TestWith(['line-break', 'anywhere', 'auto'])]
    #[TestWith(['text-align', 'right', 'start'])]
    #[TestWith(['text-align-all', 'center', 'left'])]
    #[TestWith(['text-align-last', 'end', 'auto'])]
    #[TestWith(['text-justify', 'inter-character', 'auto', 'text-align:justify-all;'])]
    public function testEachKeywordOverridesAnEarlierValue(string $property, string $parent, string $initial, string $extra = ''): void
    {
        $render = static fn (string $value) => Pdf::html('<style>div {'.$extra.$property.':'.$parent.'}'
            .'p {width:84px;'.$value.'}</style><div><p>a b cdefg hijk&#10;lm n</p></div>')->output();
        $inherited = $render('');
        $reset = $render($property.':'.$initial);
        self::assertNotSame($reset, $inherited);
        self::assertSame($reset, $render($property.':'.$parent.';'.$property.':InItIaL'));
        foreach (['INHERIT', 'UnSeT'] as $keyword) {
            self::assertSame($inherited, $render($property.':'.$initial.';'.$property.':'.$keyword));
            self::assertSame($inherited, $render($property.':'.$keyword.' !important;'.$property.':'.$initial));
            self::assertSame($reset, $render($property.':'.$initial.'!important;'.$property.':'.$keyword));
        }
    }

    #[TestWith(['initial'])]
    #[TestWith(['inherit'])]
    #[TestWith(['unset'])]
    public function testTheRootUsesInitialValuesIncludingAutoForLastLineAlignment(string $keyword): void
    {
        $old = 'color:navy; text-transform:uppercase; letter-spacing:1px; word-spacing:5px; text-indent:10px;'
            .'white-space:pre-line; text-align:justify-all; text-justify:none; line-break:anywhere;';
        $resets = '';
        foreach (['color', 'text-transform', 'letter-spacing', 'word-spacing', 'text-indent', 'white-space',
            'text-align', 'text-justify', 'line-break', 'direction', 'writing-mode'] as $property) {
            $resets .= $property.':'.$keyword.';';
        }
        $body = '<p style="width:96px">one&#10;two</p>';
        [[$line]] = $this->pages($body, 'html {'.$old.$resets.'text-align-all:right}', '@page {margin:0}');
        self::assertSame('one two', $line->text);
        self::assertEqualsWithDelta(28.8, $line->leftPx, 0.0001);
        self::assertSame('000000', $line->color);
        self::assertSame(0.0, $line->letterSpacingPx);
        self::assertSame(0.0, $line->wordSpacingPx);
    }

    #[TestWith(['direction', 'ltr'])]
    #[TestWith(['writing-mode', 'horizontal-tb'])]
    public function testTheCascadeKeepsInheritedValuesDistinctFromInitialValues(string $property, string $initial): void
    {
        $paper = new Paper();
        $html = '<style>div {'.$property.':'.$initial.'} p {'.$property.':inherit !important}</style>'
            .'<div><p style="'.$property.':initial">A</p><span style="'.$property.':initial; '.$property.':unset">B</span>'
            .'<span style="'.$property.':inherit; '.$property.':initial">C</span></div>';
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $styles = new Stylesheet($document, $paper);
        self::assertNull($styles->properties($document->querySelector('p'), $paper)[$property]);
        self::assertNull($styles->properties($document->querySelector('span'), $paper)[$property]);
        self::assertSame($initial, $styles->properties($document->querySelector('span:last-child'), $paper)[$property]);
    }

    public function testAlignmentLonghandsAndTheShorthandCompeteIndependently(): void
    {
        $css = 'body {text-align:center; text-align-last:right} p {width:60px; font-size:20px}'
            .'p {text-align-last:initial!important; text-align:inherit} p + p {text-align:unset!important}';
        [$lines] = $this->pages('<p>abc def</p><p>abc def</p>', $css, '@page {margin:0}');
        self::assertSame(['abc', 'def', 'abc', 'def'], array_column($lines, 'text'));
        self::assertEquals([12, 12, 12, 24], array_column($lines, 'leftPx'));
    }

    #[TestWith(['text-align:match-parent', '0.00', '18.00'])]
    #[TestWith(['text-align:inherit', '9.00', '18.00'])]
    #[TestWith(['text-align-last:match-parent', '0.00', '0.00'])]
    #[TestWith(['text-align-last:inherit', '9.00', '0.00'])]
    public function testOneRuleAlignsTheRootAndAChildInThePdf(string $rule, string $rootLast, string $childFirst): void
    {
        $html = '<style>@page {size:60px 100px; margin:0} .note {text-align:left}'
            .'html, .note {'.$rule.'} html {font:20px Courier; text-align-all:center}'
            .'div {text-align:right; text-align-last:center}</style>'
            .'<p>abc def</p><div><p class="note">ghi jkl</p></div>';
        preg_match_all('/1 0 0 1 ([\d.]+) [\d.]+ Tm /', Pdf::html($html)->output(), $lines);
        self::assertSame(['9.00', $rootLast, $childFirst, '9.00'], $lines[1]);
    }

    public function testInlineInheritanceAndResetsAcrossPreservedNewlines(): void
    {
        $css = 'p {color:green; text-transform:uppercase; white-space:pre-line}'
            .'strong {color:red; color:inherit; white-space:normal; white-space-collapse:unset}'
            .'em {color:initial; text-transform:initial; white-space:initial}';
        $body = '<p>a<strong>b&#10;c<em>d&#10;e</em>f</strong>g</p>';
        [[$first, $last]] = $this->pages($body, $css, '');
        self::assertSame('AB', $first->text);
        self::assertSame('Cd eFG', $last->text);
        self::assertSame('008000', $first->color);
        self::assertSame([1 => '000000', 4 => '008000'], $last->colorChanges);
    }

    public function testInheritedLengthsKeepTheParentFontAndPercentagesUseTheChildWidth(): void
    {
        $css = 'div {font:20px Times; text-indent:2ch; word-spacing:1ch; letter-spacing:1ch}'
            .'p {font:10px Courier; width:120px; text-indent:inherit; word-spacing:unset; letter-spacing:inherit}'
            .'div + div {text-indent:25%}';
        [[$length, $percent]] = $this->pages('<div><p>A B</p></div><div><p>C D</p></div>', $css, '@page {margin:0}');
        self::assertSame(20, $length->leftPx);
        self::assertSame(30, $percent->leftPx);
        self::assertSame(10.0, $length->wordSpacingPx);
        self::assertSame(10.0, $length->letterSpacingPx);
    }

    public function testThePageAndItsBoxesInheritFromDifferentFonts(): void
    {
        $html = '<style>html {font:20px Times; color:navy; text-transform:uppercase; letter-spacing:1ch; word-spacing:1ch}'
            .'@page {size:360px 150px; margin:40px 0; font:10px Courier; color:red; text-transform:lowercase;'
            .'word-spacing:1ch; letter-spacing:2px; @top-left {font:20px Helvetica; content:"a b";'
            .'word-spacing:initial; letter-spacing:unset; color:inherit; text-transform:inherit}'
            .'@bottom-right {font:20px Helvetica; content:"c d"; letter-spacing:inherit; word-spacing:unset}}'
            .'@page:first {color:inherit; text-transform:unset; letter-spacing:inherit}</style>';
        $flow = Flow::read($html, new Paper());
        [$top, $bottom] = $this->labels($flow);
        self::assertSame('A B', $top->text);
        self::assertSame('000080', $top->color);
        self::assertSame(0.0, $top->wordSpacingPx);
        self::assertSame(10.0, $top->letterSpacingPx);
        self::assertSame(10.0, $bottom->letterSpacingPx);
        self::assertSame(6.0, $bottom->wordSpacingPx);
        self::assertCount(1, Pdf::html($html)->papers);
    }

    public function testInheritedLabelSpacingUsesTheRootFontAndFirstSheetWidthOnEveryPage(): void
    {
        $render = static fn (string $label) => Pdf::html('<style>'
            .'html {font:20px Times; text-align:right; word-spacing:1ch; letter-spacing:1vw}'
            .'body {word-spacing:initial; letter-spacing:initial; text-align:left}'
            .'@page {size:400px 90px; margin:30px 0; font:10px Courier; word-spacing:4px; letter-spacing:6px}'
            .'@page {word-spacing:inherit; letter-spacing:unset; @top-left {content:"A B"; font:20px Courier; '.$label.'}}'
            .'@page Cover {size:200px 90px} p:first-child {page:Cover}</style><p>X</p><p>Y</p>');

        $pdf = $render('text-align:inherit; word-spacing:unset; letter-spacing:inherit');
        self::assertSame([200, 400], array_column($pdf->papers, 'printableWidthPx'));
        self::assertSame(2, substr_count($pdf->output(), '/Type /Pagination'));
        $explicit = $render('text-align:right; word-spacing:10px; letter-spacing:2px');
        self::assertSame($explicit->output(), $pdf->output());
    }

    #[TestWith(['text-align:center', 42, 0, 0])]
    #[TestWith(['text-align:justify; text-align-last:end', 84, 0, 0])]
    #[TestWith(['text-align:justify-all', 0, 84, 0])]
    #[TestWith(['text-align:justify-all; text-justify:inter-character', 0, 0, 42])]
    public function testMarginBoxesCanInheritTheRootsLastLine(string $alignment, int $left, int $word, int $letter): void
    {
        $html = '<style>html {font:20px Courier;'.$alignment.'} body {text-align:left}'
            .'@page {size:120px 90px; margin:30px 0; @top-left {content:"A B"; text-align:unset}'
            .'@bottom-right {content:"A B"; text-align:inherit}}</style>x';
        $labels = $this->labels(Flow::read($html, new Paper()));
        self::assertCount(2, $labels);
        foreach ($labels as $line) {
            self::assertEquals([$left, $word, $letter], [$line->leftPx, $line->wordSpacingPx, $line->letterSpacingPx]);
        }
        self::assertCount(1, Pdf::html($html)->papers);
    }

    #[TestWith(['span {letter-spacing:initial}'])]
    #[TestWith(['br {text-align:unset}'])]
    #[TestWith(['p {white-space:inherit wrap}'])]
    #[TestWith(['p {text-align:revert}'])]
    #[TestWith(['p {color:unset red}'])]
    #[TestWith(['@page {text-align:inherit right}'])]
    #[TestWith(['@page {line-break:unset}'])]
    #[TestWith(['@page {@top-left {text-align-last:inherit auto}}'])]
    #[TestWith(['@page {@top-left {white-space:initial}}'])]
    #[TestWith(['@page {@top-left {text-transform:revert-layer}}'])]
    public function testKeywordsDoNotExpandTheSupportedContexts(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">'.$css.'</style><p><span>Text</span><br></p>');
    }

    private function labels(Flow $flow): array
    {
        $boxes = $flow->marginsFor('', 0)['boxes'];
        $counters = ['page' => 1, 'pages' => 1];

        return iterator_to_array((new MarginLayout($flow->language))->lines($flow->paper, $boxes, $counters));
    }
}
