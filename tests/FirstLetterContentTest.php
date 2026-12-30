<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class FirstLetterContentTest extends TestCase
{
    private function check(string $html, string $expected, int $pages = 1, int $destination = 1): void
    {
        $pdf = Pdf::html($html);
        self::assertCount($pages, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(1, preg_match('~/Title <([0-9a-f]*)> /Parent ~', $bytes, $bookmark));
        self::assertSame($expected, hex2bin($bookmark[1]));
        preg_match_all('~/Artifact << /Type /Pagination >> BDC\nBT\n.*?<([0-9a-f]+)> Tj~s', $bytes, $printed);
        self::assertSame(array_fill(0, $pages, '['.$expected.']'), array_map(hex2bin(...), $printed[1]));
        preg_match_all('~(\d+) 0 obj\n<< /Type /Page /Parent ~', $bytes, $ids);
        self::assertCount($pages, $ids[1]);
        self::assertStringContainsString('/Dest ['.$ids[1][$destination - 1].' 0 R /XYZ', $bytes);
    }

    private function document(string $content, string $attributes = '', string $language = 'en'): string
    {
        return '<html lang="'.$language.'"><style>'
            .'h2 {bookmark-label:CONTENT(First-Letter); string-set:Letter content( first-letter )}'
            .'@page {@top-center {content:"[" string(Letter) "]"}}</style>'
            .'<h2 '.$attributes.'>'.$content.'</h2>';
    }

    #[TestWith(['Apple', 'A'])]
    #[TestWith(['  <strong>o</strong>range', 'o'])]
    #[TestWith(['<span hidden>Old</span>Red', 'R'])]
    #[TestWith(['(A)bc', '(A)'])]
    #[TestWith(['- " 3:45', '- " 3:'])]
    #[TestWith(['!!!', ''])]
    #[TestWith(['$120', '$'])]
    #[TestWith(['+5', '+'])]
    #[TestWith(['&lt;Book&gt;', '<'])]
    #[TestWith(['A-B', 'A'])]
    #[TestWith(['T(wo)', 'T'])]
    #[TestWith(['T !', 'T'])]
    #[TestWith(['T&nbsp;!', 'T'])]
    #[TestWith(['"&#8203;A<wbr>!"bc', '"A!"'])]
    #[TestWith(['<br>Later', ''])]
    #[TestWith(['...<br>Later', ''])]
    #[TestWith(['IJssel', 'I'])]
    public function testPunctuationAndSourceCase(string $content, string $expected): void
    {
        $this->check($this->document($content, 'style="text-transform:uppercase"'), $expected);
    }

    #[TestWith(['ijssel', '', 'nl-NL', 'ij'])]
    #[TestWith(['ijssel', 'style="text-transform:capitalize"', 'nld', 'ij'])]
    #[TestWith(['ijssel', 'style="text-transform:capitalize"', 'dut-BE', 'ij'])]
    #[TestWith(['ijssel', 'lang="DUT"', 'en', 'ij'])]
    #[TestWith(['i<span lang="NLD-nl">j</span>ssel', '', 'nl', 'ij'])]
    #[TestWith(['<span lang="dut-BE">i</span>jssel', '', 'nld', 'ij'])]
    #[TestWith(['(<span lang="nld">i</span><span lang="dut">j!</span>)', '', 'en', '(ij!)'])]
    #[TestWith(['"&nbsp;&nbsp;i<span lang="dut-BE">j</span>ssel', '', 'nld', '"  ij'])]
    #[TestWith(['i<span lang="en">j</span>ssel', '', 'dut', 'i'])]
    #[TestWith(['<span lang="en">i</span>jssel', '', 'nld', 'i'])]
    #[TestWith(['i<span lang="">j</span>ssel', '', 'nld', 'i'])]
    #[TestWith(['ijssel', '', 'nldx', 'i'])]
    #[TestWith(['<span>I</span><span>J</span>muiden', 'lang="NL"', 'en', 'IJ'])]
    #[TestWith(['(<span lang="nl">Ij!</span>)', '', 'en', '(Ij!)'])]
    #[TestWith(['<span lang="en">ij</span>ssel', '', 'nl', 'i'])]
    #[TestWith(['I<span lang="">J</span>ssel', '', 'nl', 'I'])]
    #[TestWith(['I<br>Jssel', '', 'nl', 'I'])]
    public function testLanguageAtTheLetter(string $content, string $attributes, string $language, string $expected): void
    {
        $this->check($this->document($content, $attributes, $language), $expected);
    }

    public function testUpstreamPunctuationExamples(): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-pseudo/first-letter-punctuation-and-space.html');
        self::assertIsString($source);
        preg_match_all('/const (P[cdseifo]|Zs) = \[(.*?)\];/', $source, $categories, PREG_SET_ORDER);
        self::assertCount(8, $categories);
        $count = 0;
        foreach ($categories as [, $category, $values]) {
            preg_match_all("/'([ -~]|\u{00a0})'/u", $values, $symbols);
            foreach ($symbols[1] as $symbol) {
                if ($category === 'Zs') {
                    $this->check($this->document('"'.$symbol.'Test'), '" T');
                } else {
                    $this->check($this->document($symbol.'Test'), $symbol.'T');
                    $suffix = in_array($category, ['Ps', 'Pd'], true) ? '' : $symbol;
                    $this->check($this->document('T'.$symbol.'est'), 'T'.$suffix);
                }
                ++$count;
            }
        }
        self::assertSame(13, $count);
    }

    public function testFallbackAndWholeTextCanShareTheSameSource(): void
    {
        $value = 'attr(data-key,content(first-letter)) " / " content(text)';
        $html = '<style>p {bookmark-level:1; bookmark-label:'.$value.'; string-set:Label '.$value.'}'
            .'@page {@top-left {content:"[" string(Label) "]"}}</style>';
        $this->check($html.'<p>Book</p>', 'B / Book');
        $this->check($html.'<p data-key="Shelf">Book</p>', 'Shelf / Book');
    }

    public function testOnlyTheFirstLineCountsEvenWhenTheBookmarkTargetsAnotherPage(): void
    {
        $style = '<style>@page {size:200px 88px; margin:32px 8px}</style>';
        $this->check(str_replace('<style>', $style.'<style>', $this->document('<br>Next')), '', 2, 2);
        $this->check(str_replace('<style>', $style.'<style>', $this->document('First<br>Next')), 'F', 2);
    }

    public function testAnInitialAndCounterStayTogetherWhenTheNextSheetIsWider(): void
    {
        $html = <<<'HTML'
            <html lang="nld">
            <style>
              @page {
                size: 220px 80px; margin: 30px 10px;
                @top-left { font: 12px Courier; content: "[" string(title) "]" }
              }
              @page :first { size: 180px 80px }
              h2 {
                width: 25%;
                text-transform: capitalize;
                bookmark-label: content(first-letter) " / " content();
                string-set: title content(first-letter) " / " content() " / " counter(page);
              }
            </style>
            <h2>i<span lang="dut-BE">j</span>ssel</h2>
            HTML;
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        self::assertStringContainsString('/Title <'.bin2hex('ij / ijssel').'> /Parent ', $pdf->output());
        self::assertSame(2, substr_count($pdf->output(), '<'.bin2hex('[ij / ijssel / 1]').'> Tj'));
    }

    #[TestWith(['content(first)'])]
    #[TestWith(['content(first-letter text)'])]
    #[TestWith(['attr(title, content(first-letter, text))'])]
    public function testInvalidArguments(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>p {string-set:Letter '.$value.'}</style><p>First</p>');
    }
}
