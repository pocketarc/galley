<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class TextVariablesTest extends TestCase
{
    private function compare(string $css, string $reference, string $html = '<p>A B C</p>'): void
    {
        $pdf = static fn (string $style) => Pdf::html('<style>'.$style.'</style>'.$html)->output();
        self::assertSame($pdf($reference), $pdf($css));
    }

    public function testVariablesSetSpacingAndIndentation(): void
    {
        $this->compare('p{--x:12px;--gap:2px;--align:right;text-indent:var(--x);letter-spacing:var(--gap);'
            .'word-spacing:calc(2px + var(--gap));text-align:var(--align)}',
            'p{text-indent:12px;letter-spacing:2px;word-spacing:4px;text-align:right}');
        $this->compare('p{--gap:4px;word-spacing:var(--gap);text-indent:calc(3 * var(--gap))}',
            'p{word-spacing:4px;text-indent:12px}');
    }

    public function testVariableIndentationUsesTheCurrentBlockWidth(): void
    {
        $this->compare(':root{--p:10%}p{width:120px;text-indent:var(--p) each-line}p+p{width:200px}',
            'p{width:120px;text-indent:12px each-line}p+p{width:200px;text-indent:20px each-line}',
            '<p>A<br>B</p><p>C<br>D</p>');
    }

    public function testTextAlignmentLonghandsCompeteWithTheShorthand(): void
    {
        $this->compare('p{--a:right;text-align:var(--a);text-align-last:var(--b,left);width:60px}',
            'p{text-align:right;text-align-last:left;width:60px}', '<p>A B C D E F G</p>');
        $this->compare('p{--a:justify-all;text-align-last:right!important;text-align:var(--a);'
            .'text-justify:var(--method,inter-character);width:72px}',
            'p{text-align:justify;text-justify:inter-character;text-align-last:right;width:72px}', '<p>one two three</p>');
        $this->compare('p{--pos:center;text-align-all:var(--pos)}', 'p{text-align:center}');
    }

    public function testWhiteSpaceAndWrappingVariablesRespectLonghandOverrides(): void
    {
        $this->compare('p{--mode:nowrap;white-space:var(--mode);white-space-collapse:var(--c,preserve)}',
            'p{white-space:pre}', '<p>A   B</p>');
        $this->compare('p{--space:preserve;--wrap:wrap;white-space:var(--space) var(--wrap);text-wrap-mode:var(--m,nowrap)}',
            'p{white-space:pre}', '<p>A  B</p>');
        $this->compare('body{white-space:pre}p{white-space:var(--missing)}', 'body{white-space:pre}', '<p>A   B</p>');
    }

    #[TestWith(['word-wrap', 'anywhere', 'overflow-wrap'])]
    #[TestWith(['overflow-wrap', 'break-word', 'overflow-wrap'])]
    #[TestWith(['word-break', 'break-all', 'word-break'])]
    #[TestWith(['line-break', 'anywhere', 'line-break'])]
    public function testVariablesControlWordAndLineBreaks(string $property, string $value, string $longhand): void
    {
        $this->compare('p{--mode:'.$value.';'.$property.':var(--mode);width:40px}',
            'p{'.$longhand.':'.$value.';width:40px}', '<p>abcdefgh</p>');
    }

    public function testVariablesSetTabStopsAndHyphenation(): void
    {
        $this->compare('p{--x:3;tab-size:var(--x);white-space:var(--mode,pre);text-wrap:var(--w,wrap)}',
            'p{tab-size:3;white-space:pre-wrap}', "<p>A\tBC</p>");
        $this->compare('p{--hy:"!";hyphens:var(--m,manual);hyphenate-character:var(--hy);width:40px}',
            'p{hyphens:manual;hyphenate-character:"!";width:40px}', '<p>ab&shy;cde</p>');
    }

    public function testMissingVariablesRestoreInheritedSpacing(): void
    {
        $this->compare('body{letter-spacing:1px;word-spacing:3px;text-indent:6px}p{letter-spacing:2px;'
            .'letter-spacing:var(--x);word-spacing:calc(1px + var(--gap));text-indent:var(--x)}',
            'body{letter-spacing:1px;word-spacing:3px;text-indent:6px}');
        $this->compare('p{--spacing:var(--spacing);word-spacing:calc(1px + var(--spacing))}', 'p{word-spacing:normal}');
    }

    public function testPageAndMarginBoxVariablesControlText(): void
    {
        $this->compare('@page{--indent:5px;--spacing:1px;text-indent:var(--indent);word-spacing:var(--spacing);'
            .'@top-left{content:"A B";letter-spacing:var(--spacing);text-transform:var(--case,lowercase)}}',
            '@page{text-indent:5px;word-spacing:1px;@top-left{content:"A B";text-transform:lowercase;letter-spacing:1px}}');
    }

    public function testVariablesSetCaseAndUnderlineOffset(): void
    {
        $this->compare('p{--case:uppercase;--off:4px;text-decoration:underline;'
            .'text-underline-offset:var(--off);text-transform:var(--case)}',
            'p{text-decoration:underline;text-underline-offset:4px;text-transform:uppercase}', '<p>abc</p>');
    }

    #[TestWith(['p{--v:20;text-indent:var(--v)%}'])]
    #[TestWith(['p{--gap:4;letter-spacing:var(--gap)px}'])]
    #[TestWith(['p{--gap:2px;word-spacing:calc(1px +var(--gap))}'])]
    #[TestWith(['p{--a:42px;text-align:var(--a)}'])]
    #[TestWith(['p{--a:preserve;white-space:var(--a) preserve}'])]
    #[TestWith(['@page{--a:2vvw;word-spacing:var(--a)}'])]
    #[TestWith(['@page{@top-left{content:"A";--a:1vw;text-indent:var(--a)}}'])]
    #[TestWith(['p{--mode:all;hyphens:var(--mode)}'])]
    #[TestWith(['@page{--a:pre;white-space:var(--a)}'])]
    public function testInvalidTextValuesFailAfterSubstitution(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>X</p>');
    }

    public function testTextVariableFeatureQueries(): void
    {
        $this->compare('@supports (letter-spacing:var(--g)) and (text-align:var(--pos)) and (text-wrap:var(--w))'
            .'{p{color:green}}@supports (word-spacing:var(gap)){p{display:none}}', 'p{color:green}');
    }

    public function testTextVariablesMatchTheReference(): void
    {
        $base = __DIR__.'/../proof/fixtures/text-variables-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['One two', '3', 'One two 3', 'NOTES'], array_column($lines, 'text'));
        self::assertEquals([28, 16, 22, 68], array_column($lines, 'leftPx'));
        self::assertEquals([4, 0, 2, 0], array_column($lines, 'wordSpacingPx'));
        self::assertEquals([0, 0, 0, 2], array_column($lines, 'letterSpacingPx'));
    }
}
