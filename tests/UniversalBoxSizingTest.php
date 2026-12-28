<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class UniversalBoxSizingTest extends TestCase
{
    private const string RESET = 'html{box-sizing:border-box}*,*::before,*::after{box-sizing:inherit}';

    #[TestWith(['*{box-sizing:border-box}'])]
    #[TestWith(['html{box-sizing:border-box}*{box-sizing:inherit}'])]
    #[TestWith([self::RESET])]
    public function testBlockWidthsMatchWithUniversalAndExplicitBoxSizing(string $reset): void
    {
        $html = '<!doctype html><meta charset="utf-8"><title>Orders</title><style>%s'
            .'@page{size:140px 120px;margin:0}p{width:100%%;padding:4px;border:2px solid}</style>'
            .'<p>A<span>B<br>C</span><wbr></p><div hidden>X</div>';
        $control = Pdf::html(sprintf($html, 'p{box-sizing:border-box}'));
        self::assertSame($control->output(), Pdf::html(sprintf($html, $reset))->output());
    }

    #[TestWith(['wpt/css/css-page/page-size-006-print.html', Font::TimesRoman])]
    #[TestWith(['fixtures/margin-break-print.html', Font::Courier])]
    public function testSettingOnlyBoxSizingOnTheRootPreservesPageBreaksAndMargins(string $path, Font $font): void
    {
        $html = file_get_contents(__DIR__.'/../proof/'.$path);
        self::assertIsString($html);
        $paper = new Paper(480, 288, 48);
        $control = Pdf::html($html, $paper, $font);
        self::assertCount(3, $control->papers);
        foreach (['html{box-sizing:content-box}', 'html{box-sizing:border-box}', self::RESET] as $rule) {
            $actual = str_replace('<style>', '<style>'.$rule, $html, $count);
            self::assertSame(1, $count);
            self::assertSame($control->output(), Pdf::html($actual, $paper, $font)->output());
        }
    }

    public function testBlocksInheritBoxSizingFromInlineParents(): void
    {
        $html = '<style>span{box-sizing:border-box}b{display:block;box-sizing:inherit;width:100%;'
            .'padding:0 8px}</style><span><b>Orders</b></span>';
        self::assertSame(Pdf::html(str_replace('inherit', 'border-box', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['*, *::before, *::after'])]
    #[TestWith(['*, ::before, ::after'])]
    #[TestWith(['*, *:before, *:after'])]
    public function testUniversalBoxSizingAppliesToGeneratedBlocks(string $selector): void
    {
        $html = '<style>%s p::before,p::after{display:block;content:"X";width:100%%;padding:4px;'
            .'border:1px solid}span::after{content:"Y"}</style><p>A<span>B</span></p>';
        $reset = 'html{box-sizing:border-box}'.$selector.'{box-sizing:inherit}';
        $control = Pdf::html(sprintf($html, 'p::before,p::after{box-sizing:border-box}'));
        self::assertSame($control->output(), Pdf::html(sprintf($html, $reset))->output());
    }

    #[TestWith(['.word{box-sizing:content-box}'])]
    #[TestWith(['span{box-sizing:border-box}'])]
    #[TestWith(['span::before,span::after{box-sizing:inherit}'])]
    public function testBoxSizingDoesNotChangeInlineTextWidth(string $rule): void
    {
        $html = '<style>@page{size:80px 60px;margin:0}span::before{content:"A"}%s</style><span class="word">B</span>C';
        self::assertSame(Pdf::html(sprintf($html, ''))->output(), Pdf::html(sprintf($html, $rule))->output());
    }

    public function testBoxSizingCanBeOverriddenForASubtree(): void
    {
        $html = '<style>%s p{width:80px;padding:0 8px;background:navy}</style>'
            .'<p>A</p><section><div><p>B</p></div></section><p>C</p>';
        $reset = self::RESET.'section{box-sizing:content-box}';
        $control = Pdf::html(sprintf($html, 'p{box-sizing:border-box}section p{box-sizing:content-box}'));
        self::assertSame($control->output(), Pdf::html(sprintf($html, $reset))->output());
    }

    public function testDetailsContentInheritsBoxSizingOnlyWithAnExplicitRule(): void
    {
        $html = '<style>%s details::details-content{width:100px;padding:0 4px;background:navy}'
            .'p{width:80px;padding:0 4px;background:yellow}</style>'
            .'<details open><summary>A</summary><p>B</p></details>';
        $render = static fn (string $css) => Pdf::html(sprintf($html, $css))->output();
        $default = $render(self::RESET);
        $inherited = $render(self::RESET.'details::details-content{box-sizing:inherit}');
        self::assertSame($render(''), $default);
        self::assertSame($render('details::details-content,p{box-sizing:border-box}'), $inherited);
        self::assertNotSame($default, $inherited);
    }

    public function testUniversalBoxSizingWithCssVariables(): void
    {
        $html = '<style>%s p::before{display:block;content:"A";width:100%%;padding:2px}</style><p>B</p>';
        $reset = '*,*::before,*::after{--box:border-box;box-sizing:var(--box)}';
        self::assertSame(Pdf::html(sprintf($html, 'p::before{box-sizing:border-box}'))->output(),
            Pdf::html(sprintf($html, $reset))->output());
    }

    public function testGeneratedQuotesAndCountersWithUniversalBoxSizing(): void
    {
        $html = '<style>%s body{counter-reset:n}p::before{counter-increment:n;content:counter(n)}</style>'
            .'<p><q>A</q></p><p><q>B</q></p>';
        self::assertSame(Pdf::html(sprintf($html, ''))->output(), Pdf::html(sprintf($html, self::RESET))->output());
    }

    #[TestWith(['span{width:20px}'])]
    #[TestWith(['*::before{box-sizing:inherit;content:"X"}'])]
    #[TestWith(['html::after{content:"X"}'])]
    #[TestWith(['br::before{content:"X"}'])]
    #[TestWith(['span::after{width:40px}'])]
    #[TestWith(['::marker{box-sizing:inherit}'])]
    #[TestWith(['*::before{box-sizing:padding-box}'])]
    public function testGalleyRejectsUnsupportedWidthsAndGeneratedTextWithUniversalBoxSizing(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.self::RESET.$rule.'</style><span>A<br>B</span>');
    }
}
