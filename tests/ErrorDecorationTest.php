<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\PatternedLine;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Pdf;

final class ErrorDecorationTest extends PaginationTestCase
{
    public function testTheTwoPageExampleMatchesExplicitWaves(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/error-marks-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(1, substr_count($bytes, '/Subtype /Form'));
        self::assertSame(4, substr_count($bytes, '/Wave Do'));
        self::assertSame(2, substr_count($bytes, '/Type /Pagination'));
    }

    #[TestWith(['spelling-error', 'red'])]
    #[TestWith(['grammar-error', 'green'])]
    public function testErrorMarksIgnoreOtherDecorationSettings(string $mark, string $color): void
    {
        $html = '<p style="font:20px/32px Courier;color:maroon;%s">ABC</p>';
        $expected = Pdf::html(sprintf($html, 'text-decoration:underline wavy 1px '.$color))->output();
        foreach ([
            'text-decoration:'.$mark,
            'text-decoration:navy '.$mark.' double 5px;text-underline-offset:7px',
            'text-decoration:underline dotted 3px transparent;text-decoration-line:'.$mark,
            'text-decoration:'.$mark.';text-decoration-color:transparent!important',
        ] as $rule) {
            self::assertSame($expected, Pdf::html(sprintf($html, $rule))->output(), $rule);
        }
    }

    public function testChildrenCanInheritTheOtherSettings(): void
    {
        $css = 'p {font:20px/32px Courier;text-decoration:spelling-error double 3px navy;text-underline-offset:7px}'
            .'span {text-decoration:inherit;text-decoration-line:underline}';
        [[$line]] = $this->pages('<p>A<span>B</span>C</p>', $css, '@page {margin:0}');
        self::assertEquals([
            new PatternedLine(new Rectangle('ff0000', 0, 24, 36, 3), 'wavy'),
            new Rectangle('000080', 12, 29, 12, 3),
            new Rectangle('000080', 12, 35, 12, 3),
        ], $line->decorations()['underline']);
    }

    public function testTheWaveFollowsTheShiftedSpan(): void
    {
        $css = 'body {font:32px/40px Courier} span {font:16px/20px Courier;vertical-align:top;text-decoration:grammar-error}';
        [[$line]] = $this->pages('A<span>B</span>C', $css, '@page {margin:0}');
        [$wave] = $line->decorations()['underline'];
        self::assertInstanceOf(PatternedLine::class, $wave);
        self::assertSame('008000', $wave->bounds->color);
        self::assertSame(15.6, $wave->bounds->topPx);
        self::assertEqualsWithDelta(9.6, $wave->bounds->widthPx, 0.001);
    }

    public function testAnErrorMarkCanStartOnGeneratedText(): void
    {
        $html = '<style>p::before {content:"A";text-decoration:spelling-error}</style><p>B</p>';
        $reference = str_replace('spelling-error', 'underline wavy red', $html);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['none spelling-error'])]
    #[TestWith(['grammar-error underline'])]
    #[TestWith(['blink spelling-error'])]
    #[TestWith(['spelling-error grammar-error'])]
    #[TestWith(['grammar-error grammar-error'])]
    #[TestWith(['spelling-error red line-through'])]
    #[TestWith(['underline red grammar-error'])]
    public function testEachErrorMarkMustBeTheOnlyLine(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="text-decoration:'.$value.'">ABC</p>');
    }

    public function testErrorMarksDoNotChangeTheCopiedTextOrHeadings(): void
    {
        $css = 'h2 {font:20px Courier;text-transform:uppercase;text-decoration:grammar-error}';
        $body = '<h2>check</h2>';
        [[$line]] = $this->pages($body, $css, '@page {margin:0}');
        self::assertSame('CHECK', $line->text);
        self::assertSame('check', $line->sourceText());
        $bytes = Pdf::html('<style>'.$css.'</style>'.$body)->output();
        self::assertStringContainsString('/Title <636865636b>', $bytes);
        self::assertSame(1, substr_count($bytes, '/S /H2 '));
        self::assertSame(1, substr_count($bytes, '/H2 << /MCID '));
    }

    public function testFeatureQueriesRecognizeErrorMarks(): void
    {
        $rule = 'p {text-decoration:grammar-error}';
        $query = '@supports (text-decoration-line:grammar-error) and (text-decoration:spelling-error) {'.$rule.'}';
        $query .= '@supports (text-decoration:underline spelling-error) {p {color:red}}';
        $html = '<style>%s</style><p>A</p>';
        self::assertSame(Pdf::html(sprintf($html, $rule))->output(), Pdf::html(sprintf($html, $query))->output());
    }

    public function testMarginLabelsUseTheSameWavesAsBodyText(): void
    {
        $html = '<style>@page {margin:40px;@top-left {content:"ABC";text-decoration:%s}}</style>Body';
        $reference = Pdf::html(sprintf($html, 'underline wavy green'))->output();
        $rule = 'grammar-error 7px transparent solid;text-underline-offset:8px';
        self::assertSame($reference, Pdf::html(sprintf($html, $rule))->output());
    }

    public function testAParentWaveContinuesAcrossFontAndColorChanges(): void
    {
        $css = 'p {font:20px/32px Courier;text-decoration:spelling-error} span {font:32px/40px Courier;color:green}';
        [[$line]] = $this->pages('<p>A<span>B</span>C</p>', $css, '@page {margin:0}');
        self::assertEquals([new PatternedLine(new Rectangle('ff0000', 0, 30, 43.2, 3), 'wavy')],
            $line->decorations()['underline']);
    }
}
