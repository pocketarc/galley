<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

abstract class OpeningMarginTestCase extends PaginationTestCase
{
    protected const string SHORT_TITLE = '<section><div></div><p>i</p><p class="late">A</p></section>';

    protected function assertOpeningMargins(
        string $rules, string $page, bool $complete = false,
        string $section = '<section><div></div><p>i</p><p>i</p><p class="late">A</p></section>',
        string $title = 'content()',
    ): void {
        $css = '@page {size:120px 180px;margin:40px 0} @page Cover {size:110px 180px;'.$rules.'}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)} section {string-set:title '.$title.'}'
            .'p {break-before:page}'.($complete ? '' : ' .late {padding-left:5vw}');
        $html = '<style>'.$css.'</style>'.$section;
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        } elseif ($complete) {
            self::assertSame(Pdf::html(str_replace('calc(12px - 10vw)', '1px', $html))->output(), Pdf::html($html)->output());
        }
    }
}
