<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class BlockWidthTest extends TestCase
{
    private function upstreamValues(string $property, string $kind, int $count): array
    {
        $path = __DIR__.'/../proof/wpt/css/css-sizing/parsing/'.$property.'-'.$kind.'.html';
        $html = file_get_contents($path);
        self::assertIsString($html);
        preg_match_all('/test_'.$kind.'_value\("'.$property.'", "([^"]+)"/', $html, $matches);
        self::assertCount($count, $matches[1]);

        return $matches[1];
    }

    #[TestWith(['min-width', 'auto', 11])]
    #[TestWith(['max-width', 'none', 4])]
    public function testUpstreamWidthLimits(string $property, string $reset, int $invalidCount): void
    {
        $valid = $this->upstreamValues($property, 'valid', 10);
        $invalid = $this->upstreamValues($property, 'invalid', $invalidCount);
        self::assertContains($reset, $valid);
        self::assertSame([[$property, null, false]], Declarations::parse($property.': '.$reset));
        $pixels = ['0' => 0, '10%' => 20, '0.5em' => 8];
        $lengths = array_intersect($valid, array_keys($pixels));
        self::assertCount(3, $lengths);
        foreach ($lengths as $value) {
            [[$name, $length]] = Declarations::parse($property.': '.$value);
            self::assertSame($property, $name);
            self::assertInstanceOf(Length::class, $length);
            self::assertSame($pixels[$value], $length->resolve(percentOf: 200));
        }
        foreach ([...$invalid, ...array_diff($valid, $lengths, [$reset])] as $value) {
            try {
                Declarations::parse($property.': '.$value);
                self::fail($value);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString($value, $error->getMessage());
            }
        }
    }

    public function testOneParagraphUsesTheMinimumOnTheCoverAndTheMaximumOnPageTwo(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/width-limits-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Order 1042'], array_column($pages[0], 'text'));
        self::assertSame(['paid in full'], array_column($pages[1], 'text'));
        self::assertContainsEquals(new Rectangle('ffff00', 12, 5, 144, 25), $pages[0]);
        self::assertContainsEquals(new Rectangle('ffff00', 12, 5, 168, 25), $pages[1]);
        self::assertSame(1, substr_count(Pdf::html($html)->output(), '/S /P '));
    }

    #[TestWith(['max-width:50%', 100])]
    #[TestWith(['box-sizing:border-box; max-width:50%', 84])]
    #[TestWith(['box-sizing:border-box; max-width:100%', 174])]
    #[TestWith(['width:120%; max-width:87%', 174])]
    #[TestWith(['width:1px; min-width:25%', 50])]
    #[TestWith(['box-sizing:border-box; width:1px; min-width:25%', 34])]
    #[TestWith(['width:40%; min-width:60%; max-width:50%', 120])]
    #[TestWith(['box-sizing:border-box; width:0; min-width:125px; max-width:1px', 109])]
    #[TestWith(['width:50px; min-width:6em; max-width:1in', 96])]
    #[TestWith(['max-width:50vw', 110])]
    public function testWidthLimitsApplyBeforeCheckingFit(string $limits, int $content): void
    {
        $style = '<style>div { width:200px }'
            .'p { margin:0 5px; padding:0 6px; border:2px solid; text-align:right }</style>';
        $paper = new Paper(220, 120, 0);
        $html = static fn (string $rule) => $style.'<div><p style="'.$rule.'">123456789012345</p></div>';
        $expected = Pdf::html($html('width:'.$content.'px'), $paper)->output();
        self::assertSame($expected, Pdf::html($html($limits), $paper)->output());
    }

    public function testWidthLimitsCascadeIndependentlyAndDoNotPassToChildren(): void
    {
        $html = '<style>body { max-width:80% } div { width:20%; min-width:75% !important }'
            .'p { width:50% } p:first-of-type { min-width:100%; max-width:25% }</style>'
            .'<div style="min-width:1px"><p style="MIN-WIDTH:AUTO; MAX-WIDTH:NONE">123456789</p><p>123456789</p></div>';
        $reference = '<body style="width:160px"><div style="width:120px">'
            .'<p style="width:60px">123456789</p><p style="width:60px">123456789</p></div>';
        $paper = new Paper(200, 100, 0);
        self::assertSame(Pdf::html($reference, $paper)->output(), Pdf::html($html, $paper)->output());
    }

    public function testPercentageLimitsUseTheParentContentWidthOnEachSheet(): void
    {
        $html = '<style>@page { size:220px 40px; margin:0 } @page :first { size:120px 20px }'
            .'div { padding:0 10px } p { width:10px; min-width:50%; background:red }</style>'
            .'<div><p>123456789012345</p></div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        $text = array_map(static fn (array $page) => array_column($page, 'text'), $pages);
        self::assertSame([['12345'], ['6789012345']], $text);
        self::assertContainsEquals(new Rectangle('ff0000', 10, 0, 50, 20), $pages[0]);
        self::assertContainsEquals(new Rectangle('ff0000', 10, 0, 100, 20), $pages[1]);
    }

    public function testEmptyChildCanMoveWithItsParentToAWiderSheet(): void
    {
        $html = '<style>@page { size:100px 40px; margin:0 } @page :first { size:50px 20px }</style>'
            .'A<div><p style="min-width:100px"></p>B</div>';
        self::assertCount(2, Pdf::html($html)->papers);
    }

    #[TestWith(['min-width:51px', 'min-width:50px'])]
    #[TestWith(['max-width:9px', 'max-width:10px'])]
    #[TestWith(['max-width:10%', 'max-width:10px'])]
    #[TestWith(['box-sizing:border-box; padding:0 5px; max-width:15px', 'margin:0 5px; max-width:15px'])]
    public function testEachEmptyChildMustFitOnItsDestinationSheet(string $invalid, string $valid): void
    {
        $html = '<style>@page { size:50px 40px; margin:0 } @page :first { size:100px 20px }</style>'
            .'A<div style="break-before:page"><p style="'.$invalid.'"></p><p style="'.$valid.'"></p>B</div>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('wide enough for at least one character');
        Pdf::html($html);
    }

    #[TestWith(['width'])]
    #[TestWith(['min-width'])]
    #[TestWith(['max-width'])]
    #[TestWith(['margin-left'])]
    #[TestWith(['margin-right'])]
    #[TestWith(['padding-left'])]
    #[TestWith(['padding-right'])]
    #[TestWith(['text-indent'])]
    #[TestWith(['text-indent', '1%'])]
    #[TestWith(['text-indent', '1px'])]
    public function testEmptyBlocksShareThePercentageFromOneRule(string $property, ?string $firstTerm = null): void
    {
        $value = '40.'.str_repeat('5', 20000).'%';
        if ($firstTerm !== null) {
            $value = 'calc('.$firstTerm.str_repeat(' + 1%', 30).' + '.$value.')';
        }
        $html = '<style>p { '.$property.':'.$value.' }</style>A<div style="break-before:page">';
        $side = $property === 'margin-left' ? 'margin-right' : 'margin-left';
        for ($margin = 1; $margin <= 1000; ++$margin) {
            $html .= '<p style="'.$side.':'.$margin.'px"></p>';
        }
        $flow = Flow::read($html.'B</div>', new Paper(2000, 200, 0));

        memory_reset_peak_usage();
        $before = memory_get_usage();
        try {
            iterator_to_array(TextLayout::pages($flow));
            self::fail($property);
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('whole number of pixels', $error->getMessage());
        }
        self::assertLessThan(4 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    #[DataProvider('invalidLimits')]
    public function testUnsupportedOrUnusableLimitsAreRejected(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, new Paper(100, 80, 0));
    }

    public static function invalidLimits(): iterable
    {
        yield ['<p style="min-width:100%; margin-left:1px">X</p>'];
        yield ['<p style="min-width:101px; max-width:100px">X</p>'];
        yield ['<p style="box-sizing:border-box; max-width:25px; padding:0 8px">X</p>'];
        yield ['<p style="max-width:0"></p>'];
        yield ['<div style="min-width:101%"></div>'];
        yield ['<div style="width:99px"><p style="min-width:50%">X</p></div>'];
        yield ['<div style="width:99px"><p style="width:10px; max-width:50%">X</p></div>'];
        yield ['<style>@page { max-width:-50% }</style>'];
        yield ['<style>@page { @top-left { min-width:10vw } }</style>'];
        yield ['<html style="max-width:5px">X</html>'];
        yield ['<style>.word { min-width:10px }</style><span class="word">X</span>'];
        yield ['<style>@media screen { p { max-width: -1px } }</style>'];
    }
}
