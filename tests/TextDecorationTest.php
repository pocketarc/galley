<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\PatternedLine;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class TextDecorationTest extends TestCase
{
    #[TestWith(['text-decoration-thickness', 'valid', 12])]
    #[TestWith(['text-decoration-thickness', 'invalid', 7])]
    #[TestWith(['text-decoration-thickness', 'computed', 16])]
    #[TestWith(['text-underline-offset', 'valid', 12])]
    #[TestWith(['text-underline-offset', 'invalid', 8])]
    #[TestWith(['text-underline-offset', 'computed', 15])]
    public function testUpstreamDecorationMetrics(string $name, string $kind, int $count): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-text-decor/'.$name.'-'.$kind.'.html';
        $html = file_get_contents($path);
        self::assertIsString($html);
        preg_match_all('/test_'.$kind.'_value\("'.$name.'", "([^"]+)"(?:, "([^"]+)")?\);/', $html, $cases, PREG_SET_ORDER);
        self::assertCount($count, $cases);
        foreach ($cases as $case) {
            $value = $case[1];
            if ($kind === 'invalid') {
                try {
                    Declarations::parse($name.':'.$value);
                    self::fail($value);
                } catch (InvalidArgumentException $error) {
                    self::assertNotEmpty($error->getMessage());
                }
                continue;
            }
            self::assertCount(1, Declarations::parse($name.':'.$value), $value);
            if ($kind === 'computed') {
                $actual = '<p style="font-size:16px;'.$name.':'.$value.'"><u style="font-size:20px;'.$name.':inherit">A</u></p>';
                $expected = '<p style="font-size:16px"><u style="font-size:20px;'.$name.':'.($case[2] ?? $value).'">A</u></p>';
                self::assertSame(Pdf::html($expected)->output(), Pdf::html($actual)->output(), $value);
            }
        }
    }

    #[TestWith(['text-decoration-thickness', 8])]
    #[TestWith(['text-underline-offset', 22])]
    public function testUpstreamCalculationsMatchTheReferenceDistances(string $name, int $size): void
    {
        $base = __DIR__.'/../proof/wpt/css/css-text-decor/'.$name.'-calc';
        $test = file_get_contents($base.'.html');
        $ref = file_get_contents($base.'-ref.html');
        self::assertIsString($test);
        self::assertIsString($ref);
        self::assertStringContainsString('font-size: '.$size.'px', $test);
        self::assertSame(1, preg_match('/\.ref\s*\{\s*'.$name.': ([^;]+);/', $ref, $matches));
        preg_match_all('/'.$name.': (calc\([^)]+\));/', $test, $cases);
        self::assertCount(5, $cases[1]);
        foreach ($cases[1] as $value) {
            $html = '<u style="font-size:'.$size.'px;'.$name.':'.$value.'">X</u>';
            $expected = str_replace($value, $matches[1], $html);
            self::assertSame(Pdf::html($expected)->output(), Pdf::html($html)->output(), $value);
            [[$line]] = $this->pages($html);
            [$stroke] = $line->decorations()['underline'];
            $actual = $name === 'text-underline-offset' ? $stroke->topPx - $line->baselinePx : $stroke->heightPx;
            self::assertEquals($size, $actual);
        }
    }

    public function testTheUnderlineKeepsDecoratingElementsOffsetAcrossFontChanges(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-text-decor/text-underline-offset-decorating-element.html');
        self::assertIsString($html);
        $flow = Flow::read($html, new Paper(480, 288, 48), Font::TimesRoman);
        [$lines] = iterator_to_array(TextLayout::pages($flow));
        $last = $lines[array_key_last($lines)];
        self::assertSame('foo bar', $last->text);
        self::assertSame(20, $last->fontSizePx);
        self::assertSame([4 => 40], $last->sizeChanges);
        $marks = $last->decorations()['underline'];
        self::assertCount(1, $marks);
        self::assertSame(20, $marks[0]->topPx - $last->baselinePx);
        self::assertSame(2, $marks[0]->heightPx);
        self::assertEqualsWithDelta(82.74, $marks[0]->widthPx, 0.001);
    }

    public function testMixedOffsetsAndThicknessesAtTwoFontSizes(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/calculated-decorations-print.html');
        self::assertIsString($html);
        [[$first, $second]] = $this->pages($html);
        self::assertSame([21, 57], [$first->baselinePx, $second->baselinePx]);
        self::assertEquals([new Rectangle('000080', 12, 25, 48, 3)], $first->decorations()['underline']);
        self::assertEquals([new Rectangle('000080', 12, 62, 72, 4)], $second->decorations()['underline']);
    }

    #[TestWith(['calc(10% + 1px)', 3])]
    #[TestWith(['calc(1ch / 3 - 5%)', 3])]
    #[TestWith(['calc(1px - 2px)', 1])]
    #[TestWith(['-2px', 1])]
    #[TestWith(['-10%', 1])]
    public function testTheShorthandCalculatesThicknessForEveryLine(string $value, int $expected): void
    {
        $html = '<p style="font:20px Courier;text-decoration:'.$value.' underline overline line-through rgb(0, 0, 128)">AB</p>';
        [[$line]] = $this->pages($html);
        $layers = $line->decorations();
        foreach (['underline', 'overline', 'line-through'] as $kind) {
            self::assertSame($expected, $layers[$kind][0]->heightPx);
            self::assertSame('000080', $layers[$kind][0]->color);
        }
    }

    public function testEachChildUsesTheOriginalLengthAndItsOwnPercentage(): void
    {
        $html = '<style>section {font:20px Courier; text-decoration-thickness:calc(20% - .2em);'
            .'text-underline-offset:calc(1ch / 2 - 20%)} u {text-decoration-thickness:inherit}</style>'
            .'<section><u style="font-size:10px">A</u><u style="font-size:40px">B</u></section>';
        [[$line]] = $this->pages($html);
        self::assertEquals([
            new Rectangle('000000', 48, $line->baselinePx + 4, 6, 1),
            new Rectangle('000000', 54, $line->baselinePx - 2, 24, 4),
        ], $line->decorations()['underline']);
    }

    public function testCalculatedMetricsDoNotChangeLineBreaks(): void
    {
        $html = '<style>@page {size:60px 50px; margin:0} p {font:20px Courier;'
            .'text-decoration:underline double calc(10% + .05em); text-underline-offset:calc(1lh - 1em)}</style>'
            .'<p>ABCDE FGHIJ KLMNO</p>';
        $fixed = str_replace(['calc(10% + .05em)', 'calc(1lh - 1em)'], ['3px', '5px'], $html);
        self::assertCount(2, $this->pages($html));
        self::assertSame(Pdf::html($fixed)->output(), Pdf::html($html)->output());
    }

    public static function upstreamValues(): iterable
    {
        $path = __DIR__.'/../proof/wpt/css/css-text-decor/parsing/';
        foreach (['text-decoration-line' => [67, 14], 'text-decoration' => [17, 3]] as $name => [$valid, $invalid]) {
            foreach (['valid' => $valid, 'invalid' => $invalid] as $kind => $count) {
                $html = file_get_contents($path.$name.'-'.$kind.'.html');
                self::assertIsString($html);
                preg_match_all('/test_'.$kind.'_value\("'.$name.'", "([^"]+)"/', $html, $cases);
                self::assertCount($count, $cases[1]);
                foreach ($cases[1] as $value) {
                    $supported = $kind === 'valid' && !str_contains($value, 'rgba');
                    yield $name.' '.$value => [$name, $value, $supported];
                }
            }
        }
    }

    #[DataProvider('upstreamValues')]
    public function testUpstreamDecorations(string $name, string $value, bool $supported): void
    {
        if (!$supported) {
            $this->expectException(InvalidArgumentException::class);
        }
        [[$line]] = $this->pages('<p style="'.$name.':'.$value.'">A</p>');
        $decorations = $line->decorations();
        if ($value === 'spelling-error' || $value === 'grammar-error') {
            $color = $value === 'spelling-error' ? 'ff0000' : '008000';
            self::assertSame(['underline'], array_keys($decorations));
            self::assertCount(1, $decorations['underline']);
            [$wave] = $decorations['underline'];
            self::assertInstanceOf(PatternedLine::class, $wave);
            self::assertSame('wavy', $wave->style);
            self::assertSame($color, $wave->bounds->color);
            self::assertEqualsWithDelta(2.4, $wave->bounds->heightPx, 0.001);

            return;
        }
        $expected = array_intersect(['underline', 'overline', 'line-through'], explode(' ', $value));
        self::assertEqualsCanonicalizing(array_values($expected), array_keys($decorations));
        $color = match (true) {
            str_contains($value, 'red') => 'ff0000',
            str_contains($value, 'green') => '008000',
            default => '000000',
        };
        $thickness = match ($value) {
            'line-through 20px' => 20,
            'overline 3em' => 48,
            default => 0.8,
        };
        foreach ($decorations as $rectangles) {
            self::assertCount(str_contains($value, 'double') ? 2 : 1, $rectangles);
            foreach ($rectangles as $rectangle) {
                if (str_contains($value, 'dashed')) {
                    self::assertInstanceOf(PatternedLine::class, $rectangle);
                    self::assertSame('dashed', $rectangle->style);
                    $rectangle = $rectangle->bounds;
                }
                self::assertSame($color, $rectangle->color);
                self::assertSame($thickness, $rectangle->heightPx);
            }
        }
    }

    public function testUpstreamStyleValuesSelectTheExpectedStrokes(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-text-decor/parsing/text-decoration-style-values.json';
        $json = file_get_contents($path);
        self::assertIsString($json);
        $cases = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([5, 2], array_values(array_map('count', $cases)));
        foreach ($cases as $source => $values) {
            foreach ($values as $style) {
                $html = '<p><u style="text-decoration-style:'.$style.'">A</u></p>';
                if ($source === 'text-decoration-style-invalid.html') {
                    try {
                        Pdf::html($html);
                        self::fail($style);
                    } catch (InvalidArgumentException $error) {
                        self::assertStringContainsString('text-decoration-style:'.$style, $error->getMessage());
                    }
                    continue;
                }
                [[$line]] = $this->pages($html);
                $strokes = $line->decorations()['underline'];
                self::assertCount($style === 'double' ? 2 : 1, $strokes);
                if (in_array($style, ['dashed', 'dotted', 'wavy'], true)) {
                    self::assertInstanceOf(PatternedLine::class, $strokes[0]);
                    self::assertSame($style, $strokes[0]->style);
                } else {
                    self::assertContainsOnlyInstancesOf(Rectangle::class, $strokes);
                }
            }
        }
    }

    public function testEachWrappedLineStartsANewDashPatternAndKeepsItAcrossColorChanges(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/dashed-underline-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html);
        self::assertCount(1, $pages);
        self::assertSame(['ABCDEFGHIJ', 'KLMNOPQRST'], array_column($pages[0], 'text'));
        foreach ($pages[0] as $index => $line) {
            self::assertEquals([new PatternedLine(new Rectangle('000080', 0, 15 + 20 * $index, 60, 2), 'dashed')],
                $line->decorations()['underline']);
        }
        $pdf = Pdf::html($html)->output();
        self::assertSame(2, substr_count($pdf, '1.500000 w 0 J [4.500000] 0 d'));
        self::assertSame(2, substr_count($pdf, '0.000000 0.000000 0.501961 RG'));
        self::assertSame(2, substr_count($pdf, ' re W n'));
        self::assertSame(1, substr_count($pdf, '/S /P '));
    }

    #[TestWith(['ABCDE', 2, '1.500000', '3.000000', '0.750000', '22.500000', '33.750000'])]
    #[TestWith(['ABCDE', 4, '3.000000', '6.000000', '2.250000', '21.750000', '33.000000'])]
    #[TestWith(['A', 12, '4.500000', '9.000000', '2.250000', '4.500000', '30.000000'])]
    public function testDotsFitBetweenBothEndsOfTheText(
        string $text, int $size, string $diameter, string $step, string $start, string $end, string $y,
    ): void {
        $html = '<style>@page {size:120px 60px; margin:0} p {font:10px/20px Courier;'
            .'text-decoration:underline dotted '.$size.'px navy}</style><p>'.$text.'</p>';
        self::assertStringContainsString("{$diameter} w 1 J [0 {$step}] 0 d\n{$start} {$y} m {$end} {$y} l S",
            Pdf::html($html)->output());
    }

    public function testPatternChangesAndStrikethroughRespectPaintOrder(): void
    {
        $html = '<style>p {text-decoration-style:dotted} u {text-decoration-style:inherit}'
            .'del {text-decoration-style:dashed}</style><p><u>A</u><u style="text-decoration-style:dashed">B</u>'
            .'<del>C</del></p>';
        [[$line]] = $this->pages($html);
        self::assertSame(['dotted', 'dashed'], array_column($line->decorations()['underline'], 'style'));
        $pdf = Pdf::html($html)->output();
        self::assertSame(3, substr_count($pdf, ' l S'));
        self::assertMatchesRegularExpression('~1 J .*?0 J .*?/P << /MCID 0 >> BDC.*?ET\nEMC\n/Artifact BMC.*?0 J ~s', $pdf);
    }

    public function testALongUnderlineUsesOnePdfStroke(): void
    {
        $html = '<style>@page {size:18000px 80px; margin:0} p {font:10px Courier;'
            .'text-decoration:underline dotted}</style><p>'.str_repeat('A', 3000).'</p>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, ' l S'));
        self::assertSame(1, substr_count($pdf, '1 J [0 0.750000] 0 d'));
    }

    public function testWavesSpanColorChangesAndRestartAtThePageBreak(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/wavy-overline-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html);
        self::assertCount(2, $pages);
        foreach (['ABCDE', 'FGHIJ'] as $index => $text) {
            self::assertSame([$text], array_column($pages[$index], 'text'));
            self::assertSame(26, $pages[$index][0]->baselinePx);
            self::assertEquals([
                'overline' => [new PatternedLine(new Rectangle('000080', 0, 2, 60, 9), 'wavy')],
            ], $pages[$index][0]->decorations());
        }

        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/Subtype /Form'));
        self::assertSame(1, substr_count($pdf, '/S /H2 '));
        self::assertStringContainsString('/Title <'.bin2hex('ABCDEFGHIJ').'>', $pdf);
        self::assertSame(2, substr_count($pdf, "0.000000 0.000000 0.501961 RG\n2.250000 0 0 2.250000 0.000000 21.750000 cm\n/Wave Do"));
        self::assertStringContainsString('1 2.5 2 .5 3 .5 c 4 .5 5 2.5 6 2.5 c', $pdf);
    }

    public function testShortWavesStopAtTheEdgeOfTheTextAndStrikesStayCentered(): void
    {
        $html = '<style>@page {size:100px 60px; margin:0} p {font:10px/20px Courier; text-decoration-style:wavy}'
            .'u {text-decoration-style:inherit; text-decoration-thickness:4px}'
            .'del {text-decoration:line-through red wavy}</style><p>A<u>B</u><del>C</del></p>';
        [[$line]] = $this->pages($html);
        self::assertEquals([
            'underline' => [new PatternedLine(new Rectangle('000000', 6, 14, 6, 12), 'wavy')],
            'line-through' => [new PatternedLine(new Rectangle('ff0000', 12, 9.5, 6, 1.5), 'wavy')],
        ], $line->decorations());
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('4.500000 25.500000 4.500000 9.000000 re W n', $pdf);
        self::assertMatchesRegularExpression('~/Wave Do.*?BT.*?ET.*?1.000000 0.000000 0.000000 RG.*?/Wave Do~s', $pdf);
    }

    public function testLongWavyLinesReuseTheSameDrawing(): void
    {
        $html = '<style>@page {size:18000px 80px; margin:0} p {font:10px Courier;'
            .'text-decoration:underline wavy}</style><p>'.str_repeat('A', 3000).'</p>';
        $plain = Pdf::html(str_replace('underline wavy', 'underline', $html))->output();
        self::assertStringNotContainsString('/XObject', $plain);
        $pdf = Pdf::html($html)->output();
        self::assertSame(375, substr_count($pdf, '/Wave Do'));
        self::assertSame(1, substr_count($pdf, '/Subtype /Form'));
        self::assertLessThan(12000, strlen($pdf) - strlen($plain));
    }

    public function testTheHeadingKeepsBothLinesAcrossThePageBreak(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/text-decoration-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html);
        self::assertCount(2, $pages);
        foreach (['ABCDE', 'FGHIJ'] as $index => $text) {
            self::assertSame([$text], array_column($pages[$index], 'text'));
            self::assertEquals([
                'underline' => [new Rectangle('000080', 0, 20, 60, 1)],
                'overline' => [new Rectangle('000080', 0, 2, 60, 1)],
            ], $pages[$index][0]->decorations());
        }
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/S /H2 '));
        self::assertStringContainsString('/Title <'.bin2hex('ABCDEFGHIJ').'>', $pdf);
    }

    public function testDoubleLinesKeepTheirPositionsWhenABoldWordSpansTwoPages(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/double-decoration-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html);
        self::assertCount(2, $pages);
        foreach (['ABCDE', 'FGHIJ'] as $page => $text) {
            self::assertSame([$text], array_column($pages[$page], 'text'));
            $line = $pages[$page][0];
            self::assertSame(24, $line->baselinePx);
            self::assertEquals([
                'overline' => [new Rectangle('000080', 0, 6, 60, 1), new Rectangle('000080', 0, 8, 60, 1)],
                'underline' => [new Rectangle('000080', 0, 26, 60, 1), new Rectangle('000080', 0, 28, 60, 1)],
            ], $line->decorations());
        }
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/S /H2 '));
        self::assertStringContainsString('/Title <'.bin2hex('ABCDEFGHIJ').'>', $pdf);
        foreach (['21.75', '20.25', '6.75', '5.25'] as $bottom) {
            self::assertSame(2, substr_count($pdf, "0.00 {$bottom} 45.00 0.75 re f"));
        }
    }

    public function testThicknessAndOffsetApplyToBothStrokesAroundRaisedText(): void
    {
        $html = '<style>@page {margin:0} p {font:20px/30px Courier}'
            .'span {vertical-align:3px; text-decoration:underline overline line-through double 10%;'
            .' text-underline-offset:4px}</style><p>A<span>BC</span>D</p>';
        [[$line]] = $this->pages($html);
        $baseline = $line->baselinePx - 3;
        foreach (['underline' => 4, 'overline' => -21, 'line-through' => -8.5] as $kind => $offset) {
            self::assertEquals([
                new Rectangle('000000', 12, $baseline + $offset, 24, 2),
                new Rectangle('000000', 12, $baseline + $offset + 4, 24, 2),
            ], $line->decorations()[$kind]);
        }
    }

    public function testTheDecorationStyleCanBeInheritedWithoutAParentLine(): void
    {
        $html = '<style>p {font:20px Courier; text-decoration-style:double} ins {text-decoration-style:inherit}'
            .'u {text-decoration-style:double; text-decoration:underline}</style>'
            .'<p><ins>A</ins><u>B</u><ins>C</ins></p>';
        [[$line]] = $this->pages($html);
        $strokes = $line->decorations()['underline'];
        self::assertEquals([48, 48, 60, 72, 72], array_column($strokes, 'leftPx'));
        self::assertEquals([68, 70, 68, 68, 70], array_column($strokes, 'topPx'));
        self::assertEquals([12, 12, 12, 12, 12], array_column($strokes, 'widthPx'));
    }

    public function testDoubleStrikethroughUsesTheNestedBlockFontAndPrintsAboveTheText(): void
    {
        $html = '<section style="text-decoration:line-through double red"><p style="font-size:20px">A</p></section>';
        [[$line]] = $this->pages($html);
        self::assertEquals([
            new Rectangle('ff0000', 48, 59, 12, 1),
            new Rectangle('ff0000', 48, 61, 12, 1),
        ], $line->decorations()['line-through']);
        $pdf = Pdf::html($html)->output();
        self::assertSame(2, substr_count($pdf, '/Artifact BMC'));
        self::assertStringContainsString("ET\nEMC\n/Artifact BMC", $pdf);
    }

    #[TestWith(['u', 'underline'])]
    #[TestWith(['ins', 'underline'])]
    #[TestWith(['s', 'line-through'])]
    #[TestWith(['del', 'line-through'])]
    public function testElementDefaultsCanBeOverridden(string $tag, string $kind): void
    {
        $html = '<p>A<'.$tag.'>B</'.$tag.'>C</p>';
        [[$line]] = $this->pages($html);
        self::assertSame([$kind], array_keys($line->decorations()));
        self::assertEqualsWithDelta(9.6, $line->decorations()[$kind][0]->widthPx, 0.001);
        foreach (['none', 'initial', 'unset', 'inherit', 'solid red'] as $reset) {
            $styled = '<style>'.$tag.' {text-decoration:'.$reset.'}</style>'.$html;
            self::assertSame(Pdf::html('<p>ABC</p>')->output(), Pdf::html($styled)->output());
        }
    }

    public function testTheShorthandResetsMissingPartsAndHonorsImportant(): void
    {
        $html = '<style>p {color:navy; text-decoration-color:red; text-decoration: UNDERLINE solid}'
            .'p.special {text-decoration:rgb(0 128 0) line-through overline auto!important;'
            .'text-decoration-color:red; text-decoration-line:none}</style><p>A</p><p class=special>B</p>';
        [[$first, $second]] = $this->pages($html);
        self::assertSame('000080', $first->decorations()['underline'][0]->color);
        self::assertCount(2, $second->decorations());
        self::assertSame('008000', $second->decorations()['line-through'][0]->color);
        self::assertSame('008000', $second->decorations()['overline'][0]->color);
    }

    public function testPropagationDoesNotShareTheParentsComputedProperties(): void
    {
        $html = '<html style="text-decoration:underline; color:navy"><section style="color:red">'
            .'<p style="text-decoration:none">A<span style="text-decoration:inherit">B</span>'
            .'<s style="color:green">C</s>D</p></section>';
        [[$line]] = $this->pages($html);
        $lines = $line->decorations();
        self::assertCount(1, $lines['underline']);
        self::assertSame('000080', $lines['underline'][0]->color);
        self::assertEqualsWithDelta(38.4, $lines['underline'][0]->widthPx, 0.001);
        self::assertSame('008000', $lines['line-through'][0]->color);
        self::assertEqualsWithDelta(67.2, $lines['line-through'][0]->leftPx, 0.001);
    }

    public function testExplicitInheritanceResolvesCurrentColorOnTheChild(): void
    {
        $html = '<p style="color:navy; text-decoration:underline">A'
            .'<span style="color:green; text-decoration:inherit">B</span>C</p>'
            .'<p style="text-decoration-color:red"><u style="text-decoration-color:inherit">D</u></p>';
        [[$first, $second]] = $this->pages($html);
        $lines = $first->decorations()['underline'];
        self::assertSame(['000080', '008000'], array_column($lines, 'color'));
        self::assertEqualsWithDelta(28.8, $lines[0]->widthPx, 0.001);
        self::assertEqualsWithDelta(9.6, $lines[1]->widthPx, 0.001);
        self::assertSame('ff0000', $second->decorations()['underline'][0]->color);
    }

    public function testDecorationsUseTheFinalFontsAndSpacingAfterCollapse(): void
    {
        $html = '<p style="font:20px/25px Times; letter-spacing:2px; word-spacing:3px">'
            .'0<u>0<code>AB</code>   <span>  0</span></u>0</p>';
        [[$line]] = $this->pages($html);
        self::assertSame('00AB 00', $line->text);
        self::assertEquals([new Rectangle('000000', 60, 68, 60, 1)], $line->decorations()['underline']);
    }

    public function testJustificationAndAlignmentSetTheEndsOfTheLines(): void
    {
        $html = '<style>p {font:20px/25px Courier; width:80px; text-align:justify-all}'
            .'p + p {text-justify:inter-character} p:last-child {text-align:right}</style>'
            .'<p><u> A B </u></p><p><s>AB</s></p><p><ins>XY</ins></p>';
        [[$first, $second, $third]] = $this->pages($html);
        self::assertEquals([new Rectangle('000000', 48, 68, 80, 1)], $first->decorations()['underline']);
        self::assertEquals([new Rectangle('000000', 48, 85, 80, 1)], $second->decorations()['line-through']);
        self::assertEquals([new Rectangle('000000', 104, 118, 24, 1)], $third->decorations()['underline']);
    }

    public function testCoverReflowContinuesAndEndsTheDecorationWithinTheWord(): void
    {
        $html = '<style>@page {size:60px 30px; margin:0} @page :first {size:72px 30px}'
            .'p {font:20px/25px Courier}</style><p>A<u>BCDEFGHIJ</u>K</p>';
        $pages = $this->pages($html);
        self::assertCount(2, $pages);
        [[$first], [$second]] = $pages;
        self::assertSame(['ABCDEF', 'GHIJK'], [$first->text, $second->text]);
        self::assertEquals([new Rectangle('000000', 12, 20, 60, 1)], $first->decorations()['underline']);
        self::assertEquals([new Rectangle('000000', 0, 20, 48, 1)], $second->decorations()['underline']);
    }

    public function testCollapsedAndHiddenTextAddNoInk(): void
    {
        $html = '<p><u>  </u>ABC<s hidden>X</s><del>  </del></p><p><ins><br></ins></p>';
        self::assertSame(Pdf::html('<p>ABC</p><p><br></p>')->output(), Pdf::html($html)->output());
    }

    public function testDecorativeInkStaysOutsideTheTaggedTextInPaintOrder(): void
    {
        $html = '<p style="text-decoration:overline navy"><del style="text-decoration-color:red">'
            .'<u style="color:green; text-transform:uppercase" lang="fr">livre</u></del></p>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(3, substr_count($pdf, '/Artifact BMC'));
        self::assertSame(1, substr_count($pdf, ' Tj'));
        self::assertStringContainsString('/ToUnicode ', $pdf);
        self::assertMatchesRegularExpression('~/Artifact BMC\nq\n0.000000 0.501961 0.000000 rg.*'
            .'/Artifact BMC\nq\n0.000000 0.000000 0.501961 rg.*/P << /MCID 0 >> BDC\nBT.*'
            .'/Span << /Lang \(fr\) >> BDC.*<4c49565245> Tj.*ET\nEMC\n/Artifact BMC\nq\n1.000000 0.000000 0.000000 rg~s', $pdf);
    }

    #[TestWith(['text-decoration:underline solid solid'])]
    #[TestWith(['text-decoration:underline auto auto'])]
    #[TestWith(['text-decoration:underline none'])]
    #[TestWith(['text-decoration:inherit red'])]
    #[TestWith(['text-decoration:underline wavy dashed'])]
    #[TestWith(['text-decoration-line:solid'])]
    #[TestWith(['text-decoration-color:underline'])]
    #[TestWith(['text-decoration-style:double solid'])]
    #[TestWith(['text-decoration:double underline solid'])]
    #[TestWith(['text-decoration-thickness:1px 2px'])]
    #[TestWith(['text-decoration-thickness:--2px'])]
    #[TestWith(['text-decoration:underline calc(10% + 1px) 4px'])]
    #[TestWith(['text-decoration:underline calc(1 + 2)'])]
    #[TestWith(['text-decoration-thickness:calc(1em +/**/1px)'])]
    #[TestWith(['text-decoration:calc(1px/**/+ 5%) underline'])]
    #[TestWith(['text-underline-offset:calc(1em / 0)'])]
    #[TestWith(['text-underline-offset:calc(0 + 1em)'])]
    #[TestWith(['text-decoration:underline 2px auto'])]
    #[TestWith(['text-decoration:from-font 4%'])]
    #[TestWith(['text-underline-offset:from-font'])]
    #[TestWith(['text-underline-offset:1px 2px'])]
    #[TestWith(['text-underline-offset:--1em'])]
    #[TestWith(['text-decoration-unknown:initial'])]
    public function testUnsupportedDeclarationsFailEvenInScreenRules(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p {'.$css.'}</style><p>Text</p>');
    }

    #[TestWith(['@page {text-decoration:underline}'])]
    #[TestWith(['@page {text-decoration-line:underline}'])]
    public function testDecorationLinesAreInvalidDirectlyOnThePage(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style>');
    }

    public function testInheritedPercentageMetricsScaleWithEachParagraph(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/decoration-metrics-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html);
        self::assertCount(1, $pages);
        self::assertSame(['FARE', 'PASS'], array_column($pages[0], 'text'));
        self::assertSame([21, 57], array_column($pages[0], 'baselinePx'));
        self::assertEquals([new Rectangle('000080', 12, 25, 48, 2)], $pages[0][0]->decorations()['underline']);
        self::assertEquals([new Rectangle('000080', 12, 63, 72, 3)], $pages[0][1]->decorations()['underline']);
    }

    #[TestWith(['0.1em', '0.2em', 2, 4])]
    #[TestWith(['10%', '20%', 3, 6])]
    #[TestWith(['+10%', '-20%', 3, -6])]
    #[TestWith(['0', '0', 1, 0])]
    #[TestWith(['2px', '-.25rem', 2, -4])]
    #[TestWith(['1.5pt', '+3pt', 2, 4])]
    #[TestWith(['2vw', '5vh', 2, 5])]
    #[TestWith(['0.1lh', '0.2lh', 2, 4])]
    public function testExplicitThicknessAndImplicitOffsetInheritance(
        string $thickness,
        string $offset,
        int $height,
        int $shift,
    ): void {
        $html = '<style>@page {size:100px; margin:0} section {font:20px/20px Courier;'
            .'text-decoration-thickness:'.$thickness.'; text-underline-offset:'.$offset.'}'
            .'p {font-size:30px; text-decoration-line:underline; text-decoration-thickness:inherit}</style>'
            .'<section><p>AB</p></section>';
        [[$line]] = $this->pages($html);
        self::assertEquals([new Rectangle('000000', 0, $line->baselinePx + $shift, 36, $height)],
            $line->decorations()['underline']);
    }

    public function testAutomaticMetricsFollowThePrintedFontSizeForAllBuiltInFaces(): void
    {
        foreach (Font::cases() as $font) {
            $html = '<html style="text-decoration:from-font underline"><p style="font-size:40px">A</p>';
            [[$line]] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(), $font)));
            [$underline] = $line->decorations()['underline'];
            self::assertEquals(2, $underline->heightPx);
            self::assertEquals(4, $underline->topPx - $line->baselinePx);
            self::assertSame(Pdf::html(str_replace('from-font', 'auto', $html), font: $font)->output(),
                Pdf::html($html, font: $font)->output());
        }
    }

    public function testShorthandResetsThicknessButPreservesTheSeparateOffset(): void
    {
        $html = '<style>body {font:20px/25px Courier; text-underline-offset:7px}'
            .'p {text-decoration-thickness:5px; text-decoration:underline}'
            .'p + p {text-underline-offset:initial; text-decoration-thickness:3px}'
            .'p:last-child {text-underline-offset:unset; text-decoration-thickness:unset}</style>'
            .'<p>A</p><p>B</p><p>C</p>';
        [[$first, $second, $third]] = $this->pages($html);
        self::assertEquals([new Rectangle('000000', 48, 73, 12, 1)], $first->decorations()['underline']);
        self::assertEquals([new Rectangle('000000', 48, 93, 12, 3)], $second->decorations()['underline']);
        self::assertEquals([new Rectangle('000000', 48, 123, 12, 1)], $third->decorations()['underline']);
    }

    public function testShortNestedLinePaintsOverTheUnbrokenOuterLine(): void
    {
        $html = '<style>p {font:20px/25px Courier; text-decoration:navy underline 4px}'
            .'u {text-decoration:1px green underline; text-underline-offset:3px}</style><p>A<u>B</u>C</p>';
        [[$line]] = $this->pages($html);
        self::assertEquals([
            new Rectangle('000080', 48, 68, 36, 4),
            new Rectangle('008000', 60, 69, 12, 1),
        ], $line->decorations()['underline']);
        self::assertMatchesRegularExpression('~36.00 738.00 27.00 3.00 re f.*45.00 739.50 9.00 0.75 re f.*BT~s',
            Pdf::html($html)->output());
    }

    public function testUnderlineOffsetLeavesOtherLinesInPlace(): void
    {
        $html = '<p style="font:20px/25px Courier; text-decoration:4px underline overline line-through;'
            .'text-underline-offset:-3px">A</p>';
        [[$line]] = $this->pages($html);
        $layers = $line->decorations();
        self::assertEquals([new Rectangle('000000', 48, 63, 12, 4)], $layers['underline']);
        self::assertEquals([new Rectangle('000000', 48, 47, 12, 4)], $layers['overline']);
        self::assertEquals([new Rectangle('000000', 48, 58.5, 12, 4)], $layers['line-through']);
    }

    #[TestWith(['text-underline-offset:calc(1% + 2px)'])]
    #[TestWith(['text-decoration:underline calc(0.1em + 2px)'])]
    #[TestWith(['text-underline-offset:1%'])]
    #[TestWith(['text-underline-offset:-0.5px'])]
    #[TestWith(['text-decoration-thickness:10%'])]
    #[TestWith(['text-decoration-thickness:0.1em'])]
    public function testExplicitMetricsRequireWholePixels(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html('<u style="'.$css.'">A</u>');
    }

    private function pages(string $html): array
    {
        return iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
    }
}
