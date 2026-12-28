<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class AccessibleLinkTest extends TestCase
{
    private static function render(string $label): string
    {
        $html = '<a href="#fees" aria-label="'.$label.'">Details</a><h2 id="fees">Fees</h2>';

        return Pdf::html($html, internalLinks: true)->output();
    }

    private static function labelReference(string $pdf, string $bytes): string
    {
        self::assertSame(1, preg_match_all('~(\d+) 0 obj\n<'.bin2hex($bytes).'>\nendobj~', $pdf, $matches));

        return $matches[1][0].' 0 R';
    }

    public function testTheLinkTagAndItsAnnotationShareTheAccessibleName(): void
    {
        $pdf = self::render('  Details&#9; about&#13;&#10; fees &amp; taxes  ');
        $ref = self::labelReference($pdf, 'Details about fees & taxes');
        self::assertMatchesRegularExpression('~/S /Link /P \d+ 0 R /Alt '.$ref.' /K ~', $pdf);
        self::assertStringContainsString('/Contents '.$ref.' /StructParent ', $pdf);
        self::assertStringContainsString('<'.bin2hex('Details').'> Tj', $pdf);
        self::assertStringNotContainsString('<'.bin2hex('Details about fees & taxes').'> Tj', $pdf);
        self::assertStringNotContainsString('/ActualText', $pdf);
    }

    public function testTheLabelCanContainCharactersOutsideThePageFont(): void
    {
        $pdf = self::render('注文&#x1f331;');
        $ref = self::labelReference($pdf, "\xfe\xff\x6c\xe8\x65\x87\xd8\x3c\xdf\x31");
        self::assertStringContainsString('/Alt '.$ref, $pdf);
        self::assertStringContainsString('/Contents '.$ref.' /StructParent ', $pdf);
    }

    #[TestWith([''])]
    #[TestWith([' &#9; &#10; &#12; &#13; '])]
    public function testAWhitespaceOnlyLabelKeepsThePrintedName(string $label): void
    {
        $html = '<a href="#fees">Details</a><h2 id="fees">Fees</h2>';
        self::assertSame(Pdf::html($html, internalLinks: true)->output(), self::render($label));
    }

    #[TestWith(['#fees', false])]
    #[TestWith(['#missing', true])]
    #[TestWith(['https://example.org/', true])]
    #[TestWith(['#hidden', true])]
    public function testAnInactiveLinkAddsNoAlternativeText(string $href, bool $enabled): void
    {
        $html = '<a href="'.$href.'" aria-label="'.str_repeat('A', 65536).'">Details</a>'
            .'<p id=fees>Fees</p><p hidden id=hidden>Hidden</p>';
        $pdf = Pdf::html($html, internalLinks: $enabled)->output();
        self::assertStringNotContainsString('/Alt ', $pdf);
        self::assertStringNotContainsString('/Annots ', $pdf);
    }

    public function testWrappedLinksUseOneDescriptionAcrossPages(): void
    {
        $html = '<style>@page{size:30px 20px;margin:0}body{overflow-wrap:anywhere}</style>'
            .'<a href="#t" aria-label="All letters">ABCDEF</a><p id=t>X</p>';
        $pdf = Pdf::html($html, internalLinks: true)->output();
        $ref = self::labelReference($pdf, 'All letters');
        self::assertSame(1, substr_count($pdf, '/Alt '.$ref));
        self::assertSame(2, substr_count($pdf, '/Contents '.$ref.' /StructParent '));
        self::assertSame(2, substr_count($pdf, '/Annots ['));

        $pdf = Pdf::html('<a href="#t" aria-label="Parts"><p>One</p><p>Two</p></a><p id=t>X</p>',
            internalLinks: true)->output();
        $ref = self::labelReference($pdf, 'Parts');
        self::assertSame(2, substr_count($pdf, '/Alt '.$ref));
        self::assertSame(2, substr_count($pdf, '/Contents '.$ref.' /StructParent '));
    }

    #[TestWith(['', 65535])]
    #[TestWith(['🌱', 32764])]
    public function testTheEncodedLabelMustFitInOnePdfString(string $prefix, int $count): void
    {
        $value = $prefix.str_repeat('A', $count);
        self::assertStringContainsString('/Alt ', self::render($value));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Alt');
        self::render($value.'B');
    }

    public function testLinksToTheSameDestinationCanHaveDifferentNames(): void
    {
        $pdf = Pdf::html('<a href="#fees" aria-label="0">Details</a><a href="#fees" aria-label="Fees">Details</a>'
            .'<p id=fees>Fees</p>', internalLinks: true)->output();
        foreach (['0', 'Fees'] as $label) {
            $ref = self::labelReference($pdf, $label);
            self::assertSame(1, substr_count($pdf, '/Alt '.$ref));
            self::assertSame(1, substr_count($pdf, '/Contents '.$ref.' /StructParent '));
        }
    }

    public function testTheLabelRemainsAvailableToSelectorsAndGeneratedText(): void
    {
        $html = '<style>a[aria-label]::after {content:attr(aria-label)}</style>'
            .'<a aria-label=" Fees" href="#t">See</a><p id=t>X</p>';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('<'.bin2hex('See Fees').'> Tj', $pdf);
        self::assertStringNotContainsString('/Alt ', $pdf);
    }
}
