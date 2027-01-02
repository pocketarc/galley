<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\FirstPageResolver;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\DeferredLabel;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\MarginSplitIndex;
use PocketArc\Galley\Layout\MarginWeight;
use PocketArc\Galley\Layout\OpeningLabels;
use PocketArc\Galley\Layout\OpeningPagination;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use ReflectionProperty;
use WeakMap;

final class OpeningMarginCacheTest extends PaginationTestCase
{
    #[TestWith([64, false])]
    #[TestWith([4096, false])]
    #[TestWith([4096, true])]
    public function testIncompatibleSplitsDoNotRepeatTheSearch(int $count, bool $match): void
    {
        $left = new MarginWeight(0, 6 * $count);
        $right = new MarginWeight(0, 6 * $count);
        $top = static function () use ($count, $left, $right) {
            for ($n = 1; $n <= $count; ++$n) {
                yield [[$left, 5 * $n], [$right, 6 * $n]];
            }
        };
        $bottom = static function () use ($count, $left, $right, $match) {
            for ($n = $count; $n >= 1; --$n) {
                yield [[$left, 6 * $n], [$right, 5 * $n]];
            }
            if ($match) {
                yield [[$left, 5 * $count], [$right, 6 * $count]];
            }
        };
        $calls = 0;
        $fits = static function (array $split) use (&$calls): bool {
            ++$calls;

            return count($split) === 2 || ($split[0] === $split[2] && $split[1] === $split[3]);
        };
        self::assertSame($match, MarginSplitIndex::compatible($top(), $bottom(), $fits));
        self::assertLessThanOrEqual(4 * $count, $calls);
    }

    #[TestWith([10])]
    #[TestWith([64])]
    public function testEquivalentSheetsSharePaginationForDeferredLabels(int $count): void
    {
        $pages = $blocks = '';
        for ($i = 0; $i < $count; ++$i) {
            $pages .= '@page Cover'.$i.' {size:110px 140px;@top-center {content:counter(pages);font:16px Helvetica;width:9px}}';
            $blocks .= '<p style="page:Cover'.$i.'"></p>';
        }
        $html = '<!doctype html><style>@page {size:120px 140px;margin:40px 0 0}'.$pages
            .'p {border-top:solid calc(12px - 10vw)}</style>'.$blocks;
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $calls = 0;
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function () use (&$calls, $trial, $count): OpeningPagination {
                ++$calls;
                $result = OpeningPagination::measure($trial);
                self::assertTrue($result->complete);
                self::assertSame($count, $result->completedPages);

                return $result;
            });
        self::assertSame('', $resolver->resolve($document->documentElement, $document->body, ''));
        self::assertSame(1, $calls);
        self::assertEquals([new Paper(120, 140, 0, 40)], Pdf::html($html)->papers);
    }

    #[TestWith(['string(title)', 'page'])]
    #[TestWith(['string(title)', 'chapter'])]
    #[TestWith(['counter(chapter)', 'chapter'])]
    public function testSharedPaginationKeepsEachPagesOwnCounters(string $label, string $counter): void
    {
        $css = '@page {size:110px 140px;margin:40px 0 0;@top-center {content:'.$label.';font:16px Helvetica;width:9px}}'
            .'@page First {counter-set:'.$counter.' 10} @page Second {counter-set:'.$counter.' 2}'
            .'@page Third {counter-reset:'.$counter.' 10;counter-increment:'.$counter.' 1}'
            .'@page Wide {counter-set:'.$counter.' 10;@top-center {width:40px}}'
            .'@page Tall {size:110px 150px} @page Narrow {size:100px 140px}'
            .'div {border-top:solid calc(12px - 10vw);string-set:title counter('.$counter.')}';
        $html = '<!doctype html><style>'.$css.'</style><div></div>A';
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $calls = [];
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function (string $name) use (&$calls, $trial): OpeningPagination {
                $calls[] = $name;

                return OpeningPagination::measure($trial);
            });
        $block = $document->querySelector('div');
        self::assertFalse($resolver->reservesSpace($block, pageName: 'First'));
        self::assertTrue($resolver->reservesSpace($block, pageName: 'Wide'));
        self::assertTrue($resolver->reservesSpace($block, pageName: 'Second'));
        self::assertFalse($resolver->reservesSpace($block, pageName: 'Third'));
        self::assertTrue($resolver->reservesSpace($block, pageName: 'Tall'));
        self::assertTrue($resolver->reservesSpace($block, pageName: 'Narrow'));
        self::assertSame($label === 'counter(chapter)' ? [] : ['First', 'Tall', 'Narrow'], $calls);
    }

    #[TestWith(['word-spacing:4px'])]
    #[TestWith(['font-size:22px'])]
    #[TestWith(['letter-spacing:2px'])]
    public function testASharedTitleUsesTheFontAndSpacingOfEachBox(string $style): void
    {
        $html = '<!doctype html><style>@page {size:110px 140px;margin:40px 0 0;'
            .'@top-center {content:string(title);font:16px Helvetica;width:14px}}'
            .'@page First {@top-center {'.$style.'}} @page Second {size:110px 140px}'
            .'div {border-top:solid calc(12px - 10vw);string-set:title "i i"}</style><div></div>A';
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $calls = 0;
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function () use (&$calls, $trial): OpeningPagination {
                ++$calls;

                return OpeningPagination::measure($trial);
            });
        $block = $document->querySelector('div');
        self::assertFalse($resolver->reservesSpace($block, pageName: 'First'));
        self::assertTrue($resolver->reservesSpace($block, pageName: 'Second'));
        self::assertSame(1, $calls);
    }

    public function testOpeningAssignmentsKeepEachTitleAndPositionSeparate(): void
    {
        $html = '<!doctype html><style>@page {size:110px 140px;margin:40px 0 0;'
            .'@top-center {font:16px Helvetica;width:9px}}'
            .'@page First {@top-center {content:string(title)}} @page Last {@top-center {content:string(title, last)}}'
            .'@page Short {@top-center {content:string(short)}} @page Late {@top-center {content:string(late)}}'
            .'@page Start {@top-center {content:string(late, start)}} @page Missing {@top-center {content:string(missing)}}'
            .'div {border-top:solid calc(12px - 10vw);string-set:title "WW", short "i"}'
            .'p {string-set:title "i", late "WW"}</style><div></div>A<p>B</p>';
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $calls = 0;
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function () use (&$calls, $trial): OpeningPagination {
                ++$calls;

                return OpeningPagination::measure($trial);
            });
        $block = $document->querySelector('div');
        foreach (['First' => false, 'Last' => true, 'Short' => true, 'Late' => false, 'Start' => true, 'Missing' => true] as $name => $fits) {
            self::assertSame($fits, $resolver->reservesSpace($block, pageName: $name), $name);
        }
        self::assertSame(1, $calls);
    }

    #[TestWith(['section'])]
    #[TestWith(['span'])]
    public function testOnlyTheTextOfARunningTitleIsSharedAcrossPageCounters(string $tag): void
    {
        $title = str_repeat('WW ', 128).'W';
        $html = '<style>@page {size:110px 140px;margin:40px 0 0;@top-center {content:string(title)}}'
            .$tag.' {string-set:title content() counter(page)}</style><'.$tag.'>'.$title.'</'.$tag.'>';
        $pagination = OpeningPagination::measure(Flow::read($html, new Paper()));
        self::assertTrue($pagination->complete);
        $content = MarginContent::parse('string(title)', []);
        $titles = $pagination->titles;
        $cache = new ReflectionProperty($titles, 'openingText');
        foreach ([1, 23, 456] as $page) {
            $counters = ['page' => $page, 'pages' => $pagination->completedPages];
            $strings = $titles->openingValues($counters, $pagination->completedPages);
            self::assertNull($content->text($counters, $strings, 10));
            self::assertSame($title.$page, $content->text($counters, $strings));
            self::assertSame($cache->getValue($titles), $cache->getValue($strings));
            self::assertCount(1, $cache->getValue($titles));
        }
    }

    #[TestWith([1, 128, false])]
    #[TestWith([9, 128, false])]
    #[TestWith([9, 2, true])]
    #[TestWith([32, 128, false])]
    #[TestWith([9, 2, false, 'neighbor'])]
    #[TestWith([9, 128, false, 'neighbor'])]
    #[TestWith([9, 2, false, 'prefix'])]
    #[TestWith([9, 128, false, 'prefix'])]
    #[TestWith([9, 1, false, 'spacing'])]
    #[TestWith([9, 128, false, 'spacing'])]
    #[TestWith([9, 1, false, 'font'])]
    #[TestWith([9, 1, false, 'name'])]
    #[TestWith([9, 128, false, 'name'])]
    #[TestWith([9, 2, false, 'suffix'])]
    public function testOnlyABoundedNumberOfPageSizesRetainRunningTitles(
        int $sizes, int $words, bool $varyWidth, string $variation = '',
    ): void
    {
        $pages = $blocks = '';
        $assignments = [];
        for ($i = 0; $i < 32; ++$i) {
            $width = $variation === 'prefix' ? 24 : ($varyWidth ? 9 + $i : 9);
            $name = in_array($variation, ['name', 'suffix'], true) ? 't'.$i : 'title';
            $assignments[$name] = $name.' content()'.($variation === 'suffix' ? ' "'.$i.'"' : '');
            $pages .= '@page Cover'.$i.' {size:110px '.(140 + $i % $sizes).'px;counter-set:unused '.$i.';'
                .($variation === 'neighbor' ? '@top-left {content:"'.$i.'"}' : '')
                .'@top-center {content:'.($variation === 'prefix' ? '"'.$i.'" ' : '').'string('.$name.');'
                .($variation === 'spacing' ? 'word-spacing:'.$i.'px;' : '')
                .($variation === 'font' ? 'font-size:'.(10 + $i % 24).'px;line-height:36px;' : '')
                .'color:'.sprintf('#%06x', $i).';width:'.$width.'px}}';
            $blocks .= '<p style="page:Cover'.$i.'"></p>';
        }
        $html = '<!doctype html><style>@page {size:120px 140px;margin:40px 0 0}'.$pages
            .'section {string-set:'.implode(', ', $assignments).'} p {border-top:solid calc(12px - 10vw)}</style>'
            .'<section>'.$blocks.str_repeat('WW ', $words).'</section>';
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $titles = new WeakMap();
        $calls = 0;
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function () use (&$calls, $trial, $titles): OpeningPagination {
                self::assertCount(0, $titles);
                ++$calls;
                $result = OpeningPagination::measure($trial);
                $titles[$result->titles] = true;

                return $result;
            });
        self::assertSame('', $resolver->resolve($document->documentElement, $document->body, ''));
        self::assertSame($sizes, $calls);
        self::assertCount(0, $titles);
    }

    #[TestWith(['section'])]
    #[TestWith(['span'])]
    public function testNestedTitlesShareOverlappingPassages(string $tag): void
    {
        $pages = $nested = '';
        for ($i = 0; $i < 48; ++$i) {
            $pages .= '@page Cover'.$i.' {size:110px 140px;@top-center {content:string(t'.$i.');width:9px}}';
            $nested .= '<'.$tag.' style="string-set:t'.$i.' content()">'.($tag === 'span' ? $i.' ' : '<div>'.$i.'</div>');
        }
        $html = '<!doctype html><style>@page {size:120px 140px;margin:40px 0 0}'.$pages
            .'body {font:1px/1px Courier} aside {border-top:solid calc(12px - 10vw)}</style><aside></aside>'
            .$nested.str_repeat('WW ', 24576).str_repeat('</'.$tag.'>', 48);
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static fn () => OpeningPagination::measure($trial));
        $block = $document->querySelector('aside');
        gc_collect_cycles();
        $before = memory_get_usage();
        for ($i = 0; $i < 48; ++$i) {
            self::assertFalse($resolver->reservesSpace($block, pageName: 'Cover'.$i));
        }
        gc_collect_cycles();
        self::assertLessThan(3 * 1024 * 1024, memory_get_usage() - $before);
    }

    public function testEquivalentSheetsReuseAllNineMarginLabels(): void
    {
        $boxes = '@top-left {content:'.str_repeat('counter(page, symbols(cyclic "")) " " ', 1024).'}'
            .'@top-center {content:string(title);width:9px}';
        $positions = ['top-right', 'bottom-left', 'bottom-center', 'bottom-right', 'left-top', 'left-middle', 'left-bottom'];
        foreach ($positions as $i => $position) {
            $boxes .= '@'.$position.' {content:"'.$i.'"}';
        }
        $pages = '';
        for ($i = 0; $i < 12; ++$i) {
            $pages .= '@page Cover'.$i.' {counter-set:unused '.$i.'}';
        }
        $html = '<!doctype html><style>@page {size:150px 200px;margin:40px 20px;'.$boxes.'}'.$pages
            .'div {border-top:solid calc(12px - 10vw);string-set:title "WW"}</style><div></div>A';
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $calls = 0;
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function () use ($trial, &$calls): OpeningPagination {
                ++$calls;

                return OpeningPagination::measure($trial);
            });
        $block = $document->querySelector('div');
        $labels = new ReflectionProperty($resolver, 'openingLabels');
        $seen = [];
        for ($i = 0; $i < 12; ++$i) {
            self::assertFalse($resolver->reservesSpace($block, pageName: 'Cover'.$i));
            $cache = $labels->getValue($resolver);
            foreach ((new ReflectionProperty($cache, 'measurements'))->getValue($cache) as $label) {
                if ($label instanceof DeferredLabel) {
                    $seen[spl_object_id($label)] = $label;
                }
            }
            if ($i === 0) {
                $initial = count($seen);
                self::assertGreaterThan(0, $initial);
            }
            self::assertCount($initial, $seen);
        }
        self::assertSame(1, $calls);
    }

    public function testDistinctTitlesShareLongPassagesAcrossSheetSizes(): void
    {
        $pages = $blocks = '';
        $assignments = [];
        for ($i = 0; $i < 32; ++$i) {
            $pages .= '@page Cover'.$i.' {size:110px '.(140 + $i).'px;@top-center {content:string(t'.$i.');width:9px}}';
            $blocks .= '<p style="page:Cover'.$i.'"></p>';
            $assignments[] = 't'.$i.' content() "'.$i.'"';
        }
        $html = '<!doctype html><style>@page {size:120px 140px;margin:40px 0 0}'.$pages
            .'section {font:1px/2px Courier;string-set:'.implode(', ', $assignments).'} p {border-top:solid calc(12px - 10vw)}</style>'
            .'<section>'.$blocks.str_repeat('<div>'.str_repeat('WW ', 4096).'</div>', 6).'</section>A';
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $retained = [];
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function () use (&$retained, $trial): OpeningPagination {
                $retained[] = memory_get_usage();

                return OpeningPagination::measure($trial);
            });
        self::assertSame('', $resolver->resolve($document->documentElement, $document->body, ''));
        self::assertCount(32, $retained);
        self::assertLessThan(1024 * 1024, $retained[31] - $retained[10]);
    }

    #[TestWith(['label'])]
    #[TestWith(['mixed'])]
    #[TestWith(['title'])]
    #[TestWith(['label', true])]
    #[TestWith(['mixed', true])]
    #[TestWith(['title', true])]
    public function testPageSizesShareTheFragmentsOfAnInheritedCounterLabel(string $source, bool $varySpacing = false): void
    {
        $label = str_repeat('counter(page, symbols(cyclic "")) " " ', 1024);
        $left = match ($source) {
            'label' => $label,
            'mixed' => $label.'string(title)',
            'title' => 'string(other)',
            default => self::fail($source),
        };
        $other = $source === 'title' ? ', other '.$label : '';
        $pages = $blocks = '';
        for ($i = 0; $i < 40; ++$i) {
            $pages .= '@page Cover'.$i.' {size:110px '.(140 + $i).'px;'
                .($varySpacing ? '@top-left {word-spacing:'.$i.'px}' : '')
                .'@top-center {content:string(title);width:9px}}';
            $blocks .= '<p style="page:Cover'.$i.'"></p>';
        }
        $html = '<!doctype html><style>@page {size:120px 140px;margin:40px 0 0;@top-left {content:'.$left.'}}'
            .$pages.'section {string-set:title content()'.$other.'} p {border-top:solid calc(12px - 10vw)}</style>'
            .'<section>'.$blocks.'WW</section>';
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $retained = [];
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function () use (&$retained, $trial): OpeningPagination {
                $retained[] = memory_get_usage();

                return OpeningPagination::measure($trial);
            });
        self::assertSame('', $resolver->resolve($document->documentElement, $document->body, ''));
        self::assertCount(40, $retained);
        self::assertLessThan(4 * 1024 * 1024, $retained[39] - $retained[9]);
    }

    #[TestWith(['&quot;WW&quot;'])]
    #[TestWith(['content()'])]
    public function testTallerSheetsShareEarlierTitleAssignments(string $assignment): void
    {
        $pages = $blocks = '';
        for ($i = 0; $i < 98; ++$i) {
            $pages .= '@page Cover'.$i.' {@top-center {content:string(t'.$i.');width:9px}}';
            $blocks .= '<div style="string-set:t'.$i.' '.$assignment.'">WW</div>';
        }
        $html = '<!doctype html><style>@page {margin:0}'.$pages.'body {font:10px/10px Courier}</style>'.$blocks;
        $labels = new OpeningLabels(new MarginLayout(null));
        $snapshots = [];
        gc_collect_cycles();
        $initial = memory_get_usage();
        for ($i = 2; $i < 98; ++$i) {
            $flow = Flow::read($html, new Paper(110, 10 * ($i + 1), 0, 0));
            [, $complete, $snapshots[$i]] = $labels->snapshot(OpeningPagination::measure($flow));
            self::assertTrue($complete);
            unset($flow);
        }
        gc_collect_cycles();
        self::assertLessThan(1024 * 1024, memory_get_usage() - $initial);
        $flow = Flow::read($html, new Paper());
        foreach ($snapshots as $i => $snapshot) {
            $box = $flow->marginsFor('Cover'.$i, 0)['boxes']['top-center'];
            [, , $measure] = $labels->forBox($box, $snapshot);
            self::assertSame(2, $measure()->measure(1)[1]);
            if (isset($snapshots[$i - 1])) {
                [, , $earlier] = $labels->forBox($box, $snapshots[$i - 1]);
                self::assertSame(0, $earlier()->measure(1)[1]);
            }
        }
    }

    #[TestWith([''])]
    #[TestWith(['fallback:alternate;'])]
    #[TestWith(['', 'counter(page, empty)'])]
    #[TestWith(['', 'counter(page, empty) " " counter(page, empty)', 2047])]
    #[TestWith(['', 'counter(pages, cycle) " "', 1535, 512])]
    #[TestWith(['', '" " counter(pages, cycle) counter(pages, cycle) " " counter(pages, cycle)', 1536, 256])]
    public function testRepeatedPageCountersShareOneCyclicStyle(
        string $fallback, string $separator = '', int $length = 1024, int $copies = 1024,
    ): void {
        $html = '<style>@counter-style alternate {system:cyclic;symbols:"Y"}'
            .'@counter-style empty {system:cyclic;symbols:""}'
            .'@counter-style cycle {system:cyclic;'.$fallback.'symbols:'.str_repeat('"" ', 1023).'"X"}'
            .'@page {size:110px 140px;margin:40px 0 0;@top-left {font:10px Courier;content:'
            .str_repeat('counter(pages, cycle) '.$separator.' ', $copies).';width:9px}'
            .'@top-right {content:counter(pages);width:1px}}</style>A';
        $paper = new Paper(110, 140, 0, 40);
        $boxes = Flow::read($html, $paper)->marginsFor('', 0)['boxes'];
        $layout = new MarginLayout(null);
        $labels = array_map($layout->openingLabel(...), $boxes);
        $label = $labels['top-left'];
        self::assertCount(1, (new ReflectionProperty($label, 'styles'))->getValue($label));
        self::assertSame(1024, iterator_count(DeferredLabel::counts([$label], 0)));
        try {
            $layout->checkOpening($paper, $boxes, 0, $labels, [], false);
            self::fail();
        } catch (InvalidArgumentException $error) {
            self::assertSame(MarginLayout::WIDTH_ERROR, $error->getMessage());
        }
        self::assertCount(1, (new ReflectionProperty($label, 'runs'))->getValue($label));
        self::assertSame(0, $label->measure(1)[1]);
        self::assertSame($length, $label->measure(1024)[1]);
    }

    #[TestWith([''])]
    #[TestWith(['" "'])]
    #[TestWith(['" w"'])]
    public function testRepeatedCountersPreserveWordBoundariesAcrossPageCounts(string $separator): void
    {
        $html = '<style>@counter-style cycle {system:cyclic;symbols:"i" "j" " w " " " "" "x\'"}'
            .'@page {size:110px 140px;margin:40px 0 0;@top-left {font:10px Helvetica;letter-spacing:1px;'
            .'text-transform:capitalize;content:"i" '.str_repeat('counter(pages, cycle) '.$separator.' ', 13).' "j"}}</style>A';
        $box = Flow::read($html, new Paper())->marginsFor('', 0)['boxes']['top-left'];
        $layout = new MarginLayout('nl');
        $label = $layout->openingLabel($box);
        foreach ([1, 2, 3, 4, 5, 6, 7, 2] as $pages) {
            $text = $box['content']->text(['pages' => $pages]);
            self::assertSame($layout->openingLabel($box, [$text])->measure(1), $label->measure($pages));
        }
    }

    public function testDistinctCounterStylesCanShareAFallbackInARunningTitle(): void
    {
        $styles = '@counter-style alternate {system:cyclic;symbols:"Y"}';
        $content = '';
        for ($i = 0; $i < 256; ++$i) {
            $styles .= '@counter-style cycle'.$i.' {system:cyclic;symbols:"" "X";fallback:alternate}';
            $content .= 'counter(pages, cycle'.$i.') ';
        }
        $html = '<style>'.$styles.'@page {size:110px 140px;margin:40px 0 0;@top-left {content:string(title)}}'
            .'p {string-set:title '.$content.'}</style><p>A</p>';
        $flow = Flow::read($html, new Paper());
        $labels = new OpeningLabels(new MarginLayout(null));
        $pagination = OpeningPagination::measure($flow);
        [, , $snapshot] = $labels->snapshot($pagination);
        $keys = (new ReflectionProperty($labels, 'styleKeys'))->getValue($labels);
        self::assertCount(256, $keys);
        $ids = iterator_to_array($keys, false);
        self::assertContainsOnlyInt($ids);
        self::assertCount(256, array_unique($ids));
        self::assertSame($snapshot, $labels->snapshot($pagination)[2]);
        $box = $flow->marginsFor('', 0)['boxes']['top-left'];
        [, , $measure] = $labels->forBox($box, $snapshot);
        $label = $measure();
        self::assertSame(0, $label->measure(1)[1]);
        self::assertSame(256, $label->measure(2)[1]);
    }

    public function testARepeatedCounterStyleIsCapturedOncePerRunningTitle(): void
    {
        $html = '<style>@counter-style cycle {system:cyclic;symbols:'.str_repeat('"" ', 1023).'"X"}'
            .'@page {size:110px 140px;margin:40px 0 0;@top-left {content:string(title);width:9px}}'
            .'p {string-set:title '.str_repeat('counter(pages, cycle) ', 1024).'}</style><p>A</p>';
        $flow = Flow::read($html, new Paper());
        $labels = new OpeningLabels(new MarginLayout(null));
        [, , $snapshot] = $labels->snapshot(OpeningPagination::measure($flow));
        self::assertCount(1, (new ReflectionProperty($labels, 'styleKeys'))->getValue($labels));
        $box = $flow->marginsFor('', 0)['boxes']['top-left'];
        [, , $measure] = $labels->forBox($box, $snapshot);
        $label = $measure();
        self::assertSame(0, $label->measure(1)[1]);
        self::assertSame(1024, $label->measure(1024)[1]);
    }

    #[TestWith(['page'])]
    #[TestWith(['pages'])]
    public function testOrdinaryCountersInAVariableLabelAreBoundOnce(string $counter): void
    {
        $prefix = str_repeat('counter('.$counter.', symbols(cyclic "")) " " ', 1024);
        $html = '<style>@page {size:110px 140px;margin:40px 0 0;'
            .'@top-left {content:'.$prefix.'counter(chapter) counter(pages, lower-alpha);width:1px}}</style>A';
        $box = Flow::read($html, new Paper())->marginsFor('', 0)['boxes']['top-left'];
        $label = (new MarginLayout(null))->openingLabel($box);
        $runs = new ReflectionProperty($label, 'runs');
        $trials = 0;
        $prefixes = [];
        $measure = $label->bindCounters(['page' => 1, 'chapter' => 1]);
        foreach (DeferredLabel::counts([$label], 0) as $pages) {
            $measure($pages);
            $bound = $runs->getValue($label);
            $prefixes[spl_object_id($bound[0])] = $bound[0];
            ++$trials;
        }
        self::assertSame(8191, $trials);
        self::assertCount(2, $bound);
        self::assertCount(1, $prefixes);
        self::assertSame(2, $label->measure(1, ['page' => 1, 'chapter' => 1])[1]);
        self::assertSame(4, $label->measure(27, ['page' => 1, 'chapter' => 10])[1]);
        self::assertSame(3, $measure(27)[1]);
    }

    #[TestWith(['counter(pages)'])]
    #[TestWith(['counter(page)'])]
    public function testRepeatedTitleReferencesShareTheSameFragments(string $suffix): void
    {
        $prefix = str_repeat('counter(page, symbols(cyclic "")) " " ', 1024);
        $html = '<style>@page {size:110px 140px;margin:40px 0 0;@top-left {content:'
            .str_repeat('string(title) ', 1024).$suffix.';width:9px}}p {string-set:title '.$prefix.'}</style><p>A</p>';
        $flow = Flow::read($html, new Paper());
        $box = $flow->marginsFor('', 0)['boxes']['top-left'];
        $layout = new MarginLayout(null);
        $pagination = OpeningPagination::measure($flow);
        $strings = $pagination->titles->openingValues([], $pagination->completedPages);
        $title = $layout->openingLabel($box, $strings->fragments('title', 'first'));
        $label = $layout->openingLabel($box)->withTitles(['title first' => $title]);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $result = $label->measure(1, ['page' => 1]);
        self::assertLessThan(1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame([9600, 1, 0, false], $result);
    }

    #[TestWith([23, 128])]
    #[TestWith([57, 512])]
    public function testPageCountsShareThePendingLabelOnTheOtherEdge(int $period, int $titles): void
    {
        $symbols = static fn (int $n) => implode(' ', array_map(
            static fn (int $i) => '"'.str_repeat('X', $i).'"', range(1, $n),
        ));
        $names = array_map(static fn (int $i) => 'string(t'.$i.')', range(1, $titles));
        $html = '<style>@page {size:300px 180px;margin:40px 0;'
            .'@top-left {font:5px Courier;content:counter(pages, symbols(cyclic '.$symbols($period).'));width:1px}'
            .'@top-right {font:5px Courier;content:counter(pages, symbols(cyclic '.$symbols($period + 1).'))}'
            .'@bottom-right {font:5px Courier;content:'.implode(' " " ', $names).'}} </style>A';
        $paper = new Paper(300, 180, 0, 40, 0, 40);
        $boxes = Flow::read($html, $paper)->marginsFor('', 0)['boxes'];
        $layout = new MarginLayout(null);
        $labels = array_map($layout->openingLabel(...), $boxes);
        $label = $labels['bottom-right'];
        $pending = $layout->openingLabel($boxes['bottom-right'], [null]);
        $labels['bottom-right'] = $label->withTitles(array_fill_keys(array_keys($label->references), $pending));
        self::assertSame($period * ($period + 1), iterator_count(DeferredLabel::counts($labels, 0)));

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        try {
            $layout->checkOpening($paper, $boxes, 0, $labels, [], false);
            self::fail();
        } catch (InvalidArgumentException $error) {
            self::assertSame(MarginLayout::WIDTH_ERROR, $error->getMessage());
        }
        self::assertLessThan(5 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    #[TestWith([1024, 1])]
    #[TestWith([16384, 1])]
    #[TestWith([1024, 1024])]
    #[TestWith([1024, 1024, true])]
    #[TestWith([1024, 1024, true, true])]
    public function testCapitalizedTitlesShareRepeatedPendingPassages(
        int $references, int $copies, bool $mixed = false, bool $second = false,
    ): void {
        $html = '<style>@page {@top-left {font:10px Helvetica;text-transform:capitalize;content:string(title)}}</style>A';
        $box = Flow::read($html, new Paper())->marginsFor('', 0)['boxes']['top-left'];
        $layout = new MarginLayout(null);
        $label = static function (int $references, int $copies) use ($layout, $box, $mixed, $second): DeferredLabel {
            $parts = array_fill(0, $references, ['string' => 'title', 'position' => 'first']);
            $passages = $mixed ? array_merge(...array_fill(0, $copies, [null, ' ', null])) : array_fill(0, $copies, null);
            $titles = ['title first' => $layout->openingLabel($box, $passages)];
            if ($second) {
                $parts[] = ['string' => 'other', 'position' => 'first'];
                $titles['other first'] = $layout->openingLabel($box, [null]);
            }

            return $layout->openingLabel($box, $parts)->withTitles($titles);
        };

        $pending = $label($references, $copies);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $key = $pending->measure(1)[4]['label'];
        $limit = match (true) {
            $second => 5,
            $mixed => 2,
            default => 1,
        };
        self::assertLessThan($limit * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame($key, $label(intdiv($references, 2), 2 * $copies)->measure(1)[4]['label']);
        self::assertNotSame($key, $label($references - 1, $copies)->measure(1)[4]['label']);
    }

    #[TestWith([128])]
    #[TestWith([1024])]
    #[TestWith([4096])]
    public function testMixedSeparatorsShareDefinitionsAcrossTwoUnfinishedTitles(int $count): void
    {
        $html = '<style>@page {@top-left {font:10px Helvetica;content:string(title)}}</style>A';
        $box = Flow::read($html, new Paper())->marginsFor('', 0)['boxes']['top-left'];
        $layout = new MarginLayout(null);
        $parts = array_fill(0, $count, ['string' => 'title', 'position' => 'first']);
        $parts[] = ['string' => 'other', 'position' => 'first'];
        $label = $layout->openingLabel($box, $parts)->withTitles([
            'title first' => $layout->openingLabel($box, array_merge(...array_fill(0, $count, [null, ' ', null]))),
            'other first' => $layout->openingLabel($box, [null]),
        ]);

        $pattern = $label->titlePattern($label->measure(1)[4]);
        self::assertSame(['title first' => 2 * $count * $count, 'other first' => 1], $pattern['sources']);
        self::assertLessThan(5 * $count, count($pattern['pieces']));
        self::assertSame($count * $count, DeferredLabel::additionalSpaces($pattern, ['title first' => 'text', 'other first' => 'empty']));
        self::assertSame(0, DeferredLabel::additionalSpaces($pattern, ['title first' => 'space', 'other first' => 'text']));
    }

    public function testARepeatedTitleKeepsItsContextAndPageCount(): void
    {
        $html = '<style>@page {size:200px 140px;margin:40px 0 0;@top-left {content:"a" string(title) " " string(title);'
            .'text-transform:capitalize;font:16px Helvetica}}p {string-set:title "w" counter(pages, lower-alpha)}</style><p>A</p>';
        $flow = Flow::read($html, new Paper());
        $box = $flow->marginsFor('', 0)['boxes']['top-left'];
        $layout = new MarginLayout(null);
        $pagination = OpeningPagination::measure($flow);
        $strings = $pagination->titles->openingValues([], $pagination->completedPages);
        $title = $layout->openingLabel($box, $strings->fragments('title', 'first'));
        $measure = $layout->openingLabel($box)->withTitles(['title first' => $title])->bindCounters([]);
        foreach ([1, 9, 27, 5, 703, 1] as $pages) {
            $counters = ['pages' => $pages];
            $known = $pagination->titles->openingValues($counters, $pagination->completedPages);
            $text = $box['content']->text($counters, $known);
            self::assertSame($layout->openingLabel($box, [$text])->measure(1), $measure($pages));
        }
    }

    public function testFixedRunsKeepTheirCapitalizationAndSpaceAcrossChangingCounts(): void
    {
        $html = '<html lang="nl"><style>@page {size:300px 140px;margin:40px 0 0;'
            .'@top-left {content:counter(pages, symbols(cyclic "i" " " "")) counter(chapter, lower-alpha) "a "'
            .'counter(pages, lower-alpha);font:16px Helvetica;text-transform:capitalize;letter-spacing:1px}}'
            .'</style>A</html>';
        $box = Flow::read($html, new Paper())->marginsFor('', 0)['boxes']['top-left'];
        $layout = new MarginLayout('nl');
        $label = $layout->openingLabel($box);
        $measure = $label->bindCounters(['chapter' => 10]);
        foreach ([1, 2, 3, 4, 26, 27, 28, 29] as $pages) {
            $parts = $box['content']->fragments(['pages' => $pages, 'chapter' => 10], null, false);
            self::assertSame($layout->openingLabel($box, $parts)->measure(1), $measure($pages));
        }
    }

    public function testInvariantTitlesNeedOneMeasurementAcrossAllPageCounts(): void
    {
        $prefix = str_repeat('counter(page, symbols(cyclic "")) " " ', 1024);
        $html = '<style>@page {size:110px 140px;margin:40px 0 0;'
            .'@top-left {content:'.$prefix.'string(title)} @top-right {content:counter(pages, lower-alpha);width:1px}}'
            .'p {string-set:title counter(chapter)}</style><p>A</p>';
        $flow = Flow::read($html, new Paper());
        $boxes = $flow->marginsFor('', 0)['boxes'];
        $layout = new MarginLayout(null);
        $pagination = OpeningPagination::measure($flow);
        $strings = $pagination->titles->openingValues([], $pagination->completedPages);
        $title = $layout->openingLabel($boxes['top-left'], $strings->fragments('title', 'first'));
        $label = $layout->openingLabel($boxes['top-left'])->withTitles(['title first' => $title]);
        $neighbor = $layout->openingLabel($boxes['top-right']);
        $fixed = new ReflectionProperty($label, 'fixed');
        $misses = $trials = 0;
        foreach (DeferredLabel::counts([$label, $neighbor], 0) as $pages) {
            if ($fixed->getValue($label) === null) {
                self::assertSame(1, ++$misses);
            }
            $label->measure($pages, ['chapter' => 1]);
            ++$trials;
        }
        self::assertSame(8191, $trials);
        self::assertSame(1, $misses);
        self::assertSame(1, $label->measure(1, ['chapter' => 1])[1]);
        self::assertSame(2, $label->measure(1, ['chapter' => 10])[1]);
        $variable = $layout->openingLabel($boxes['top-left'], MarginContent::parse('counter(pages)', [])->fragments([], null, true));
        $rebound = $label->withTitles(['title first' => $variable]);
        self::assertSame(1, $rebound->measure(1)[1]);
        self::assertSame(2, $rebound->measure(10)[1]);
    }

    public function testAnImpossiblePageCountFailsBeforeOpeningLayout(): void
    {
        $css = '@page {size:120px 140px;margin:40px 0 0} @page Cover {size:110px 140px;'
            .'@top-center {font:16px Helvetica;content:counter(pages);width:5px}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)}';
        $document = HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style><div></div>A');
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => self::fail());
        self::assertSame('', $resolver->resolve($document->documentElement, $document->body, ''));
    }
}
