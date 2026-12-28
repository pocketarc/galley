<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class UniversalZeroSpacingTest extends TestCase
{
    private const string RESET = '*{margin:0;padding:0}';

    #[TestWith([self::RESET])]
    #[TestWith(['*{margin:0px 0% 0em 0;padding:0rem 0vw}'])]
    #[TestWith(['*{margin-block:0;margin-inline:0;padding-inline:0;padding-block:0}'])]
    #[TestWith(['*, *::before, *::after { margin: 0; padding: 0; box-sizing: border-box }'])]
    public function testUniversalSpacingResetMatchesExplicitRules(string $reset): void
    {
        $html = '<!doctype html><meta charset="utf-8"><title>Orders</title><style>%s'
            .'@page{size:140px 120px;margin:0}p{border:2px solid}</style>'
            .'<p>A<span>B<br>C</span><wbr></p><div hidden>X</div>';
        self::assertSame(Pdf::html(sprintf($html, 'body,p{margin:0;padding:0}'))->output(),
            Pdf::html(sprintf($html, $reset))->output());
    }

    public function testUniversalSpacingResetSupportsInitialAndUnset(): void
    {
        $html = '<style>%s</style><dl><dt>Orders</dt><dd><span>A</span></dd></dl>';
        self::assertSame(Pdf::html(sprintf($html, self::RESET))->output(),
            Pdf::html(sprintf($html, '*{margin:initial;padding:unset}'))->output());
    }

    #[TestWith(['wpt/css/css-page/page-size-006-print.html', Font::TimesRoman])]
    #[TestWith(['fixtures/margin-break-print.html', Font::Courier])]
    public function testZeroRootSpacingPreservesPageBreaksAndMargins(string $path, Font $font): void
    {
        $html = file_get_contents(__DIR__.'/../proof/'.$path);
        self::assertIsString($html);
        $paper = new Paper(480, 288, 48);
        $control = Pdf::html($html, $paper, $font);
        self::assertCount(3, $control->papers);
        foreach (['html{margin:0}', 'html{padding:0}', self::RESET] as $rule) {
            $actual = str_replace('<style>', '<style>'.$rule, $html, $count);
            self::assertSame(1, $count);
            self::assertSame($control->output(), Pdf::html($actual, $paper, $font)->output());
        }
    }

    public function testUniversalSpacingResetAppliesToGeneratedBoxes(): void
    {
        $html = '<style>%s p::before{display:block;content:"A";width:100%%;padding:4px;'
            .'border:1px solid}p::after{content:"C"}</style><p>B</p>';
        $control = 'p::before{box-sizing:border-box}';
        $reset = '*,*::before,*::after{margin:0;padding:0;box-sizing:border-box}';
        self::assertSame(Pdf::html(sprintf($html, $control))->output(), Pdf::html(sprintf($html, $reset))->output());
    }

    #[TestWith(['span{margin:1px}'])]
    #[TestWith(['span{padding:0 1px}'])]
    #[TestWith(['span{padding:var(--space,1px)}'])]
    #[TestWith(['span{margin-inline:auto}'])]
    #[TestWith(['span::after{margin:1px}'])]
    #[TestWith(['span::before{padding-block:0 1px}'])]
    #[TestWith(['*::before{margin:0;content:"X"}'])]
    #[TestWith(['*::after{padding:0;width:0}'])]
    #[TestWith(['*{margin:1px}'])]
    #[TestWith(['br{padding:var(--gap,1px)}'])]
    #[TestWith(['html::before{margin:var(--gap,1px)}'])]
    #[TestWith(['html::before{--gap:1px}html::before{padding:var(--gap,0)}'])]
    #[TestWith(['*{--gap:1px;padding:var(--gap)}'])]
    #[TestWith(['meta{padding:2px}'])]
    #[TestWith(['br{margin-left:1px}'])]
    #[TestWith(['::marker{padding:0}'])]
    public function testGalleyRejectsNonzeroSpacingOnInlineElements(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<meta charset="utf-8"><style>'.self::RESET.$rule.'</style><span>Orders<br>A</span>');
    }

    public function testSpacingResetRemovesListAndDescriptionIndentation(): void
    {
        $html = '<style>ol,ul,menu{list-style-position:inside}%s</style><ol><li>A</li></ol>'
            .'<ul><li>B</li></ul><menu><li>C</li></menu><dl><dt>X</dt><dd>Y</dd></dl>';
        $render = static fn (string $css) => Pdf::html(sprintf($html, $css))->output();
        $reset = $render(self::RESET);
        self::assertNotSame($render(''), $reset);
        self::assertSame($render('ol,ul,menu{padding-left:0}dd{margin-left:0}'), $reset);
        self::assertSame($render('dd{margin-left:0}'), $render(self::RESET.'ol, ul, menu { padding-left: 40px }'));
    }

    #[TestWith(['span{padding:2px;padding:0}'])]
    #[TestWith(['span::before{margin:3px}span::before{margin:0}'])]
    #[TestWith(['span{padding:1px}*{padding:0!important}'])]
    #[TestWith(['html::before{padding:var(--gap,1px)}html::before{padding:0}'])]
    #[TestWith(['html::before{padding:0!important}html::before{padding:var(--gap,1px)}'])]
    public function testInlineSpacingUsesTheWinningDeclaration(string $rule): void
    {
        $html = '<style>span::before{content:"A"}%s</style><span>B</span>';
        self::assertSame(Pdf::html(sprintf($html, ''))->output(), Pdf::html(sprintf($html, $rule))->output());
    }

    public function testBlockSpacingCanOverrideTheReset(): void
    {
        $html = '<style>%s span{margin:2px;padding:4px}span{display:block;background:navy}</style><span>A</span>';
        self::assertSame(Pdf::html(sprintf($html, ''))->output(), Pdf::html(sprintf($html, self::RESET))->output());
    }

    public function testZeroSpacingInInactiveMediaRules(): void
    {
        $html = '<style media="screen">*,::before,::after{margin:0;padding:0}</style><span>A</span>';
        self::assertSame(Pdf::html('<span>A</span>')->output(), Pdf::html($html)->output());
    }

    public function testRestoringListPaddingKeepsOutsideMarkersOnTheSheet(): void
    {
        $html = '<style>@page{size:140px 120px;margin:10px}%s</style><ul><li>Orders</li></ul>';
        $render = static fn (string $css) => Pdf::html(sprintf($html, $css))->output();
        $reset = '*, *::before, *::after { margin: 0; padding: 0; box-sizing: border-box }';
        self::assertSame($render(''), $render($reset.'ol, ul, menu { padding-left: 40px }'));
        $this->expectException(InvalidArgumentException::class);
        $render($reset);
    }

    #[TestWith(['span{--gap:0px;margin:var(--gap)}span::before{padding:var(--gap)}'])]
    #[TestWith(['*{margin:var(--gap,0);padding:var(--gap,0)}'])]
    #[TestWith(['*,*::before,*::after{--gap:0px;margin:var(--gap);padding:var(--gap)}'])]
    #[TestWith(['*,*::before,*::after{margin:var(--missing);padding:var(--missing)}'])]
    public function testZeroSpacingWithCssVariablesOnInlineText(string $rule): void
    {
        $html = '<style>%s span::before{content:"A"}</style><span>B<br>C</span>';
        self::assertSame(Pdf::html(sprintf($html, ''))->output(), Pdf::html(sprintf($html, $rule))->output());
    }

    public function testZeroRootSpacingPreservesExplicitDimensions(): void
    {
        $html = '<style>%s html{width:90px;height:80px;border:1px solid}body{height:50%%;background:navy}</style>A';
        self::assertSame(Pdf::html(sprintf($html, ''))->output(), Pdf::html(sprintf($html, self::RESET))->output());
    }
}
