<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use InvalidArgumentException;
use OutOfBoundsException;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\ListSymbol;
use PocketArc\Galley\Html\ElementStrings;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\Layout\BlockStrings;
use PocketArc\Galley\Layout\BorderGroup;
use PocketArc\Galley\Layout\BorderSide;
use PocketArc\Galley\Layout\Bullet;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\Outline;
use PocketArc\Galley\Layout\PageCounters;
use PocketArc\Galley\Layout\PatternedLine;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\RunningStrings;
use PocketArc\Galley\Layout\TextLine;
use RuntimeException;

final class PdfWriter
{
    private const float POINTS_PER_PX = Paper::POINTS_PER_PX;
    private const int WAVE_WIDTH = 96;

    // Acrobat limits strings to 65,535 decoded bytes (PDF Reference 1.4, Table C.1).
    public const int MAX_STRING_BYTES = 65535;
    public const int MAX_ARRAY_ITEMS = 8191;
    public const int MAX_PAGES = self::MAX_ARRAY_ITEMS;

    private const string BINARY_COMMENT = "%\xe2\xe3\xcf\xd3\n";
    private const string FLATE = ' /Filter /FlateDecode';

    private bool $binary = false;
    private bool $usesWave = false;
    private array $opacities = [];
    private array $groupNames = [];
    private array $groups = [];

    private function __construct(private readonly bool $compress)
    {
        if ($compress && !function_exists('gzcompress')) {
            throw new RuntimeException("PHP's `gzcompress()` is unavailable. Enable the zlib extension"
                ." and ensure `gzcompress` is not listed in `disable_functions`.");
        }
    }

    public static function write(
        iterable $pages, Flow $flow, bool $compress = false, ?InitialView $initialView = null,
    ): array {
        return (new self($compress))->document($pages, $flow, $initialView);
    }

    private function document(iterable $pages, Flow $flow, ?InitialView $initialView): array
    {
        $font = $flow->font;
        $defaultLanguage = $flow->language ?? '';
        $lang = $defaultLanguage === '' ? '' : " /Lang ({$defaultLanguage})";
        // Pages inherit the first sheet's MediaBox from the page tree.
        $mediaBox = self::pageBox($flow->paper, $flow->paper->mediaExtensionPt);
        $papers = [];
        $objects = [
            1 => '',
            2 => '',
            3 => '',
            4 => '<< /Type /StructTreeRoot /K 5 0 R /ParentTree 6 0 R >>',
            5 => '',
            6 => '',
        ];

        $infoId = null;
        $preferences = $flow->title === '' ? '' : ' /ViewerPreferences << /DisplayDocTitle true >>';
        $info = self::documentInfo($flow);
        if ($info !== null) {
            $objects[] = $info;
            $infoId = count($objects);
        }

        $bookmarks = new PdfOutline();
        $links = new PdfLinks();
        $openingTarget = $initialView?->target === null ? null : $flow->trackTarget($initialView->target);
        $strings = new RunningStrings();
        $kids = [];
        $parentTree = [];
        $paragraphIds = [];
        $parts = [];
        $needsPageNumbers = $flow->needsPageNumbers();
        // Each font has an odd resource number. The next number is reserved for the same font
        // with a case mapping that restores the original text on extraction.
        $fontIds = [$font->value => 1];
        $mapped = [];
        $deferred = [];
        foreach ($pages as [$paper, $page, $pageName]) {
            $pageIndex = count($kids);
            // PDF 1.4 Appendix C limits arrays to 8,191 elements. Both the page tree's Kids array
            // and a paragraph's K array can have one entry per page.
            if ($pageIndex >= self::MAX_PAGES) {
                throw new PageLimitExceeded();
            }
            $pageId = count($objects) + 1;
            $contentId = $pageId + 1;
            if ($pageIndex === 0) {
                $links->start($paper, $pageId);
            }
            $kids[] = "{$pageId} 0 R";
            $papers[] = $paper;
            $sheet = self::pageBox($paper, $paper->mediaExtensionPt);
            $override = $sheet === $mediaBox ? '' : ' /MediaBox '.$sheet;
            if ($paper->bleedPt !== 0.0 || $paper->marks !== PageMarks::None) {
                $override .= ' /TrimBox '.self::pageBox($paper).' /BleedBox '.self::pageBox($paper, $paper->bleedPt);
            }
            if ($paper->orientation !== PageOrientation::Upright) {
                $override .= ' /Rotate '.$paper->orientation->clockwiseDegrees();
            }
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R{$override} /StructParents {$pageIndex} /Contents {$contentId} 0 R >>";
            $objects[$contentId] = '';

            $parents = [];
            // PDF coordinates start at the bottom left. Keep the top edge fixed when the physical height differs from the layout height.
            $delta = $paper->heightPt - $paper->heightPx * self::POINTS_PER_PX;
            $stream = $delta === 0.0 ? '' : sprintf("1 0 0 1 0 %.6F cm\n", $delta);
            $pageBackground = $flow->pageBackgroundFor($pageName, $pageIndex);
            $pageVisible = $flow->pageVisible($pageName, $pageIndex);
            if ($pageVisible && $pageBackground !== null) {
                $extension = max(0.0, $paper->bleedPt) / self::POINTS_PER_PX;
                $stream .= $this->drawPaint(new Rectangle($pageBackground, -$extension, -$extension,
                    $paper->widthPt / self::POINTS_PER_PX + 2 * $extension,
                    $paper->heightPt / self::POINTS_PER_PX + 2 * $extension), $paper);
            }
            $backgroundLength = strlen($stream);
            if ($flow->background !== null) {
                $canvas = self::canvasBackground($paper, $flow->background, $flow->backgroundClip);
                $trim = $paper->bleedPt > 0 ? new Clip(0, 0, $paper->widthPt / self::POINTS_PER_PX,
                    $paper->heightPt / self::POINTS_PER_PX) : null;
                $stream .= $this->drawPaint($canvas, $paper, $trim);
            }
            if ($pageVisible && $paper->hasBorder()) {
                $stream .= $this->drawPageBorder($paper, $flow->pageBorderColorsFor($pageName, $pageIndex),
                    $flow->pageBorderStylesFor($pageName, $pageIndex));
            }
            $paragraphs = [];
            $outlines = [];
            foreach ($page as $item) {
                if ($item instanceof Rectangle || $item instanceof BorderSide || $item instanceof BorderGroup) {
                    $stream .= $this->drawPaint($item, $paper);
                } elseif ($item instanceof Outline) {
                    $outlines[] = $item;
                } elseif ($item instanceof Bullet) {
                    $stream .= self::clipped(self::drawBullet($item, $paper), $item->clip, $paper);
                } elseif ($item instanceof ElementStrings || $item instanceof BlockStrings) {
                    if ($item->target !== null) {
                        $links->destination($item->target, $paper, $pageId);
                    }
                    if ($item->assignments !== []) {
                        $strings->collect($pageIndex, $paragraphs === [], $item);
                    }
                } else {
                    if ($item->stringBlocks !== []) {
                        $strings->append($item, $defaultLanguage);
                    }
                    $paragraphs[$item->structure ?? $item->paragraph][] = $item;
                }
            }
            if (count($paragraphs) > self::MAX_ARRAY_ITEMS) {
                throw new InvalidArgumentException('A page can contain up to 8,191 paragraph and heading tags combined.');
            }
            foreach ($paragraphs as $paragraph => $lines) {
                $role = $lines[0]->role->name;
                $bookmark = $lines[0]->bookmark;
                $initial = '';
                if (!isset($paragraphIds[$paragraph])) {
                    // An empty first line has no initial, even if the bookmark targets a later line.
                    if ($bookmark?->needsInitial) {
                        $initial = $lines[0]->firstLetter($defaultLanguage);
                    }
                    $id = count($objects) + 1;
                    $paragraphIds[$paragraph] = $id;
                    // Galley omits HTML sections from the PDF structure tree, so paragraphs and headings
                    // can't inherit a section's language.
                    $tag = $lines[0]->language?->tag;
                    $language = $tag !== null && strcasecmp($tag, $defaultLanguage) !== 0 ? " /Lang ({$tag})" : '';
                    $parts[$id] = ['role' => $role, 'language' => $language, 'fragments' => []];
                    $objects[] = '';
                }
                $id = $paragraphIds[$paragraph];
                [$behind, $strikes] = $this->drawDecorations($lines, $paper);
                $stream .= $behind;
                $linked = array_any($lines, static fn (TextLine $line) => $line->linkChanges !== []);
                if (!$linked) {
                    $mcid = count($parents);
                    $parents[] = "{$id} 0 R";
                    $parts[$id]['fragments'][] = "<< /Type /MCR /Pg {$pageId} 0 R /MCID {$mcid} >>";
                    PdfLinks::checkCount(count($parents));
                    PdfLinks::checkCount(count($parts[$id]['fragments']));
                    $stream .= "/{$role} << /MCID {$mcid} >> BDC\n";
                }
                // PDF clipping paths must be set outside a text object. A single tagged paragraph can have different clips on successive lines.
                $text = '';
                $clip = null;
                foreach ($lines as $index => $line) {
                    if ($bookmark !== null && $line->text !== '') {
                        // PDF destinations use unrotated page coordinates.
                        $left = $paper->orientation === PageOrientation::RotateLeft ? $paper->widthPt : 0;
                        $offset = $paper->orientation === PageOrientation::RotateRight
                            ? -$line->belowBaselinePx : $line->baselineOffsetPx;
                        $top = $paper->heightPt - ($line->baselinePx - $offset) * self::POINTS_PER_PX;
                        $bookmarks->add($id, $bookmark, $pageId,
                            $left, $top, $line, $initial);
                    }
                    $next = $lines[$index + 1] ?? null;
                    $endOfBlock = $next !== null && $line->paragraph !== $next->paragraph && $line->text !== '';
                    foreach ([...$line->markers, $line] as $part) {
                        if ($part->clip !== $clip && $text !== '') {
                            $stream .= self::clipped("BT\n".$text."ET\n", $clip, $paper);
                            $text = '';
                        }
                        $clip = $part->clip;
                        $tags = $linked
                            ? $links->tags($part, $paper, $pageId, $id, $objects, $parents, $parts[$id]['fragments'])
                            : [];
                        $text .= self::drawLine($part, $paper, $fontIds, $mapped, $part === $line && $endOfBlock, $tags);
                    }
                }
                $stream .= self::clipped("BT\n".$text."ET\n", $clip, $paper).($linked ? '' : "EMC\n").$strikes;
            }
            // Outlines paint after all text on each sheet and can overlap nearby text.
            foreach ($outlines as $item) {
                $stream .= $this->drawOutline($paper, $item);
            }
            $outline = $flow->pageOutlineFor($pageName, $pageIndex);
            if ($pageVisible && $outline !== null) {
                $stream .= $this->drawOutline($paper, new Outline($paper->marginLeftPx, $paper->marginTopPx,
                    $paper->widthInsideMarginsPx, $paper->heightInsideMarginsPx, ...$outline));
            }
            $parentTree[] = $pageIndex.' ['.implode(' ', $parents).']';
            if (!$needsPageNumbers) {
                $objects[$contentId] = $this->pageStream($stream, $paper);
                continue;
            }
            // Keep each page's body stream so we can free its layout before counter(pages) is known.
            $deferred[$contentId] = [$pageId, $pageName, $backgroundLength];
            $objects[$contentId] = $stream;
        }

        $margins = null;
        $labels = new PdfPageLabels();
        $index = 0;
        $sequence = new PageCounters($flow->initialCounters());
        foreach ($deferred as $contentId => [$pageId, $name, $backgroundLength]) {
            $paper = $papers[$index];
            $rules = $flow->marginsFor($name, $index);
            $counters = $sequence->advance($rules);
            $number = $counters['page'];
            $boxes = $rules['boxes'];
            foreach ($boxes as $position => $box) {
                $boxes[$position]['counters'] = PageCounters::forBox($counters, $box);
            }
            $labels->add($index, $number, $boxes);
            $strings->advance($index, count($papers), $counters, $index === 0 ? $flow->metadataStrings() : []);
            $bookmarks->resolveCounters($pageId, count($papers), $counters);
            $stream = $objects[$contentId];
            if ($boxes !== []) {
                $margins ??= new MarginLayout($flow->language, $strings);
                $below = '';
                foreach ($margins->layers($paper, $boxes, $number, count($papers), $counters) as [$level, $items]) {
                    $layer = $this->drawMarginBox($items, $paper, $fontIds, $mapped);
                    if ($level < 0) {
                        $below .= $layer;
                    } else {
                        $stream .= $layer;
                    }
                }
                if ($below !== '') {
                    // The page border and document share stack level zero.
                    // Margin boxes with a negative z-index still paint above the page background.
                    $stream = substr_replace($stream, $below, $backgroundLength, 0);
                }
            }
            $objects[$contentId] = $this->pageStream($stream, $paper);
            ++$index;
        }
        unset($deferred);

        $links->write($objects, $parentTree);
        $destinations = $links->namedDestinations($objects);
        $names = $destinations === [] ? '' : ' /Names << /Dests '.self::indexTree($objects, $destinations, 'Names').' >>';
        // Use the final-pass position because pagination retries can move the target.
        $position = $openingTarget === null ? null : $links->positionFor($openingTarget, $initialView->zoomPercent);
        unset($destinations, $links);
        $fonts = $this->fontResources($objects, $fontIds, $mapped);
        $xObjects = [];
        if ($this->usesWave) {
            $objects[] = $this->waveForm();
            $xObjects[] = '/Wave '.count($objects).' 0 R';
        }
        $this->groupNames = [];
        foreach ($this->groups as $name => [$stream, $entries]) {
            $objects[] = $this->contentStream($stream, $entries);
            $xObjects[] = $name.' '.count($objects).' 0 R';
            unset($this->groups[$name]);
        }
        $forms = $xObjects === [] ? '' : ' /XObject << '.implode(' ', $xObjects).' >>';
        $states = $this->opacities === [] ? '' : ' /ExtGState << '.implode(' ', $this->opacities).' >>';
        // The PDF /All colorant prints marks on every separation, including spot colors,
        // so omitting marks from any separation produces inconsistent output.
        $colors = array_any($papers, static fn (Paper $paper) => $paper->marks !== PageMarks::None)
            ? ' /ColorSpace << /Registration [/Separation /All /DeviceGray'
                .' << /FunctionType 2 /Domain [0 1] /C0 [1] /C1 [0] /N 1 >>] >>' : '';
        $objects[2] = '<< /Type /Pages /Count '.count($kids).' /Kids ['.implode(' ', $kids).']'
            ." /MediaBox {$mediaBox} /Resources << /Font << {$fonts} >>{$forms}{$states}{$colors} >> >>";
        $objects[5] = '<< /Type /StructElem /S /Document /P 4 0 R /K ['.self::documentKids($objects, $parts).'] >>';
        $objects[6] = self::indexTree($objects, $parentTree, 'Nums');
        $ranges = $labels->ranges();
        $labelEntry = $ranges === [] ? '' : ' /PageLabels '.self::indexTree($objects, $ranges, 'Nums');
        $outlineEntry = $bookmarks->write($objects);
        $view = $initialView === null ? '' : self::initialView($initialView, $kids, $papers, $outlineEntry !== '', $position);
        $objects[1] = "<< /Type /Catalog /Pages 2 0 R{$lang}{$preferences}{$outlineEntry}{$labelEntry}{$names}{$view}"
            .' /MarkInfo << /Marked true >> /StructTreeRoot 4 0 R >>';

        unset($parts, $parentTree, $kids, $paragraphIds, $labels, $ranges, $bookmarks, $strings);

        return [$this->serialize($objects, $infoId), $papers];
    }

    private static function initialView(
        InitialView $view, array $pages, array $papers, bool $hasBookmarks, ?string $position,
    ): string {
        $entries = '';
        if ($view->target !== null) {
            if ($position === null) {
                throw new OutOfBoundsException('The opening target must match an HTML ID or anchor name that has a position in the PDF.');
            }
            $entries .= ' /OpenAction '.$position;
        } elseif ($view->page !== null || $view->zoomPercent !== null || $view->fit !== null) {
            // Page labels can repeat, and blank sheets count toward physical page references.
            $index = ($view->page ?? 1) - 1;
            $page = $pages[$index]
                ?? throw new OutOfBoundsException('The opening page must not exceed the number of sheets in the PDF.');
            $entries .= ' /OpenAction '.($view->zoomPercent === null
                ? self::fittedPage($page, $papers[$index], $view->fit ?? PageFit::Sheet)
                : (new PdfDestination($page, $papers[$index]))->output($view->zoomPercent));
        }
        if ($view->panel !== null && ($view->panel !== NavigationPanel::Bookmarks || $hasBookmarks)) {
            $entries .= ' /PageMode /'.$view->panel->value;
        }
        if ($view->layout !== null) {
            $entries .= ' /PageLayout /'.$view->layout->name;
        }

        return $entries;
    }

    private static function fittedPage(string $page, Paper $paper, PageFit $fit): string
    {
        // The PDF viewer interprets the destination in the sheet's original coordinates before applying rotation.
        // The sheet includes bleed and printer's marks. The trim box starts at the origin.
        $extension = $paper->mediaExtensionPt;
        $view = match ($fit) {
            PageFit::Sheet => '/Fit',
            PageFit::Width => sprintf('/FitH %.6F', $paper->heightPt + $extension),
            PageFit::Height => sprintf('/FitV %.6F', -$extension),
            PageFit::Trim => sprintf('/FitR 0 0 %.6F %.6F', $paper->widthPt, $paper->heightPt),
            PageFit::PrintableArea => sprintf('/FitR %.6F %.6F %.6F %.6F',
                $paper->printableLeftPx * self::POINTS_PER_PX,
                max(0, $paper->heightPt - ($paper->printableTopPx + $paper->printableHeightPx) * self::POINTS_PER_PX),
                min($paper->widthPt, ($paper->printableLeftPx + $paper->printableWidthPx) * self::POINTS_PER_PX),
                $paper->heightPt - $paper->printableTopPx * self::POINTS_PER_PX),
        };

        return "[{$page} {$view}]";
    }

    private function drawMarginBox(array $items, Paper $paper, array &$fontIds, array &$mapped): string
    {
        $stream = '';
        foreach ($items as $item) {
            if ($item instanceof Rectangle || $item instanceof BorderSide || $item instanceof BorderGroup) {
                $stream .= $this->drawPaint($item, $paper);
            } elseif ($item instanceof Outline) {
                $stream .= $this->drawOutline($paper, $item);
            } else {
                [$behind, $strikes] = $this->drawDecorations([$item], $paper);
                $stream .= $behind."/Artifact << /Type /Pagination >> BDC\nBT\n"
                    .self::drawLine($item, $paper, $fontIds, $mapped)."ET\nEMC\n".$strikes;
            }
        }

        return $stream;
    }

    private function contentStream(string $stream, string $entries = ''): string
    {
        $separator = '';
        if ($this->compress && strlen($stream) > strlen(self::FLATE) + 1) {
            $encoded = gzcompress($stream);
            if ($encoded === false) {
                throw new RuntimeException('PHP failed to compress the PDF stream.');
            }
            // Include the filter, separator, and first binary header comment when comparing compressed sizes.
            $overhead = strlen(self::FLATE) + 1 + ($this->binary ? 0 : strlen(self::BINARY_COMMENT));
            if (strlen($encoded) + $overhead < strlen($stream)) {
                $this->binary = true;
                $entries .= self::FLATE;
                $stream = $encoded;
                $separator = "\n";
            }
        }

        // Set `/Length` to the encoded payload size, excluding the newline before `endstream`.
        return '<<'.$entries.' /Length '.strlen($stream)." >>\nstream\n{$stream}{$separator}endstream";
    }

    private function fontResources(array &$objects, array $fontIds, array $mapped): string
    {
        $resources = [];
        $mapId = null;
        foreach ($fontIds as $name => $id) {
            $font = "<< /Type /Font /Subtype /Type1 /BaseFont /{$name} /Encoding /WinAnsiEncoding";
            $objectId = $id === 1 ? 3 : count($objects) + 1;
            $objects[$objectId] = $font.' >>';
            $resources[] = "/F{$id} {$objectId} 0 R";
            if (isset($mapped[$id])) {
                if ($mapId === null) {
                    $objects[] = $this->contentStream(self::caseMap());
                    $mapId = count($objects);
                }
                $objects[] = $font." /ToUnicode {$mapId} 0 R >>";
                $resources[] = '/F'.($id + 1).' '.count($objects).' 0 R';
            }
        }

        return implode(' ', $resources);
    }

    private static function caseMap(): string
    {
        return <<<'CMAP'
            /CIDInit /ProcSet findresource begin
            12 dict begin
            begincmap
            /CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def
            /CMapName /Galley-Case-UCS def
            /CMapType 2 def
            1 begincodespacerange
            <00> <FF>
            endcodespacerange
            2 beginbfrange
            <41> <5A> <0061>
            <61> <7A> <0041>
            endbfrange
            4 beginbfrange
            <C0> <D6> <00E0>
            <D8> <DE> <00F8>
            <E0> <F6> <00C0>
            <F8> <FE> <00D8>
            endbfrange
            8 beginbfchar
            <8A> <0161>
            <8C> <0153>
            <8E> <017E>
            <9A> <0160>
            <9C> <0152>
            <9E> <017D>
            <9F> <00FF>
            <FF> <0178>
            endbfchar
            endcmap
            CMapName currentdict /CMap defineresource pop
            end
            end

            CMAP;
    }

    private static function pageBox(Paper $paper, float $extension = 0.0): string
    {
        // Use the trim corner as the origin so text and bookmark destinations retain their original positions with bleed.
        $start = $extension === 0.0 ? '0' : self::formatPoints(-$extension);

        return sprintf('[%s %s %s %s]', $start, $start,
            self::formatPoints(round($paper->widthPt + $extension, 6)),
            self::formatPoints(round($paper->heightPt + $extension, 6)));
    }

    private function pageStream(string $stream, Paper $paper): string
    {
        // Late margin labels must be included in the clip because otherwise they can cover the marks
        // or extend beyond a negative bleed.
        if ($paper->bleedPt < 0 || $paper->marks !== PageMarks::None) {
            $inset = self::formatPoints(-$paper->bleedPt);
            $width = self::formatPoints(round($paper->widthPt + 2 * $paper->bleedPt, 6));
            $height = self::formatPoints(round($paper->heightPt + 2 * $paper->bleedPt, 6));
            $stream = "q\n{$inset} {$inset} {$width} {$height} re W n\n".$stream."Q\n";
        }

        if ($paper->marks !== PageMarks::None) {
            $stream .= "/Artifact BMC\nq\n/Registration CS 1 SCN\n0.5 w\n";
            foreach ($paper->marks->lines($paper->widthPt, $paper->heightPt, $paper->bleedPt) as [$x1, $y1, $x2, $y2]) {
                $stream .= sprintf("%.6F %.6F m %.6F %.6F l\n", $x1, $y1, $x2, $y2);
            }
            $stream .= "S\nQ\nEMC\n";
        }

        return $this->contentStream($stream);
    }

    private static function documentKids(array &$objects, array $parts): string
    {
        if (count($parts) <= self::MAX_ARRAY_ITEMS) {
            return self::paragraphs($objects, $parts, 5);
        }

        $divisions = [];
        foreach (array_chunk($parts, self::MAX_ARRAY_ITEMS, true) as $group) {
            $id = count($objects) + 1;
            $children = self::paragraphs($objects, $group, $id);
            $objects[$id] = "<< /Type /StructElem /S /Div /P 5 0 R /K [{$children}] >>";
            $divisions[] = "{$id} 0 R";
        }

        return implode(' ', $divisions);
    }

    private static function paragraphs(array &$objects, array $parts, int $parentId): string
    {
        $references = [];
        foreach ($parts as $id => ['role' => $role, 'language' => $language, 'fragments' => $fragments]) {
            $references[] = "{$id} 0 R";
            $objects[$id] = "<< /Type /StructElem /S /{$role} /P {$parentId} 0 R{$language} /K ["
                .implode(' ', $fragments).'] >>';
        }

        return implode(' ', $references);
    }

    private static function indexTree(array &$objects, array $pairs, string $entry): string
    {
        // PDF 1.4 limits arrays to 8,191 entries and leaves to 4,095 key-value pairs.
        $capacity = intdiv(self::MAX_ARRAY_ITEMS, 2);
        if (count($pairs) <= $capacity) {
            return "<< /{$entry} [".implode(' ', $pairs).'] >>';
        }

        $leaves = [];
        foreach (array_chunk($pairs, $capacity, true) as $leaf) {
            $limits = array_key_first($leaf).' '.array_key_last($leaf);
            $objects[] = "<< /Limits [{$limits}] /{$entry} [".implode(' ', $leaf).'] >>';
            $leaves[] = count($objects).' 0 R';
        }

        return '<< /Kids ['.implode(' ', $leaves).'] >>';
    }

    private static function documentInfo(Flow $flow): ?string
    {
        $metadata = $flow->metadata();
        $fields = [
            'title' => 'Title', 'author' => 'Author', 'description' => 'Subject',
            'keywords' => 'Keywords', 'generator' => 'Creator',
        ];
        $entries = [];
        foreach ($fields as $name => $field) {
            if ($metadata[$name] !== '') {
                $entries[] = '/'.$field.' <'.self::encodeTextString($field, $metadata[$name]).'>';
            }
        }

        return $entries === [] ? null : '<< '.implode(' ', $entries).' >>';
    }

    public static function encodeTextString(string $field, string $value): string
    {
        // Malformed UTF-8 must be rejected before continuation bytes are read.
        $unicode = preg_match('/[^\x20-\x7e]/u', $value);
        if ($unicode === false) {
            throw new InvalidArgumentException('Use valid UTF-8 for PDF text strings.');
        }
        if ($unicode === 1) {
            $encoded = "\xfe\xff";
            self::appendUtf16($encoded, $value);
            $value = $encoded;
        }
        if (strlen($value) > self::MAX_STRING_BYTES) {
            if ($field === 'Dests') {
                throw new InvalidArgumentException('A PDF destination name cannot exceed 65,535 bytes.');
            }
            throw new InvalidArgumentException("The encoded value of the PDF {$field} field exceeds 65,535 bytes.");
        }

        return bin2hex($value);
    }

    public static function unicodeBookmark(iterable $parts): string
    {
        $encoded = "\xfe\xff";
        foreach ($parts as $part) {
            if (preg_match('//u', $part) !== 1) {
                throw new InvalidArgumentException('Use valid UTF-8 for PDF text strings.');
            }
            self::appendUtf16($encoded, $part);
            if (strlen($encoded) > self::MAX_STRING_BYTES) {
                // Reserve three periods for the overflow marker and remove a trailing high surrogate so the label ends at a complete character.
                $suffix = "\x00.\x00.\x00.";
                $end = self::MAX_STRING_BYTES - 1 - strlen($suffix);
                if ((ord($encoded[$end - 2]) & 0xfc) === 0xd8) {
                    $end -= 2;
                }
                $encoded = substr($encoded, 0, $end).$suffix;
                break;
            }
        }

        return bin2hex($encoded);
    }

    // PDF 1.4 section 3.8.1 requires Unicode text strings to use a byte order mark and big-endian UTF-16.
    private static function appendUtf16(string &$encoded, string $value): void
    {
        for ($i = 0; $i < strlen($value); ++$i) {
            $code = ord($value[$i]);
            if ($code >= 0x80) {
                $count = $code < 0xe0 ? 1 : ($code < 0xf0 ? 2 : 3);
                $code &= 0x3f >> $count;
                for ($j = 0; $j < $count; ++$j) {
                    $code = ($code << 6) | (ord($value[++$i]) & 0x3f);
                }
            }
            if ($code <= 0xffff) {
                $encoded .= pack('n', $code);
            } else {
                $code -= 0x10000;
                $encoded .= pack('nn', 0xd800 + ($code >> 10), 0xdc00 + ($code & 0x3ff));
            }
            if (strlen($encoded) > self::MAX_STRING_BYTES) {
                break;
            }
        }
    }

    private static function colorOperator(string $color, bool $stroke = false): string
    {
        if (!preg_match('/\A[0-9a-f]{6}(?:[0-9a-f]{2})?\z/i', $color)) {
            throw new InvalidArgumentException('The PDF fill color is invalid.');
        }

        return sprintf(
            "%.6F %.6F %.6F %s\n",
            hexdec(substr($color, 0, 2)) / 255,
            hexdec(substr($color, 2, 2)) / 255,
            hexdec(substr($color, 4, 2)) / 255,
            $stroke ? 'RG' : 'rg',
        );
    }

    private static function canvasBackground(Paper $paper, string $color, string $clip): Rectangle
    {
        return match ($clip) {
            'content-box' => new Rectangle($color, $paper->printableLeftPx, $paper->printableTopPx,
                $paper->printableWidthPx, $paper->printableHeightPx),
            'padding-box' => new Rectangle($color,
                $paper->marginLeftPx + $paper->borderLeftPx, $paper->marginTopPx + $paper->borderTopPx,
                $paper->widthInsideMarginsPx - $paper->borderLeftPx - $paper->borderRightPx,
                $paper->heightInsideMarginsPx - $paper->borderTopPx - $paper->borderBottomPx),
            default => new Rectangle($color, $paper->marginLeftPx, $paper->marginTopPx,
                $paper->widthInsideMarginsPx, $paper->heightInsideMarginsPx),
        };
    }

    private function drawPageBorder(Paper $paper, array $colors, array $styles): string
    {
        $widths = [$paper->borderTopPx, $paper->borderRightPx, $paper->borderBottomPx, $paper->borderLeftPx];
        $visible = array_intersect_key($colors, array_filter($widths));
        if (count(array_unique($visible)) > 1
            || array_diff(array_intersect_key($styles, $visible), ['solid']) !== []) {
            $stream = '';
            foreach (BorderGroup::layers($colors, $widths, $paper->marginLeftPx, $paper->marginTopPx,
                $paper->widthInsideMarginsPx, $paper->heightInsideMarginsPx, $styles) as $shape) {
                $stream .= $this->drawPaint($shape, $paper);
            }

            return $stream;
        }
        $color = $visible[array_key_first($visible)];
        if ($color === Color::TRANSPARENT) {
            return '';
        }
        $left = $paper->marginLeftPx;
        $bottom = $paper->marginBottomPx;
        $right = $paper->widthPx - $paper->marginRightPx;
        $top = $paper->heightPx - $paper->marginTopPx;

        $stream = self::drawFrame($color, [$left, $bottom, $right, $top], [
            $left + $paper->borderLeftPx, $bottom + $paper->borderBottomPx,
            $right - $paper->borderRightPx, $top - $paper->borderTopPx,
        ]);

        return $this->paintOpacity($stream, $color);
    }

    private function drawOutline(Paper $paper, Outline $outline): string
    {
        $color = $outline->color;
        $width = $outline->thicknessPx;
        $left = $outline->leftPx;
        $top = $paper->heightPx - $outline->topPx;
        // A large negative offset can close the gap on just one axis.
        $x = min(-$outline->offsetPx, $outline->widthPx / 2);
        $y = min(-$outline->offsetPx, $outline->heightPx / 2);
        $clip = $outline->clip;
        if (!in_array($outline->style, ['solid', 'double', 'auto'], true)) {
            $outerLeft = $left + $x - $width;
            $outerTop = $outline->topPx + $y - $width;
            $outerWidth = $outline->widthPx + 2 * ($width - $x);
            $outerHeight = $outline->heightPx + 2 * ($width - $y);
            $clip ??= new Clip(0, 0, $paper->widthPx, $paper->heightPx);
            $stream = '';
            foreach (BorderGroup::layers(array_fill(0, 4, $color), array_fill(0, 4, $width),
                $outerLeft, $outerTop, $outerWidth, $outerHeight, array_fill(0, 4, $outline->style)) as $shape) {
                $visible = $shape->clipped($clip);
                if ($visible instanceof BorderGroup) {
                    $stream .= $this->drawBorderGroup($visible, $paper, 'Outline');
                } elseif ($visible !== null) {
                    $stream .= self::drawShape($visible, $paper);
                }
            }

            return $stream;
        }
        $minX = $clip->left ?? 0;
        $maxX = $clip->right ?? $paper->widthPx;
        $minY = $paper->heightPx - ($clip->bottom ?? $paper->heightPx);
        $maxY = $paper->heightPx - ($clip->top ?? 0);
        $edge = static fn (int|float $distance) => [
            min($maxX, max($minX, $left + $x - $distance)),
            min($maxY, max($minY, $top - $outline->heightPx + $y - $distance)),
            max($minX, min($maxX, $left + $outline->widthPx - $x + $distance)),
            max($minY, min($maxY, $top - $y + $distance)),
        ];
        $stream = $outline->style === 'double'
            ? self::drawFrame($color, $edge($width / 3), $edge(0))
                .self::drawFrame($color, $edge($width), $edge(2 * $width / 3))
            : self::drawFrame($color, $edge($width), $edge(0));

        return $this->paintOpacity($stream, $color);
    }

    private function drawBorderGroup(BorderGroup $border, Paper $paper, string $prefix = 'Border'): string
    {
        $stream = '';
        $states = [];
        foreach ($border->shapes($paper->heightPx) as $shape) {
            $paint = $this->drawPaint($shape, $paper);
            if ($paint === '') {
                continue;
            }
            $stream .= $paint;
            $color = $shape instanceof Rectangle ? $shape->color : $shape->bounds->color;
            if (strlen($color) === 8) {
                $alpha = substr($color, 6);
                $states[$alpha] = $this->opacities[$alpha];
            }
        }
        if ($stream === '') {
            return '';
        }

        $group = $this->paintGroup($stream, $border->visible, $paper, $prefix, $states);

        return $border->alpha === null ? $group : $this->withOpacity($group, $border->alpha);
    }

    private function paintGroup(string $stream, Clip $area, Paper $paper, string $prefix, array $states = []): string
    {
        $box = '[0 0 '.self::points($area->right - $area->left).' '.self::points($area->bottom - $area->top).']';
        $knockout = $states === [] ? '' : ' /K true';
        $resources = $states === [] ? '' : ' /ExtGState << '.implode(' ', $states).' >>';
        $entries = " /Type /XObject /Subtype /Form /BBox {$box}"
            ." /Group << /S /Transparency /I true{$knockout} /CS /DeviceRGB >> /Resources <<{$resources} >>";
        $name = $this->groupNames[$entries][$stream] ?? null;
        if ($name === null) {
            $name = $this->groupNames[$entries][$stream] = '/'.$prefix.count($this->groups);
            $this->groups[$name] = [$stream, $entries];
        }
        $x = self::points($area->left);
        $y = self::points($paper->heightPx - $area->bottom);

        return "/Artifact BMC\n1 0 0 1 {$x} {$y} cm\n{$name} Do\nEMC\n";
    }

    private static function drawFrame(string $color, array $outer, array $inner): string
    {
        if ($outer === $inner) {
            return '';
        }
        [$outerLeft, $outerBottom, $outerRight, $outerTop] = $outer;
        [$left, $bottom, $right, $top] = $inner;

        // Poppler antialiases the inner edge of a single path with a hole
        // even when the edge aligns with the pixel grid.
        $rectangles = $left === $right || $bottom === $top
            ? [[$outerLeft, $outerBottom, $outerRight, $outerTop]]
            : [
                [$outerLeft, $top, $outerRight, $outerTop],
                [$outerLeft, $outerBottom, $outerRight, $bottom],
                [$outerLeft, $bottom, $left, $top],
                [$right, $bottom, $outerRight, $top],
            ];
        $stream = "/Artifact BMC\nq\n".self::colorOperator($color);
        foreach ($rectangles as [$x1, $y1, $x2, $y2]) {
            if ($x1 < $x2 && $y1 < $y2) {
                $stream .= sprintf("%.3F %.3F %.3F %.3F re f\n",
                    $x1 * self::POINTS_PER_PX, $y1 * self::POINTS_PER_PX,
                    ($x2 - $x1) * self::POINTS_PER_PX, ($y2 - $y1) * self::POINTS_PER_PX);
            }
        }

        return $stream."Q\nEMC\n";
    }

    private static function wavePath(int|float $width): string
    {
        $path = "1 w -3 .5 m -2 .5 -1 2.5 0 2.5 c\n";
        // Adjacent copies of the wave meet smoothly when the tangents at both ends are horizontal.
        for ($x = 0; $x < $width; $x += 6) {
            $path .= sprintf("%d 2.5 %d .5 %d .5 c %d .5 %d 2.5 %d 2.5 c\n",
                $x + 1, $x + 2, $x + 3, $x + 4, $x + 5, $x + 6);
        }
        return $path.sprintf("%d 2.5 %d .5 %d .5 c S\n", $x + 1, $x + 2, $x + 3);
    }

    private function waveForm(): string
    {
        $width = self::WAVE_WIDTH;
        $path = self::wavePath($width);

        // Without a slight overlap at every sixteenth peak, antialiasing can leave a gap between copies of the wave.
        return $this->contentStream($path, " /Type /XObject /Subtype /Form /BBox [-.25 0 {$width}.25 3] /Resources << >>");
    }

    private function drawWave(Rectangle $bounds, Paper $paper, bool $partial): string
    {
        $stroke = $bounds->heightPx / 3;
        $unit = $stroke * self::POINTS_PER_PX;
        $bottom = $paper->heightPx - $bounds->topPx - $bounds->heightPx;
        $stream = sprintf(
            "/Artifact BMC\nq\n%.6F %.6F %.6F %.6F re W n\n%s%.6F 0 0 %.6F %.6F %.6F cm\n",
            $bounds->leftPx * self::POINTS_PER_PX, $bottom * self::POINTS_PER_PX,
            $bounds->widthPx * self::POINTS_PER_PX, $bounds->heightPx * self::POINTS_PER_PX,
            self::colorOperator($bounds->color, stroke: true), $unit, $unit,
            $bounds->leftPx * self::POINTS_PER_PX, $bottom * self::POINTS_PER_PX,
        );
        // Use a single stroke for long translucent waves. Adjacent tiles overlap slightly to hide gaps, and
        // separate strokes would darken every sixteenth peak.
        if ($partial && $bounds->widthPx > self::WAVE_WIDTH * $stroke) {
            return $stream.self::wavePath($bounds->widthPx / $stroke)."Q\nEMC\n";
        }
        $this->usesWave = true;
        $stream .= "/Wave Do\n";
        $width = self::WAVE_WIDTH;
        for ($x = $width; $x * $stroke < $bounds->widthPx; $x += $width) {
            $stream .= "1 0 0 1 {$width} 0 cm\n/Wave Do\n";
        }

        return $stream."Q\nEMC\n";
    }

    private static function clipped(string $stream, ?Clip $clip, Paper $paper): string
    {
        if ($clip === null || $stream === '') {
            return $stream;
        }

        if ($clip->right <= $clip->left || $clip->bottom <= $clip->top) {
            return "q\n-2 -2 1 1 re W n\n".$stream."Q\n";
        }

        return sprintf("q\n%s %s %s %s re W n\n",
            self::points($clip->left), self::points($paper->heightPx - $clip->bottom),
            self::points($clip->right - $clip->left), self::points($clip->bottom - $clip->top),
        ).$stream."Q\n";
    }

    private function drawDecorations(array $lines, Paper $paper): array
    {
        // CSS Text Decoration Level 3 §5.1 places underlines and overlines
        // behind glyphs and strikethroughs in front.
        $backgrounds = $underlines = $overlines = $strikes = '';
        foreach ($lines as $line) {
            $decorations = $line->decorations();
            foreach ($decorations['background'] ?? [] as $rectangle) {
                $backgrounds .= $this->drawPaint($rectangle, $paper, $line->clip);
            }
            foreach ($decorations['underline'] ?? [] as $rectangle) {
                $underlines .= $this->drawPaint($rectangle, $paper, $line->clip);
            }
            foreach ($decorations['overline'] ?? [] as $rectangle) {
                $overlines .= $this->drawPaint($rectangle, $paper, $line->clip);
            }
            foreach ($decorations['line-through'] ?? [] as $rectangle) {
                $strikes .= $this->drawPaint($rectangle, $paper, $line->clip);
            }
        }

        return [$backgrounds.$underlines.$overlines, $strikes];
    }

    private function drawPaint(
        Rectangle|PatternedLine|BorderSide|BorderGroup $shape, Paper $paper, ?Clip $clip = null,
    ): string {
        if ($shape instanceof BorderGroup) {
            return $this->drawBorderGroup($shape, $paper);
        }
        if ($shape instanceof Rectangle && $clip !== null) {
            $shape = $shape->clipped($clip);
            if ($shape === null) {
                return '';
            }
        }

        $color = $shape instanceof Rectangle ? $shape->color : $shape->bounds->color;
        $partial = strlen($color) === 8;
        $stream = $shape instanceof PatternedLine
            ? self::clipped($this->drawPattern($shape->style, $shape->bounds, $paper, $partial), $clip, $paper)
            : self::drawShape($shape, $paper);

        return $this->paintOpacity($stream, $color);
    }

    private function paintOpacity(string $stream, string $color): string
    {
        return $stream !== '' && strlen($color) === 8 ? $this->withOpacity($stream, substr($color, 6)) : $stream;
    }

    private function withOpacity(string $stream, string $alpha): string
    {
        // Restore both opacity settings before drawing the next shape or any text because either persists and
        // could tint later content.
        $opacity = hexdec($alpha) / 255;
        $this->opacities[$alpha] ??= sprintf('/A%s << /CA %.6F /ca %.6F >>', $alpha, $opacity, $opacity);

        return "q\n/A{$alpha} gs\n".$stream."Q\n";
    }

    private function drawPattern(string $style, Rectangle $bounds, Paper $paper, bool $partial): string
    {
        if ($style === 'wavy') {
            return $this->drawWave($bounds, $paper, $partial);
        }

        $x = $bounds->leftPx;
        $end = $x + $bounds->widthPx;
        $thickness = $bounds->heightPx;
        $y = $paper->heightPx - $bounds->topPx - $thickness / 2;
        $scale = self::POINTS_PER_PX;
        if ($style === 'dotted') {
            $thickness = min($thickness, $bounds->widthPx);
            $step = 2 * $thickness;
            $span = floor(round(($bounds->widthPx - $thickness) / $step, 9)) * $step;
            $x += ($bounds->widthPx - $span) / 2;
            $end = $x + $span + $thickness / 2;
            $pattern = sprintf('1 J [0 %.6F] 0 d', $step * $scale);
        } else {
            $pattern = sprintf('0 J [%.6F] 0 d', 3 * $thickness * $scale);
        }

        return sprintf(
            "/Artifact BMC\nq\n%.6F %.6F %.6F %.6F re W n\n%s%.6F w %s\n%.6F %.6F m %.6F %.6F l S\nQ\nEMC\n",
            $bounds->leftPx * $scale, ($paper->heightPx - $bounds->topPx - $bounds->heightPx) * $scale,
            $bounds->widthPx * $scale, $bounds->heightPx * $scale,
            self::colorOperator($bounds->color, stroke: true), $thickness * $scale, $pattern,
            $x * $scale, $y * $scale, $end * $scale, $y * $scale,
        );
    }

    private static function points(int|float $pixels): string
    {
        return self::formatPoints(round($pixels * self::POINTS_PER_PX, 6));
    }

    private static function formatPoints(float $points): string
    {

        return sprintf($points === round($points, 2) ? '%.2F' : '%.6F', $points);
    }

    private static function drawBullet(Bullet $bullet, Paper $paper): string
    {
        // Drawing bullets as paths keeps their shape independent of the PDF reader's fonts.
        $bounds = $bullet->bounds;
        if ($bullet->symbol === ListSymbol::Square) {
            $area = $bullet->clip === null ? $bounds : $bounds->clipped($bullet->clip);

            return $area === null ? '' : self::drawShape($area, $paper);
        }

        $radius = $bounds->widthPx / 2;
        $scale = self::points($radius);
        $x = self::points($bounds->leftPx + $radius);
        $y = self::points($paper->heightPx - $bounds->topPx - $radius);
        $stream = "/Artifact BMC\nq\n".self::colorOperator($bounds->color)."{$scale} 0 0 {$scale} {$x} {$y} cm\n";
        $stream .= match ($bullet->symbol) {
            ListSymbol::DisclosureOpen => "-1 1 m 0 -1 l 1 1 l h W n\n-1 -1 2 2 re\n",
            ListSymbol::DisclosureClosed => "-1 1 m 1 0 l -1 -1 l h W n\n-1 -1 2 2 re\n",
            // Four cubic Bézier curves approximate a circle. The inner path keeps the center transparent.
            ListSymbol::Circle => self::circlePath(1).self::circlePath(2 / 3),
            default => self::circlePath(1),
        };

        return $stream."f*\nQ\nEMC\n";
    }

    private static function circlePath(float $radius): string
    {
        $r = sprintf('%.6F', $radius);
        $k = sprintf('%.6F', $radius * 4 / 3 * (sqrt(2) - 1));

        return "{$r} 0 m\n"
            ."{$r} {$k} {$k} {$r} 0 {$r} c\n"
            ."-{$k} {$r} -{$r} {$k} -{$r} 0 c\n"
            ."-{$r} -{$k} -{$k} -{$r} 0 -{$r} c\n"
            ."{$k} -{$r} {$r} -{$k} {$r} 0 c h\n";
    }

    private static function drawBorderPattern(
        PatternedLine $line, bool $vertical, Rectangle $visible, string $clip, Paper $paper,
    ): string {
        $bounds = $line->bounds;
        $length = $vertical ? $bounds->heightPx : $bounds->widthPx;
        $width = $vertical ? $bounds->widthPx : $bounds->heightPx;
        if (round(min($length, $width) * self::POINTS_PER_PX, 6) <= 0) {
            return '';
        }

        $start = 0;
        $end = $length;
        if ($line->style === 'dotted') {
            // A zero-length dash with a round cap is rendered as a dot. End the path just past the last
            // center. The final dot can otherwise be omitted during rounding.
            $diameter = min($length, $width);
            $span = $length < 2 * $diameter ? 0 : $length - $diameter;
            $step = $span === 0 ? 2 * $diameter : $span / max(1, round($span / (2 * $diameter)));
            $start = ($length - $span) / 2;
            $end = $start + $span + $diameter / 2;
            $pattern = '1 J [0 '.self::points($step).'] 0 d';
            $stroke = $diameter;
        } else {
            // Use one fewer gap than dashes to give each end of the side a full dash.
            $count = max(1, round(($length / (3 * $width) + 1) / 2));
            $pattern = '0 J ['.self::points($length / (2 * $count - 1)).'] 0 d';
            $stroke = $width;
        }
        $x = $bounds->leftPx;
        $y = $paper->heightPx - $bounds->topPx;
        $x1 = $x + ($vertical ? $width / 2 : $start);
        $x2 = $x + ($vertical ? $width / 2 : $end);
        $y1 = $y - ($vertical ? $start : $width / 2);
        $y2 = $y - ($vertical ? $end : $width / 2);

        return sprintf(
            "/Artifact BMC\nq\n%s%s %s %s %s re W n\n%s%s w %s\n%s %s m %s %s l S\nQ\nEMC\n",
            $clip, self::points($visible->leftPx), self::points($paper->heightPx - $visible->topPx - $visible->heightPx),
            self::points($visible->widthPx), self::points($visible->heightPx),
            self::colorOperator($bounds->color, stroke: true), self::points($stroke), $pattern,
            self::points($x1), self::points($y1), self::points($x2), self::points($y2),
        );
    }

    private static function drawShape(Rectangle|BorderSide $shape, Paper $paper): string
    {
        $clip = '';
        if ($shape instanceof BorderSide) {
            // When filling a polygon directly, Poppler can shade a pixel just outside a straight edge.
            foreach ($shape->corners as $index => [$x, $y]) {
                $clip .= sprintf('%s %s %s ', self::points($x),
                    self::points($paper->heightPx - $y), $index === 0 ? 'm' : 'l');
            }
            if ($clip !== '') {
                $clip .= "h W n\n";
            }
            if ($shape->pattern !== null) {
                return self::drawBorderPattern($shape->pattern, $shape->vertical, $shape->bounds, $clip, $paper);
            }
            $rectangle = $shape->bounds;
        } else {
            $rectangle = $shape;
        }

        return sprintf(
            "/Artifact BMC\nq\n%s%s%s %s %s %s re f\nQ\nEMC\n",
            self::colorOperator($rectangle->color), $clip,
            self::points($rectangle->leftPx),
            self::points($paper->heightPx - $rectangle->topPx - $rectangle->heightPx),
            self::points($rectangle->widthPx),
            self::points($rectangle->heightPx),
        );
    }

    private static function drawLine(
        TextLine $line, Paper $paper, array &$fontIds, array &$mapped, bool $endOfBlock = false, array $tags = [],
    ): string {
        $fontId = $fontIds[$line->font->value] ??= 2 * count($fontIds) + 1;
        $baseline = self::points($paper->heightPx - $line->baselinePx);
        $stream = sprintf(
            '/F%d %.2F Tf 1 0 0 1 %s %s Tm ',
            $fontId,
            $line->fontSizePx * self::POINTS_PER_PX,
            self::points($line->leftPx),
            $baseline,
        );
        if ($line->wordSpacingPx !== 0.0 && !isset($line->spacingChanges[0])) {
            $stream .= sprintf('%.6F Tw ', $line->wordSpacingPx * self::POINTS_PER_PX);
        }
        if ($line->letterSpacingPx !== 0.0 && !isset($line->spacingChanges[0])) {
            $stream .= sprintf('%.6F Tc ', $line->letterSpacingPx * self::POINTS_PER_PX);
        }
        $stream .= self::showText($line, $baseline, $fontId, $fontIds, $mapped, $line->spaceAfter || $endOfBlock, $tags);
        if ($line->color !== Color::BLACK) {
            $stream = self::colorOperator($line->color).$stream;
        }

        if ($line->color !== Color::BLACK || $line->colorChanges !== []) {
            $stream .= "0 g\n";
        }
        $ellipsis = $line->ellipsis;
        if ($ellipsis !== null) {
            // Keep the full label available for copying.
            $stream .= "0 Tr\n";
            if ($ellipsis->text !== '') {
                $mark = new TextLine($ellipsis->text, $line->leftPx + $ellipsis->advance / 1000, $line->baselinePx,
                    $ellipsis->font->sizePx, color: $ellipsis->color, wordSpacingPx: $ellipsis->wordSpacingPx,
                    letterSpacingPx: $ellipsis->letterSpacingPx, font: $ellipsis->font->face);
                $stream .= "/Span << /ActualText () >> BDC\n".self::drawLine($mark, $paper, $fontIds, $mapped)."EMC\n";
            }
        }

        return $stream;
    }

    private static function showText(
        TextLine $line, string $baseline, int $fontId, array &$fontIds, array &$mappedFonts, bool $spaceAfter, array $tags,
    ): string {
        $fontSizePx = $line->fontSizePx;
        $text = $line->text;
        $original = $line->original;
        $hyphenAt = strlen($text) - $line->hyphenLength;
        $hideAt = $line->ellipsis->offset ?? PHP_INT_MAX;
        $colors = $line->colorChanges;
        $languages = $line->languageChanges;
        $fonts = $line->fontChanges;
        $sizes = $line->sizeChanges;
        $rises = $line->riseChanges;
        $tabs = $line->tabAdjustments;
        $leaderPositions = $line->leaderPositions();
        $tabs += $leaderPositions;
        $spacing = $line->spacingChanges;
        $hasSpaces = $spacing !== [] && str_contains($text, ' ');
        $rise = 0;
        // PDF word and character spacing persist across line breaks and would affect
        // the extra space used for text extraction.
        $reset = $line->wordSpacingPx === 0.0 ? '' : "0 Tw\n";
        $resetAt = $reset === '' ? null : strlen($text);
        if ($line->letterSpacingPx !== 0.0) {
            $reset .= "0 Tc\n";
            $resetAt = max(0, strlen($text) - 1);
        }
        if ($spacing !== []) {
            $reset = "0 Tw\n0 Tc\n";
            $resetAt = max(0, strlen($text) - 1);
        }
        if ($spaceAfter) {
            if ($languages !== [] && $languages[array_key_last($languages)] !== null) {
                $languages[strlen($text)] = null;
            }
            if ($rises !== [] && $rises[array_key_last($rises)] !== 0) {
                $rises[strlen($text)] = 0;
            }
            $text .= ' ';
            if ($original !== null) {
                $original .= ' ';
            }
        }
        $stream = '';
        $offset = 0;
        $mapped = false;
        $marked = false;
        $language = null;
        do {
            if ($offset === $hideAt) {
                $stream .= "3 Tr\n";
                $hideAt = PHP_INT_MAX;
            }
            if (key($tags) === $offset) {
                // A language span cannot cross the boundary between a link and the surrounding text.
                if ($offset > 0) {
                    $stream .= $marked ? "EMC\nEMC\n" : "EMC\n";
                }
                $stream .= $tags[$offset];
                next($tags);
                if ($language !== null && key($languages) !== $offset) {
                    $stream .= "/Span << /Lang ({$language->tag}) >> BDC\n";
                } else {
                    $marked = false;
                }
            }
            if ($offset === $resetAt) {
                if ($mapped) {
                    $stream .= sprintf("/F%d %.2F Tf\n", $fontId, $fontSizePx * self::POINTS_PER_PX);
                    $mapped = false;
                }
                $stream .= $reset;
                $spacing = [];
                $resetAt = null;
            } elseif (key($spacing) === $offset) {
                [$wordDelta, $letterDelta] = $spacing[$offset];
                if ($hasSpaces) {
                    $stream .= sprintf('%.6F Tw ', ($line->wordSpacingPx + $wordDelta) * self::POINTS_PER_PX);
                }
                $stream .= sprintf('%.6F Tc ', ($line->letterSpacingPx + $letterDelta) * self::POINTS_PER_PX);
                next($spacing);
            }
            // A language change alone must preserve the paragraph's MCID
            // and text position. See W3C PDF19, example 3.
            if (key($languages) === $offset) {
                $stream .= $marked ? "EMC\n" : '';
                $language = $languages[$offset];
                $marked = $language !== null;
                if ($marked) {
                    $stream .= "/Span << /Lang ({$language->tag}) >> BDC\n";
                }
                next($languages);
            }
            if (key($colors) === $offset) {
                $stream .= self::colorOperator($colors[$offset]);
                next($colors);
            }
            // Letter spacing applies across font changes.
            $switch = key($fonts) === $offset;
            if ($switch) {
                $fontId = $fontIds[$fonts[$offset]->value] ??= 2 * count($fontIds) + 1;
                next($fonts);
            }
            if (key($sizes) === $offset) {
                $fontSizePx = $sizes[$offset];
                $switch = true;
                next($sizes);
            }
            if (key($rises) === $offset) {
                $rise = $rises[$offset];
                $stream .= sprintf('%.2F Ts ', $rise * self::POINTS_PER_PX);
                next($rises);
            }
            $tab = key($tabs);
            $end = min($offset + self::MAX_STRING_BYTES, strlen($text), $hideAt, $resetAt ?? PHP_INT_MAX,
                key($colors) ?? PHP_INT_MAX, key($languages) ?? PHP_INT_MAX, key($fonts) ?? PHP_INT_MAX,
                key($tags) ?? PHP_INT_MAX,
                key($sizes) ?? PHP_INT_MAX, key($rises) ?? PHP_INT_MAX, key($spacing) ?? PHP_INT_MAX,
                $tab === null ? PHP_INT_MAX : $tab + 1);
            if ($line->hyphenLength > 0 && $offset < strlen($line->text)) {
                $end = min($end, $offset < $hyphenAt ? $hyphenAt : strlen($line->text));
            }
            $expanded = ($original[$offset + 1] ?? null) === TextRun::CONTINUATION;
            $continuation = ($original[$offset] ?? null) === TextRun::CONTINUATION;
            $changed = !$expanded && !$continuation && $original !== null
                && $offset < $end && $original[$offset] !== $text[$offset];
            if ($switch || $changed !== $mapped) {
                if ($changed) {
                    $mappedFonts[$fontId] = true;
                }
                $stream .= sprintf('/F%d %.2F Tf ', $changed ? $fontId + 1 : $fontId, $fontSizePx * self::POINTS_PER_PX);
                $mapped = $changed;
            }
            // Letter spacing can split the two letters across PDF text operations.
            // Put both letters in one ActualText span to preserve the original sharp s in copied text.
            if ($expanded) {
                $stream .= "/Span << /ActualText <df> >> BDC\n";
                $end = min($end, $offset + 2);
            } elseif ($continuation) {
                $end = $offset + 1;
            } elseif ($original !== null) {
                for ($i = $offset + 1; $i < $end; ++$i) {
                    if (($original[$i] !== $text[$i]) !== $mapped || ($original[$i + 1] ?? null) === TextRun::CONTINUATION) {
                        $end = $i;
                        break;
                    }
                }
            }
            // PDF text operations may split the printed hyphen string when letter spacing applies.
            // Use empty replacement text for each part.
            $show = '<'.bin2hex(substr($text, $offset, $end - $offset))."> Tj\n";
            $stream .= $offset >= $hyphenAt && $offset < strlen($line->text)
                ? "/Span << /ActualText () >> BDC\n".$show."EMC\n" : $show;
            if ($continuation || ($expanded && $end === $offset + 2)) {
                $stream .= "EMC\n";
            }
            if ($tab === $end - 1) {
                // Rounding the relative gap width can shift the page number after a leader across a pixel boundary.
                $stream .= isset($leaderPositions[$tab])
                    ? sprintf("1 0 0 1 %s %s Tm\n", self::points($leaderPositions[$tab]), $baseline)
                    : sprintf("[%.6F] TJ\n", -1000 * $tabs[$tab] / $fontSizePx);
                next($tabs);
            }
            $offset = $end;
        } while ($offset < strlen($text));
        if ($mapped) {
            $stream .= sprintf("/F%d %.2F Tf\n", $fontId, $fontSizePx * self::POINTS_PER_PX);
        }
        if ($resetAt !== null) {
            $stream .= $reset;
        }
        if ($rise !== 0) {
            $stream .= "0 Ts
";
        }

        // Consecutive lines can fall on different sheets.
        return $stream.($marked ? "EMC\n" : '').($tags === [] ? '' : "EMC\n");
    }

    private function serialize(array &$objects, ?int $infoId): string
    {
        // Keep the binary comment to preserve compressed stream bytes during transfer.
        $pdf = "%PDF-1.4\n".($this->binary ? self::BINARY_COMMENT : '');
        $size = count($objects) + 1;
        $xref = "xref\n0 {$size}\n0000000000 65535 f \n";
        for ($id = 1; $id < $size; ++$id) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= "{$id} 0 obj\n";
            $pdf .= $objects[$id];
            unset($objects[$id]);
            $pdf .= "\nendobj\n";
        }

        $offset = strlen($pdf);
        $info = $infoId === null ? '' : " /Info {$infoId} 0 R";

        $pdf .= $xref;
        $pdf .= "trailer\n<< /Size {$size} /Root 1 0 R{$info} >>\nstartxref\n{$offset}\n%%EOF\n";

        return $pdf;
    }
}
