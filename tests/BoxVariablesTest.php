<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BoxVariablesTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-variables/';

    private function compare(string $css, string $reference, string $html = '<p>X</p>'): void
    {
        $pdf = static fn (string $style) => Pdf::html('<style>'.$style.'</style>'.$html)->output();
        self::assertSame($pdf($reference), $pdf($css));
    }

    public function testWidthsAndInheritedColorFromWebPlatformTests(): void
    {
        $source = file_get_contents(self::WPT.'variable-substitution-basic.html');
        self::assertIsString($source);
        self::assertSame(1, preg_match('~<style>.*?</style>~s', $source, $css));
        $pattern = '/propertyName:"(width|color)",\s*expectedValue:"([^"]+)",\s*style:"([^"]+)"/';
        self::assertSame(4, preg_match_all($pattern, $source, $rows, PREG_SET_ORDER));
        $paper = new Paper();
        foreach ($rows as [, $property, $expected, $style]) {
            $document = HTMLDocument::createFromString('<!doctype html>'.$css[0]
                .'<section id="testArea"><div id="box" style="'.$style.'"></div></section>');
            $sheet = new Stylesheet($document, $paper);
            $area = $document->getElementById('testArea');
            $box = $document->getElementById('box');
            self::assertNotNull($area);
            self::assertNotNull($box);
            $color = $sheet->properties($area, $paper)['color'];
            $value = $sheet->properties($box, $paper, $color)[$property];
            if ($property === 'color') {
                self::assertSame(Color::parse($expected), $value);
            } else {
                self::assertSame($expected, $value.'px');
            }
        }
    }

    public function testMarginAndBorderShorthandsFromWebPlatformTests(): void
    {
        $source = file_get_contents(self::WPT.'variable-substitution-shorthands.html');
        self::assertIsString($source);
        self::assertSame(1, preg_match('~<style>.*?</style>~s', $source, $css));
        self::assertSame(1, preg_match('~<body>(.*?)<script~s', $source, $markup));
        $document = HTMLDocument::createFromString('<!doctype html>'.$css[0].$markup[1]);
        $transition = $document->getElementById('target8');
        self::assertNotNull($transition);
        $transition->remove();
        $target = $document->getElementById('target9');
        self::assertNotNull($target);
        self::assertSame(1, preg_match('/\.style\.borderLeft = "([^"]+)"/', $source, $assignment));
        // The upstream script changes the left border after the browser applies the inline styles. Append the
        // declaration to give it the same precedence.
        $target->setAttribute('style', $target->getAttribute('style').';border-left:'.$assignment[1]);

        $paper = new Paper();
        $sheet = new Stylesheet($document, $paper);
        $pattern = '/element: "(target\d+)",\s*propertyName: "([^"]+)",\s*expectedPropertyValue: "([^"]+)"/';
        self::assertSame(51, preg_match_all($pattern, $source, $rows, PREG_SET_ORDER));
        $checked = 0;
        foreach ($rows as [, $id, $property, $expected]) {
            if ($property === 'transition-duration') {
                continue;
            }
            $box = $document->getElementById($id);
            self::assertNotNull($box);
            $value = $sheet->properties($box, $paper)[$property];
            if (str_ends_with($property, '-color')) {
                self::assertSame(Color::parse($expected), $value, $id.' '.$property);
            } else {
                self::assertSame($expected, is_int($value) ? $value.'px' : $value, $id.' '.$property);
            }
            ++$checked;
        }
        self::assertSame(50, $checked);
    }

    public function testPhysicalAndLogicalSizesShareTheCascade(): void
    {
        $this->compare('p{--w:90px;--h:40px;--limit:80px;--box:border-box;box-sizing:var(--box);padding:4px;'
            .'width:20px;inline-size:var(--w);max-width:var(--limit);min-inline-size:var(--h);'
            .'block-size:var(--h);height:50px;max-block-size:var(--h);min-height:var(--h);background:navy}',
            'p{box-sizing:border-box;padding:4px;width:80px;height:40px;background:navy}');
    }

    public function testVariablesSetEachSideIndependently(): void
    {
        $this->compare('p{--pad:2px 4px 6px 8px;--gap:3px;--edge:5px;'
            .'margin:var(--gap)var(--edge);margin-inline-start:var(--pad-left,7px);'
            .'padding-right:9px!important;padding:var(--pad);padding-block-end:var(--edge);background:gold}',
            'p{margin:3px 5px 3px 7px;padding:2px 9px 5px 8px;background:gold}');
        $this->compare('p{--size:72px;--space:auto;inline-size:var(--size);margin-inline:var(--space);background:gold}',
            'p{width:72px;margin:0 auto;background:gold}');
    }

    public function testMissingVariablesResetSizesAndSpacing(): void
    {
        $this->compare('p{width:40px;min-width:64px;max-width:80px;min-height:50px;height:80px;max-height:90px;'
            .'padding:8px;margin:6px;box-sizing:border-box;box-sizing:var(--box);'
            .'inline-size:var(--w);max-width:var(--w);min-inline-size:var(--w);'
            .'height:var(--h);min-block-size:var(--h);max-height:var(--h);'
            .'margin:var(--gap);padding:var(--gap);background:lime}', 'p{background:lime}');
    }

    #[TestWith(['initial'])]
    #[TestWith(['unset'])]
    public function testInitialAndUnsetOverrideElementDefaults(string $reset): void
    {
        $this->compare('dd{margin-inline-start:'.$reset.'}ul{padding:'.$reset.'}hr{width:64px;margin:'.$reset.'}',
            'dd{margin-left:0}ul{padding:0}hr{width:64px;margin:0}',
            '<dl><dt>A</dt><dd>B</dd></dl><ul><li>C</li></ul><hr>');
        $this->compare('p{--w:60px;width:var(--w);width:'.$reset.';box-sizing:border-box;'
            .'box-sizing:'.$reset.';padding:6px;background:lime}', 'p{width:auto;padding:6px;background:lime}');
    }

    public function testPercentagesUseTheContainingBlockWidth(): void
    {
        $this->compare(':root{--gutter:5%}div{width:120px}p{padding-inline:var(--gutter);margin-block:var(--gutter)}',
            'div{width:120px}p{padding-inline:6px;margin-block:6px}', '<div><p>A</p><p>B</p></div>');
    }

    public function testVariableLengthsUseTheLocalFontSize(): void
    {
        $this->compare(':root{--space:1em;--measure:calc(10 * var(--space))}p{font-size:12px;'
            .'width:var(--measure);padding:var(--space);margin-left:calc(var(--space) + 2px);background:navy}',
            'p{font-size:12px;width:120px;padding:12px;margin-left:14px;background:navy}');
    }

    public function testVariableLengthsInGeneratedBlocks(): void
    {
        $this->compare('p{--width:64px}p::before{content:"A";display:block;--space:4px;'
            .'padding:var(--space);width:var(--width);background:gold}',
            'p::before{content:"A";display:block;padding:4px;width:64px;background:gold}');
    }

    #[TestWith(['--n:10;width:var(--n)px'])]
    #[TestWith(['--n:5;padding:var(--n)%'])]
    #[TestWith(['--m:1px;margin-inline:var(--m) var(--m) var(--m)'])]
    #[TestWith(['--w:0.5px;width:var(--w)'])]
    #[TestWith(['--n:1px;width:calc(var(--n)+ 1px)'])]
    #[TestWith(['--n:1px;width:calc(1px +var(--n))'])]
    #[TestWith(['--n:2px;padding:initial var(--n)'])]
    #[TestWith(['--n:2px;padding-unknown:var(--n)'])]
    public function testUnsupportedLengthsFailAfterVariableSubstitution(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="'.$css.'">X</p>');
    }

    public function testBlockDimensionsMatchTheReference(): void
    {
        $base = __DIR__.'/../proof/fixtures/box-variables-';
        $input = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $pdf = Pdf::html($input);
        self::assertCount(1, $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    public function testBoxSizeFeatureQueries(): void
    {
        $this->compare('@supports (inline-size:var(--w)) and (margin-block:var(--m)) and (padding:var(--p))'
            .'{p{color:navy}}@supports (width:var(w)){p{display:none}}', 'p{color:navy}');
    }
}
