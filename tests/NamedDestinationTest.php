<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class NamedDestinationTest extends TestCase
{
    private const string PAGE = '<style>@page{size:120px 60px;margin:0}</style>';

    private static function position(string $pdf, string $name): string
    {
        self::assertSame(1, preg_match('~<'.bin2hex($name).'> (\d+) 0 R~', $pdf, $reference));
        self::assertSame(1, preg_match('~\n'.$reference[1].' 0 obj\n(\[\d+ 0 R /XYZ [^\]]+\])\nendobj~', $pdf, $object));

        return $object[1];
    }

    public function testOnlyRequestedNamesAppearInThePdf(): void
    {
        $html = '<a href="#fees">See</a><h2 id=fees>Fees</h2><p id=private>Info</p>';
        self::assertSame(Pdf::html($html)->output(), Pdf::html($html, namedDestinations: [])->output());
        self::assertStringNotContainsString('/Dests', Pdf::html($html, internalLinks: true)->output());
        $pdf = Pdf::html($html, namedDestinations: ['fees', 'fees'])->output();
        self::assertStringNotContainsString('/Annots', $pdf);
        self::assertStringNotContainsString('/URI', $pdf);
        self::assertMatchesRegularExpression('~/Names << /Dests << /Names \[<66656573> \d+ 0 R\] >> >>~', $pdf);
        self::assertSame($pdf, Pdf::html($html, namedDestinations: ['fees'])->output());
    }

    #[TestWith(['', 1])]
    #[TestWith(['page', 2])]
    #[TestWith(['right', 3])]
    public function testTheDestinationMovesWithTheHeading(string $break, int $count): void
    {
        $css = $break === '' ? '' : '<style>h2{break-before:'.$break.'}</style>';
        $html = self::PAGE.$css.'<style>@page{counter-reset:page 1}</style><p>Intro</p><h2 id=fees>Fees</h2>';
        $pdf = Pdf::html($html, namedDestinations: ['fees'])->output();
        self::assertSame($count, preg_match_all('~(\d+) 0 obj\n<< /Type /Page ~', $pdf, $pages));
        $top = $count === 1 ? '30.000000' : '45.000000';
        self::assertSame('['.end($pages[1]).' 0 R /XYZ 0.000000 '.$top.' null]', self::position($pdf, 'fees'));
    }

    #[TestWith(['rotate-left', '90.000000 45.000000'])]
    #[TestWith(['rotate-right', '0.000000 30.000000'])]
    public function testNamedDestinationsAndInternalLinksShareTheSamePosition(string $orientation, string $coordinates): void
    {
        $html = self::PAGE.'<style>p{page:N}@page N{page-orientation:'.$orientation.'}'
            .'a::after{content:leader(dotted) target-counter(attr(href),page)}</style><a href="#t">A</a><p id=t>X</p>';
        $pdf = Pdf::html($html, internalLinks: true, namedDestinations: ['t'])->output();
        $position = self::position($pdf, 't');
        self::assertStringEndsWith('/XYZ '.$coordinates.' null]', $position);
        self::assertStringContainsString('/Dest '.$position, $pdf);
        self::assertStringContainsString('/Contents <'.bin2hex('A..........2').'>', $pdf);
    }

    public function testIdsTakePrecedenceOverNamedAnchors(): void
    {
        $html = self::PAGE.'<a id=first name=t>Link</a><p id=t>First</p><p id=t>Second</p>';
        $pdf = Pdf::html($html, namedDestinations: ['t', 'first'])->output();
        self::assertStringEndsWith(' 45.000000 null]', self::position($pdf, 'first'));
        self::assertStringEndsWith(' 30.000000 null]', self::position($pdf, 't'));
        $alias = Pdf::html('<a id=x name=y>Both</a>', namedDestinations: ['x', 'y'])->output();
        self::assertMatchesRegularExpression('~<78> (\d+) 0 R <79> \1 0 R~', $alias);
    }

    public function testHiddenAndMissingDestinationsAreOmitted(): void
    {
        $html = '<title id=title>Title</title><a name=t>Link</a><div hidden><p id=t>X</p></div>'
            .'<p style="display:none" id=hidden>Hidden</p><p id=mixed>Here</p>';
        $pdf = Pdf::html($html, namedDestinations: ['title', 't', 'hidden', 'Mixed', 'missing', 'top'])->output();
        self::assertSame(Pdf::html($html)->output(), $pdf);
    }

    public function testNamesAreLiteralAndSortedByByteValue(): void
    {
        $names = ['%41', '0', '10', '2', 'A', 'a', 'aa', 'café', '東京'];
        $html = '';
        foreach ($names as $name) {
            $html .= '<a name="'.$name.'"></a>';
        }
        $pdf = Pdf::html($html.'X', namedDestinations: array_reverse($names))->output();
        self::assertSame(count($names), preg_match_all('~<([0-9a-f]+)> \d+ 0 R~', $pdf, $values));
        self::assertSame(['%41', '0', '10', '2', 'A', 'a', 'aa', "\xfe\xff\x00c\x00a\x00f\x00\xe9", "\xfe\xff\x67\x71\x4e\xac"],
            array_map(hex2bin(...), $values[1]));
        self::assertSame($pdf, Pdf::html($html.'X', namedDestinations: $names)->output());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLongListsSplitIntoLeavesWithMatchingLimits(): void
    {
        $html = '';
        $names = [];
        for ($i = 4095; $i >= 0; --$i) {
            $name = sprintf('d%04d', $i);
            $names[] = $name;
            $html .= '<a name="'.$name.'"></a>';
        }
        $pdf = Pdf::html($html.'X', namedDestinations: $names)->output();
        self::assertMatchesRegularExpression('~/Dests << /Kids \[\d+ 0 R \d+ 0 R\] >>~', $pdf);
        self::assertSame(2, preg_match_all('~/Limits \[([^]]+)\] /Names \[([^]]+)\]~', $pdf, $leaves));
        self::assertSame(['<6430303030> <6434303934>', '<6434303935> <6434303935>'], $leaves[1]);
        self::assertSame(4095, substr_count($leaves[2][0], ' 0 R'));
        self::assertSame(1, substr_count($leaves[2][1], ' 0 R'));
        self::assertSame(4096, substr_count($pdf, '/XYZ'));
    }

    #[TestWith([['key' => 'value']])]
    #[TestWith([[1]])]
    #[TestWith([[null]])]
    #[TestWith([['']])]
    #[TestWith([["a\0b"]])]
    #[TestWith([["\xff"]])]
    public function testInvalidDestinationNamesAreRejected(array $names): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('', namedDestinations: $names);
    }

    #[TestWith(['x', 65535])]
    #[TestWith(['東', 32766])]
    public function testDestinationNamesRespectThePdfStringLimit(string $letter, int $count): void
    {
        $name = str_repeat($letter, $count);
        $pdf = Pdf::html('<p id="'.$name.'">T</p>', namedDestinations: [$name])->output();
        self::assertStringContainsString('/Dests', $pdf);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A PDF destination name cannot exceed 65,535 bytes.');
        Pdf::html('<p id="'.$name.'x">T</p>', namedDestinations: [$name.'x']);
    }

    public function testANameCanPointToAWrappedInlineElement(): void
    {
        $html = '<style>@page{size:48px 20px;margin:0}</style>ABC <span id=t>DEF</span>';
        $pdf = Pdf::html($html, namedDestinations: ['t'])->output();
        self::assertSame(2, preg_match_all('~(\d+) 0 obj\n<< /Type /Page ~', $pdf, $pages));
        self::assertSame("[{$pages[1][1]} 0 R /XYZ 0.000000 15.000000 null]", self::position($pdf, 't'));
    }
}
