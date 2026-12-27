<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthCalculation;
use PocketArc\Galley\Css\Tokenizer;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class SizeComparisonTest extends TestCase
{
    #[TestWith(['minmax', 80, 56])]
    #[TestWith(['clamp', 24, 22])]
    public function testUpstreamLengthComparisons(string $kind, int $count, int $supported): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-values/'.$kind.'-length-computed.html');
        self::assertIsString($html);
        preg_match_all("/^test_length_equals\\('([^']+)', '([^']+)'(.*)/m", $html, $cases, PREG_SET_ORDER);
        self::assertCount($count, $cases);
        $root = ComputedFont::root([], Font::Courier);
        $paper = new Paper(200, 100, 0);
        $matched = 0;
        foreach ($cases as [, $value, $expected, $detail]) {
            $size = str_contains($detail, 'fontSize=10px') ? '10px' : '20px';
            $font = $root->child(['font-size' => [[], Length::parse($size)]], $root);
            $strings = [];
            $css = Tokenizer::prepare('height:'.$value, $strings);
            if (!str_ends_with($value, ')') || str_contains($value, '/ 1rem')) {
                $this->assertInvalid($css);
                continue;
            }
            if (preg_match('/1(cm|mm|Q|pt|ex)\b/', $value)) {
                try {
                    [[, $length]] = Declarations::parse($css);
                    $length->pixels($font, $root, 100, $paper);
                    self::fail($value);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString('whole number of pixels', $error->getMessage());
                }
                continue;
            }
            [[, $length]] = Declarations::parse($css);
            self::assertInstanceOf(LengthCalculation::class, $length);
            $reference = Length::parse($expected, viewport: true, signed: true);
            self::assertInstanceOf(Length::class, $reference);
            $pixels = $font->pixels($reference, $root, 100, $paper);
            self::assertSame($pixels, $length->pixels($font, $root, 100, $paper), $value);
            self::assertSame($pixels, $length->compute($font, $root, $paper)->pixels(100), $value);
            ++$matched;
        }
        self::assertSame($supported, $matched);
    }

    #[TestWith(['minmax-length-percent', 50, 40])]
    #[TestWith(['minmax-percentage', 14, 14])]
    public function testPercentageProductsUseOnlyTheFinalBoxWidth(string $kind, int $count, int $supported): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-values/'.$kind.'-computed.html');
        self::assertIsString($html);
        preg_match_all("/^test_math_used\\('([^']+)', '([^']+)'(.*)/m", $html, $cases, PREG_SET_ORDER);
        self::assertCount($count, $cases);
        $root = ComputedFont::root([], Font::Courier);
        $font = $root->child(['font-size' => [[], Length::parse('20px')]], $root);
        $paper = new Paper(400, 200, 0);
        $matched = 0;
        foreach ($cases as [, $value, $expected, $detail]) {
            $width = str_contains($detail, 'width=100px') ? 100 : 400;
            if (preg_match('/1(cm|mm|Q|pt|ex)\b/', $value)) {
                try {
                    [[, $length]] = Declarations::parse('margin-left:'.$value);
                    $length->compute($font, $root, $paper)->pixels($width);
                    self::fail($value);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString('whole number of pixels', $error->getMessage());
                }
                continue;
            }
            [[, $length]] = Declarations::parse('margin-left:'.$value);
            self::assertInstanceOf(LengthCalculation::class, $length);
            $extra = 0;
            if (preg_match('/^calc\((\w+) \+ 1%\)$/', $expected, $parts)) {
                $expected = $parts[1];
                $extra = intdiv($width, 100);
            }
            $reference = Length::parse($expected, percentage: true, viewport: true, signed: true);
            self::assertInstanceOf(Length::class, $reference);
            $pixels = $font->pixels($reference, $root, $width, $paper) + $extra;
            self::assertSame($pixels, $length->pixels($font, $root, $width, $paper), $value);
            self::assertSame($pixels, $length->compute($font, $root, $paper)->pixels($width), $value);
            ++$matched;
        }
        self::assertSame($supported, $matched);
    }

    #[TestWith(['minmax-length-percent', 20])]
    #[TestWith(['minmax-percentage', 48])]
    #[TestWith(['minmax-length', 48])]
    #[TestWith(['clamp-length', 23])]
    public function testInvalidUpstreamComparisons(string $kind, int $count): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-values/'.$kind.'-invalid.html');
        self::assertIsString($html);
        preg_match_all("/^test_invalid_(?:length|length_percent|percentage)\\('([^']+)'\\);/m", $html, $cases);
        self::assertCount($count, $cases[1]);
        foreach ($cases[1] as $value) {
            if (str_contains($value, '0%') && $kind === 'minmax-length') {
                [[, $length]] = Declarations::parse('height:'.$value);
                self::assertTrue($length->containsPercentage(), $value);
                continue;
            }
            $this->assertInvalid('height:'.$value);
        }
    }

    private function assertInvalid(string $css): void
    {
        try {
            Declarations::parse($css);
            self::fail($css);
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('Unsupported CSS declaration', $error->getMessage());
        }
    }

    #[TestWith(['min(50% + 2em, 75% - 1em, 2in)', 130])]
    #[TestWith(['MAX(25%, 10vw + 1em, 1lh * 3)', 72])]
    #[TestWith(['clamp(70%, 50%, 30%)', 140])]
    #[TestWith(['clamp(none, calc(100% - 3em), 50% + 1em)', 120])]
    #[TestWith(['clamp(50%, max(1lh, 3em), none)', 100])]
    #[TestWith(['min(max(50% + 2px, 110px), max(1in, 60%))', 110])]
    #[TestWith(['clamp(none, min(50% / 2, .5 * 10em), none)', 50])]
    public function testNestedComparisonsAndArithmetic(string $value, int $expected): void
    {
        $paper = new Paper(200, 100, 0);
        $html = static fn (string $width) => '<p style="font:20px/24px Courier; background:red; inline-size:'.$width.'">A</p>';
        self::assertSame(Pdf::html($html($expected.'px'), $paper)->output(), Pdf::html($html($value), $paper)->output());
    }

    public function testFractionalLengthsWrapAtTheFinalColumnWidth(): void
    {
        $path = __DIR__.'/../proof/fixtures/fractional-layout-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        [$first, $second] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertContainsEquals(new Rectangle('ffff00', 20, 20, 96, 25), $first);
        self::assertContainsEquals(new Rectangle('ffff00', 20, 20, 95, 50), $second);
        self::assertSame(['ABCDEFGH'], array_column($first, 'text'));
        self::assertSame(['ABCDEFG', 'H'], array_column($second, 'text'));
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['calc(.5px + .5px)', 1])]
    #[TestWith(['calc(1px / 2 + 1px / 2)', 1])]
    #[TestWith(['calc(1px / 3 + 1px / 3 + 1px / 3)', 1])]
    #[TestWith(['calc((1px / 7 + 2px / 7) * 7)', 3])]
    #[TestWith(['calc((1em / 3 + 1px / 3) * 3)', 17])]
    #[TestWith(['min(.5px, 0px)', 0])]
    #[TestWith(['max(1ch, 10px)', 10])]
    #[TestWith(['calc(abs(-1ch) + .4px)', 10])]
    #[TestWith(['calc(min(1ch, 10px) + max(1ch, 10px) - 1ch)', 10])]
    #[TestWith(['calc(clamp(1.25px, 1.5px, 1.75px) * 2)', 3])]
    #[TestWith(['calc(50vw + .5px)', 96])]
    #[TestWith(['calc(50% - .5px)', 95])]
    #[TestWith(['calc(1pt + 2pt)', 4])]
    #[TestWith(['calc(1mm + 2.44cm)', 96])]
    #[TestWith(['calc(0.999999999999999999px + .000000000000000001px)', 1])]
    public function testNestedFractionsResolveToWholePixels(string $value, int $expected): void
    {
        $root = ComputedFont::root([], Font::Courier);
        $paper = new Paper(191, 100, 0);
        [[, $length]] = Declarations::parse('width:'.$value);
        self::assertInstanceOf(LengthCalculation::class, $length);
        self::assertSame($expected, $length->pixels($root, $root, 191, $paper));
        self::assertSame($expected, $length->compute($root, $root, $paper)->pixels(191));
    }

    public function testFractionalProductsUseTheFinalPercentageBasis(): void
    {
        $root = ComputedFont::root([], Font::Courier);
        [[, $length]] = Declarations::parse('text-indent:calc(15% + 15%)');
        $computed = $length->length->compute($root, $root, null);
        self::assertSame(1, $computed->pixels(10, 3));
        self::assertSame(2, $computed->pixels(20, 3));
        self::assertSame(3, $computed->pixels(10));
        $this->expectException(InvalidArgumentException::class);
        $computed->pixels(11, 3);
    }

    public function testPageAndFontCalculationsKeepFractionalTerms(): void
    {
        $html = '<style>html {font:calc(1rem + 4.5px - .5px)/calc(1em + 4.25px + .75px) Courier}'
            .'@page {size:calc(239.5px + .5px) calc(90pt / 7 * 7);margin:calc(10% + .5px - .5px)}'
            .'p {border:calc(1px / 3 + 2px / 3) solid navy; padding:calc(5.5px + 2.5px)}</style><p>Paid</p>';
        $fixed = '<style>html {font:20px/25px Courier}@page {size:240px 120px;margin:12px 24px}'
            .'p {border:1px solid navy;padding:8px}</style><p>Paid</p>';
        self::assertSame(Pdf::html($fixed)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['calc(1px / 3 + 2px / 3)', 'calc(1px / 3 + .66px)'])]
    #[TestWith(['min(.5px, 0px)', 'max(.5px, 0px)'])]
    #[TestWith(['calc(1px + .000000000000000001px - .000000000000000001px)', 'calc(1px + .000000000000000001px)'])]
    public function testAbsoluteCalculationsAreCheckedEvenInInactiveRules(string $valid, string $invalid): void
    {
        $html = static fn (string $length) => '<style media="screen">p {width:'.$length.'}</style><p>X</p>';
        self::assertSame(Pdf::html('<p>X</p>')->output(), Pdf::html($html($valid))->output());
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html($invalid));
    }

    public function testComputedLengthsKeepDistinctFractionalTerms(): void
    {
        $root = ComputedFont::root([], Font::Courier);
        $keys = [];
        foreach (['calc(50% + .5px)', 'calc(50% - .5px)', 'calc(50% + .25px)', 'calc(25% + .5px)'] as $value) {
            [[, $length]] = Declarations::parse('width:'.$value);
            $key = iterator_to_array($length->compute($root, $root, null)->keys(), false);
            self::assertNotContains($key, $keys);
            $keys[] = $key;
        }
    }

    #[TestWith(['min(19200.1px, 20px)'])]
    #[TestWith(['calc(19200.1px - .1px)'])]
    #[TestWith(['calc(19200px + .1px)'])]
    #[TestWith(['calc(1px - 19201px)'])]
    public function testIntermediateLengthsStayWithinThePixelLimit(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="width:'.$value.'">X</p>');
    }

    public function testGroupedCalculationsFollowEachSheetsContentWidth(): void
    {
        $path = __DIR__.'/../proof/fixtures/grouped-calculations-';
        $html = file_get_contents($path.'print.html');
        $reference = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        [$a, $b] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['Box', 'blue'], array_column($a, 'text'));
        self::assertSame(['Box blue'], array_column($b, 'text'));
        self::assertContainsEquals(new Rectangle('ffff00', 40, 20, 90, 50), $a);
        self::assertContainsEquals(new Rectangle('ffff00', 50, 20, 110, 25), $b);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['max(10px, (2em))', 40])]
    #[TestWith(['min(120px, max(1em, 2px) + 3px)', 23])]
    #[TestWith(['calc(1px + (10% - 2px))', 19])]
    #[TestWith(['calc((80% - min(1em, 50px)) / (1 + 1))', 70])]
    #[TestWith(['calc((10px + 1em) * (3 / 2) - 5px)', 40])]
    #[TestWith(['calc(max(2, 3) * (25% - 10px) / 4)', 30])]
    #[TestWith(['calc(3 * min(50%, 60px) / 2 / 3)', 30])]
    #[TestWith(['calc(120px / (6 / 3) * .5)', 30])]
    #[TestWith(['calc(calc(75%) - (1em + (5% - 2px)))', 122])]
    #[TestWith(['calc(100% - (1em + 8px) * -2)', 256])]
    #[TestWith(['calc(50% /**/+/**/ 10px)', 110])]
    public function testGroupedNumbersAndLengthsRespectPrecedence(string $value, int $expected): void
    {
        $root = ComputedFont::root([], Font::Courier);
        $font = $root->child(['font-size' => [[], Length::parse('20px')]], $root);
        $strings = [];
        [[, $length]] = Declarations::parse(Tokenizer::prepare('width:'.$value, $strings));
        self::assertInstanceOf(LengthCalculation::class, $length);
        self::assertSame($expected, $length->pixels($font, $root, 200, null));
        self::assertSame($expected, $length->compute($font, $root, null)->pixels(200));
    }

    #[TestWith(['(20px)'])]
    #[TestWith(['calc(())'])]
    #[TestWith(['calc(2 * (1px, 2px))'])]
    #[TestWith(['calc(1px / (2 - 2))'])]
    #[TestWith(['calc(min(1px, 2px) * max(2px, 4px))'])]
    #[TestWith(['calc(1px / max(1em, 1px))'])]
    #[TestWith(['calc(2 * min(10%, 1px) + 0)'])]
    #[TestWith(['calc(1px + min(1, 2))'])]
    #[TestWith(['calc(1px + (2px + 3px)/**/- 4px)'])]
    #[TestWith(['calc(1px +/**/(2px + 3px))'])]
    #[TestWith(['calc(1px * (2 + 3) 4)'])]
    #[TestWith(['calc(1px * (2 - 3) + )'])]
    #[TestWith(['calc(1px + -(1px))'])]
    #[TestWith(['calc(max(10%, 20px) / 2'])]
    public function testInvalidNestedCalculations(string $value): void
    {
        $strings = [];
        $this->assertInvalid(Tokenizer::prepare('width:'.$value, $strings));
    }

    public function testTheTermLimitIncludesParenthesizedOperands(): void
    {
        $open = str_repeat('(', 31);
        $close = str_repeat(')', 31);
        $sum = str_repeat('1px + ', 30).'min(1px, 2px)';
        [[, $length]] = Declarations::parse('width:calc('.$open.'1px'.$close.')');
        self::assertInstanceOf(LengthCalculation::class, $length);
        [[, $length]] = Declarations::parse('width:calc(('.$sum.'))');
        self::assertInstanceOf(LengthCalculation::class, $length);
        $this->assertInvalid('width:calc(('.$open.'1px'.$close.'))');
        $this->assertInvalid('width:calc(('.$sum.') * 2)');
    }

    #[TestWith(['calc(min(100%, 51px) / 2)'])]
    #[TestWith(['calc((1em + 1px) / 2)'])]
    public function testProductsOfNestedLengthsMustResolveToWholePixels(string $width): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html('<p style="width:'.$width.'">A</p>');
    }

    public function testComparisonLimits(): void
    {
        $args = str_repeat('1px,', 31);
        $open = str_repeat('min(', 32);
        $close = str_repeat(')', 32);
        foreach (['max('.$args.'2px)', $open.'1px'.$close] as $value) {
            [[, $length]] = Declarations::parse('width:'.$value);
            self::assertInstanceOf(LengthCalculation::class, $length);
        }
        $this->assertInvalid('width:max('.$args.'1px,2px)');
        $this->assertInvalid('width:min('.$args.'1px * 2)');
        $this->assertInvalid('width:max('.$open.'1px'.$close.')');
    }

    public function testPageFontChangesCanChangeTheWinningSize(): void
    {
        $html = '<style>@page {size:200px; margin:0; font-size:20px; width:min(90%, 10em); height:max(50%, 6em)}'
            .'@page :first {font-size:14px} p+p {break-before:page}</style><p>A</p><p>B</p>';
        self::assertEquals([new Paper(140, 100, 0), new Paper(180, 120, 0)], Pdf::html($html)->papers);
    }

    public function testOneParagraphUsesDifferentBoundsOnSuccessiveSheets(): void
    {
        $path = __DIR__.'/../proof/fixtures/size-comparisons-';
        $html = file_get_contents($path.'print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Order 1042'], array_column($pages[0], 'text'));
        self::assertSame(['ready to ship'], array_column($pages[1], 'text'));
        self::assertContainsEquals(new Rectangle('ffff00', 30, 28, 120, 24), $pages[0]);
        self::assertContainsEquals(new Rectangle('ffff00', 70, 28, 180, 24), $pages[1]);
        $pdf = Pdf::html($html);
        self::assertSame([140, 280], array_column($pdf->papers, 'printableWidthPx'));
        $bytes = $pdf->output();
        self::assertSame(1, substr_count($bytes, '/S /P '));
        self::assertStringContainsString('30.00 39.00 75.00 7.50 re f', $bytes);
        self::assertStringContainsString('67.50 57.00 105.00 7.50 re f', $bytes);
    }

    #[TestWith(['width:max(80px, 50%)', 'width:80px'])]
    #[TestWith(['width:min(10px, 50% + 20px)', 'width:10px'])]
    #[TestWith(['height:clamp(20px, 50%, 20px)', 'height:20px'])]
    public function testOnlyTheChosenLengthMustResolveToWholePixels(string $css, string $fixed): void
    {
        $render = static fn (string $rule) => Pdf::html(
            '<div style="height:99px"><p style="background:navy;'.$rule.'">A</p></div>', new Paper(99, 100, 0),
        )->output();
        self::assertSame($render($fixed), $render($css));
    }

    #[TestWith(['width:calc(1em / 3 + .6666666666666666px)'])]
    #[TestWith(['width:min(80px, 50%)'])]
    #[TestWith(['width:max(10px, 50% + 20px)'])]
    #[TestWith(['height:clamp(20px, 50%, 80px)'])]
    public function testLayoutRejectsFractionalResults(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html('<div style="height:99px"><p style="'.$css.'">A</p></div>', new Paper(99, 100, 0));
    }

    #[TestWith(['@page {width:min(1vw, 100px)}'])]
    #[TestWith(['@page {@top-left {max-block-size:max(1vh, 10px)}}'])]
    #[TestWith(['p {height:clamp(1px, 2px, 3px, 4px)}'])]
    #[TestWith(['p {width:max(10px/**/+ 1px, 20px)}'])]
    #[TestWith(['p {min-width:min(1em +/**/5%, 3px)}'])]
    #[TestWith(['p {width:min(2px, max(20px, 2em)}'])]
    #[TestWith(['p {width:min(1em) max(2em)}'])]
    #[TestWith(['p {width:max(10px, (2em, 4px))}'])]
    #[TestWith(['p {width:clamp(1px, max(2em, none), none)}'])]
    #[TestWith(['p {width:min(1px, calc(2px, 3px))}'])]
    #[TestWith(['p {width:min(2px, max(1em, 2px) +3px)}'])]
    public function testUnsupportedSizeComparisons(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(str_contains($rule, '@top-left') ? 'page margin box' : 'Unsupported CSS declaration');
        Pdf::html('<style>'.$rule.'</style><p>A</p>');
    }

    public function testPercentagesInComparisonsUseTheDestinationWidth(): void
    {
        $html = '<style>@page {size:100px 40px; margin:0} @page :first {size:51px 20px}'
            .'p {inline-size:min(50% + 6px, 60px); background:red}</style>A<div><p></p><p>B</p></div>';
        [$first, $second] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame(['A'], array_column($first, 'text'));
        self::assertSame(['B'], array_column($second, 'text'));
        self::assertContainsEquals(new Rectangle('ff0000', 0, 0, 56, 20), $second);
    }
}
