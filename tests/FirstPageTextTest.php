<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FirstPageTextTest extends TestCase
{
    private const string SHEET = '@page {size:120px 100px;margin:0}';
    private const string COVER = '@page Cover {size:110px 100px}';
    private const string BORDER = 'page:Cover;border-top:solid calc(12px - 10vw);';
    private const string LENGTH = 'calc(19196px + 100% - 10vw)';

    #[TestWith(['em::before', '<em></em>'])]
    #[TestWith(['span::after', '<em><span></span></em>'])]
    #[TestWith(['div', '<em></em><div></div>'])]
    public function testAnEmptyInlineResolvesSpacingBeforeTheBlockResetsIt(string $selector, string $body): void
    {
        $generated = $selector === 'div' ? '' : 'content:"";display:block;';
        $css = self::SHEET.self::COVER.'main {font-size:12px;letter-spacing:'.self::LENGTH.'} em {font-size:16px}'
            .$selector.' {'.$generated.'letter-spacing:normal;'.self::BORDER.'}';
        $this->assertFallback('<style>'.$css.'</style><main>'.$body.'</main>A');
    }

    #[TestWith(['text-decoration:underline;text-underline-offset:', ''])]
    #[TestWith(['text-decoration:line-through;text-decoration-thickness:', ''])]
    #[TestWith(['text-decoration:transparent overline;text-decoration-thickness:', ''])]
    #[TestWith(['text-decoration:overline;text-underline-offset:', 'Cover'])]
    #[TestWith(['text-decoration:blink;text-decoration-thickness:', 'Cover'])]
    #[TestWith(['text-decoration:none;text-underline-offset:', 'Cover'])]
    public function testOnlyActiveDecorationsResolvePercentages(string $style, string $page): void
    {
        $css = self::SHEET.self::COVER.'div {'.self::BORDER.$style.self::LENGTH.'}';
        $html = '<style>'.$css.'</style><div></div>A';
        if ($page === '') {
            $this->assertFallback($html);
        } else {
            self::assertEquals(new Paper(110, 100, 0), Pdf::html($html)->papers[0]);
        }
    }

    #[TestWith(['text-underline-offset:', 'text-decoration:underline'])]
    #[TestWith(['text-underline-offset:', 'text-decoration:underline;text-underline-offset:inherit'])]
    #[TestWith(['text-decoration-thickness:', 'text-decoration:overline;text-decoration-thickness:inherit'])]
    #[TestWith(['text-decoration:underline;text-decoration-thickness:', 'text-decoration:inherit'])]
    #[TestWith(['text-decoration:underline;text-underline-offset:', 'text-decoration-line:inherit'])]
    public function testInheritedDecorationsUseBothFonts(string $parent, string $child): void
    {
        $css = self::SHEET.self::COVER.'main {font-size:12px;'.$parent.'calc(19184px + 1em + 100% - 10vw)}'
            .'div {font-size:16px;'.self::BORDER.$child.'}';
        $this->assertFallback('<style>'.$css.'</style><main><div></div></main>A');
    }

    #[TestWith(['u', 'text-underline-offset:'])]
    #[TestWith(['ins', 'text-underline-offset:'])]
    #[TestWith(['s', 'text-decoration-thickness:'])]
    #[TestWith(['em', 'text-decoration:underline;text-underline-offset:'])]
    public function testAnInlineDecorationCanRuleOutAGeneratedRowsSheet(string $tag, string $style): void
    {
        $css = self::SHEET.self::COVER.$tag.' {'.$style.self::LENGTH.'}'
            .$tag.'::before {content:"";display:block;'.self::BORDER.'}';
        $this->assertFallback('<style>'.$css.'</style><'.$tag.'></'.$tag.'>A');
    }

    #[TestWith(['text-decoration:underline', 'text-decoration:none'])]
    #[TestWith(['text-decoration:underline', 'text-decoration:overline'])]
    #[TestWith(['text-decoration:underline', 'text-decoration:underline;text-underline-offset:auto'])]
    #[TestWith(['text-decoration:underline', 'text-decoration:underline;font-size:15px'])]
    public function testASiblingCanUseADifferentUnderlineOffset(string $first, string $second): void
    {
        $css = self::SHEET.self::COVER.'main {text-underline-offset:'.self::LENGTH.'} div {'.self::BORDER.'}';
        $html = '<style>'.$css.'</style><main><div style="'.$first.'"></div><div style="'.$second.'"></div></main>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The calculated length');
        Flow::read($html, new Paper());
    }

    #[TestWith(['size:110px 10px', ''])]
    #[TestWith(['size:110px 20px;padding-bottom:1px', ''])]
    #[TestWith(['size:110px 30px;margin-block:5px', 'html {line-height:21px} body {line-height:12px}'])]
    #[TestWith(['size:110px 100px', 'html {font-size:190px;line-height:20px} body {font-size:10px}'])]
    public function testTheCandidateMustFitTheRootCharacterAndLine(string $cover, string $fonts): void
    {
        $html = '<style>'.self::SHEET.'@page Cover {'.$cover.'}'.$fonts.'div {'.self::BORDER.'}</style><div></div>A';
        $this->assertFallback($html);
    }

    public function testAnExactFitUsesTheRootLineHeightAndCharacterWidth(): void
    {
        $css = self::SHEET.'@page Cover {size:110px 20px} html {font-size:183px;line-height:20px}'
            .'body {font-size:16px;line-height:30px} div {'.self::BORDER.'}';
        $html = '<style>'.$css.'</style><div></div>';
        self::assertSame('Cover', Flow::read($html, new Paper())->firstPageName);
        self::assertEquals(new Paper(110, 20, 0), Pdf::html($html)->papers[0]);
    }

    public function testSheetsWithTheSameWidthCanHaveDifferentCapacity(): void
    {
        $css = self::SHEET.self::COVER.'@page Short {size:110px 10px}'
            .'div {page:Short;border-top:solid calc(2px - 10vh)} p {'.self::BORDER.'}';
        $html = '<style>'.$css.'</style><div></div><p></p>';
        self::assertSame('Cover', Flow::read($html, new Paper())->firstPageName);
        self::assertEquals(new Paper(110, 100, 0), Pdf::html($html)->papers[0]);
    }

    #[TestWith(['letter-spacing:calc(10vw - 21px)'])]
    #[TestWith(['word-spacing:calc(10vw - 21px)'])]
    #[TestWith(['word-spacing:calc(10vw - 17px);letter-spacing:-4px'])]
    #[TestWith(['letter-spacing:calc(10vw - 17px);word-spacing:-4px'])]
    #[TestWith(['font-size:20px;letter-spacing:calc(10vw - 23px)'])]
    #[TestWith(['font-family:Helvetica;letter-spacing:calc(10vw - 15px)'])]
    public function testSpacingMustAllowTextToAdvanceOnTheCandidate(string $style): void
    {
        foreach (['div' => '<div></div>A', 'em::before' => '<em></em>A'] as $selector => $body) {
            $generated = $selector === 'div' ? '' : 'content:"";display:block;';
            $css = self::SHEET.self::COVER.$selector.' {'.$generated.self::BORDER.$style.'}';
            $this->assertFallback('<style>'.$css.'</style>'.$body);
        }
    }

    #[TestWith(['html {letter-spacing:calc(10vw - 21px)}', 'letter-spacing:normal'])]
    #[TestWith(['body {word-spacing:calc(10vw - 17px)}', 'letter-spacing:-4px'])]
    #[TestWith(['main {letter-spacing:calc(10vw - 17px)}', 'word-spacing:-4px'])]
    #[TestWith(['main {font-size:20px;letter-spacing:calc(10vw - 1em - 1px)}', 'font-size:16px'])]
    #[TestWith(['main {font-size:20px;letter-spacing:calc(10vw - 25% - 16px)}', 'font-size:12px'])]
    #[TestWith(['main {letter-spacing:calc(10vw - 15px)}', 'font-family:Helvetica'])]
    public function testInheritedSpacingUsesTheDeclaringAndReceivingFonts(string $ancestor, string $child): void
    {
        $css = self::SHEET.self::COVER.$ancestor.'div {'.self::BORDER.$child.'}';
        $this->assertFallback('<style>'.$css.'</style><main><section><div></div></section></main>A');
    }

    #[TestWith(['font-size:20px;word-spacing:calc(10vw - 23px)'])]
    #[TestWith(['font-size:20px;word-spacing:-10px;letter-spacing:calc(10vw - 13px)'])]
    public function testAZeroSpaceAdvanceIsValid(string $style): void
    {
        $html = '<style>'.self::SHEET.self::COVER.'div {'.self::BORDER.$style.'}</style><div></div>';
        self::assertEquals(new Paper(110, 100, 0), Pdf::html($html)->papers[0]);
    }

    #[TestWith(['@page Cover {size:110px 10px}', '', 'one line high'])]
    #[TestWith([self::COVER, 'letter-spacing:calc(10vw - 21px)', 'positive advance'])]
    #[TestWith([self::COVER, 'word-spacing:calc(10vw - 21px)', 'moving backward'])]
    public function testARequiredRowReportsTheLayoutError(string $cover, string $style, string $message): void
    {
        $css = self::SHEET.$cover.'main {height:10px} div {page:Cover;height:100%;'.$style.'}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html('<style>'.$css.'</style><main><div></div></main>');
    }

    #[TestWith(['@page Cover {size:110px 10px}', '', 'one line high'])]
    #[TestWith([self::COVER, 'letter-spacing:calc(10vw - 21px)', 'positive advance'])]
    #[TestWith([self::COVER, 'word-spacing:calc(10vw - 21px)', 'moving backward'])]
    public function testABorderOnBothSheetsKeepsTheOriginalError(string $cover, string $style, string $message): void
    {
        $css = self::SHEET.$cover.'div {page:Cover;border-top:solid calc(10vw);'.$style.'}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html('<style>'.$css.'</style><div></div>A');
    }

    #[TestWith([110])]
    #[TestWith([111])]
    public function testABorderOnlyOnTheReplacementSheetStillCausesACycle(int $width): void
    {
        $css = self::SHEET.'@page Cover {size:'.$width.'px 10px} div {page:Cover;border-top:solid calc(10vw - 11px)}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fixed border width');
        Pdf::html('<style>'.$css.'</style><div></div>A');
    }

    #[TestWith(['20px', 'font-size:15px', 'font-size:16px', 'positive advance'])]
    #[TestWith(['100% - 4px', 'font-size:18px', 'font-size:17px', 'positive advance'])]
    #[TestWith(['15px', 'font-family:Helvetica', 'font-family:Courier', 'positive advance'])]
    #[TestWith(['20px', 'word-spacing:-1px', 'word-spacing:normal', 'moving backward'])]
    public function testASecondSiblingCanRequireTheCoverWithDifferentSpacingOrFont(
        string $offset, string $first, string $second, string $message,
    ): void {
        $css = self::SHEET.self::COVER.'main {letter-spacing:calc(10vw - '.$offset.')} div {'.self::BORDER.'}';
        $html = '<style>'.$css.'</style><main><div style="'.$first.'"></div><div style="'.$second.'"></div></main>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Flow::read($html, new Paper());
    }

    private function assertFallback(string $html): void
    {
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
    }
}
