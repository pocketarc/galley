<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use InvalidArgumentException;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\ListSymbol;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\BorderSide;
use PocketArc\Galley\Layout\Bullet;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Layout\HorizontalRule;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\Outline;
use PocketArc\Galley\Layout\PatternedLine;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\RunningStrings;
use PocketArc\Galley\Layout\StructureGroup;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Layout\TextLine;
use RuntimeException;

final class PdfWriter
{
    private const float POINTS_PER_PX = 72 / 96;
    private const int WAVE_WIDTH = 96;

    // Acrobat limits strings to 65,535 decoded bytes (PDF Reference 1.4, Table C.1).
    public const int MAX_STRING_BYTES = 65535;
    private const int MAX_UTF8_METADATA_BYTES = ((self::MAX_STRING_BYTES - 2) >> 1) * 3;
    private const int MAX_ARRAY_ITEMS = 8191;
    // PDF 1.4 limits the shared Properties dictionary to 4,095 entries (Table C.1).
    private const int MAX_DICTIONARY_ENTRIES = 4095;
    // The 8,191-element limit allows 4,095 key-value pairs per Nums array.
    private const int NUMBER_TREE_CAPACITY = self::MAX_ARRAY_ITEMS >> 1;
    public const int MAX_PAGES = self::MAX_ARRAY_ITEMS;

    public static function write(iterable $pages, Flow $flow): array
    {
        $font = $flow->font;
        $defaultLanguage = $flow->language ?? '';
        $lang = $defaultLanguage === '' ? '' : " /Lang ({$defaultLanguage})";
        $bodyBackground = $flow->background;
        // Pages inherit the first sheet's MediaBox from the page tree.
        $mediaBox = self::mediaBox($flow->paper);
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

        $bookmarks = new PdfOutline($flow->language);
        $strings = new RunningStrings($flow);
        $kids = [];
        $parentTree = [];
        $paragraphIds = [];
        $paragraphsByLanguage = [];
        $groupIds = [];
        $parts = [5 => ['role' => 'Document', 'children' => []]];
        $needsPageNumbers = $flow->needsPageNumbers();
        // Each font has an odd resource number. The next number is reserved for the same font
        // with a case mapping that restores the original text on extraction.
        $fontIds = [$font->value => 1];
        $languageIds = [];
        $mapped = [];
        $usesWave = false;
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
            $kids[] = "{$pageId} 0 R";
            $papers[] = $paper;
            $override = $paper->widthPx !== $flow->paper->widthPx || $paper->heightPx !== $flow->paper->heightPx
                ? ' /MediaBox '.self::mediaBox($paper) : '';
            if ($paper->orientation !== PageOrientation::Upright) {
                $override .= ' /Rotate '.$paper->orientation->clockwiseDegrees();
            }
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R{$override} /StructParents {$pageIndex} /Contents {$contentId} 0 R >>";
            $objects[$contentId] = '';

            $parents = [];
            $stream = '';
            $pageBackground = $flow->pageBackgroundFor($pageName, $pageIndex);
            if ($pageBackground !== null) {
                $stream .= self::drawShape(new Rectangle($pageBackground, 0, 0, $paper->widthPx, $paper->heightPx), $paper);
            }
            $backgroundLength = strlen($stream);
            if ($bodyBackground !== null) {
                $stream .= self::drawShape(new Rectangle($bodyBackground, $paper->marginLeftPx, $paper->marginTopPx,
                    $paper->widthInsideMarginsPx, $paper->heightInsideMarginsPx), $paper);
            }
            if ($paper->hasBorder()) {
                $stream .= self::drawPageBorder($paper, $flow->pageBorderColorsFor($pageName, $pageIndex),
                    $flow->pageBorderStylesFor($pageName, $pageIndex));
            }
            $content = [];
            $paragraphMcids = [];
            $outlines = [];
            foreach ($strings->collect($pageIndex, $page) as $item) {
                if ($item instanceof Rectangle || $item instanceof BorderSide) {
                    $stream .= self::drawShape($item, $paper);
                } elseif ($item instanceof Outline) {
                    $outlines[] = $item;
                } elseif ($item instanceof Bullet) {
                    // The item body carries the PDF's list structure because bullets are decorative.
                    $stream .= self::clipped(self::drawBullet($item, $paper), $item->clip, $paper);
                } elseif ($item instanceof HorizontalRule) {
                    // The rule's ID must follow the PDF reading order even though we paint the rule
                    // with the other block borders.
                    $mcid = count($content);
                    $content[] = $item;
                    $stream .= "/Figure << /MCID {$mcid} >> BDC\n";
                    foreach ($item->shapes as $shape) {
                        $stream .= self::shapePath($shape, $paper);
                    }
                    $stream .= "EMC\n";
                } else {
                    // Each marker needs a separate PDF label even when the item's first line is part of a heading.
                    foreach ($item->markers as $marker) {
                        $content[] = [$marker];
                    }
                    if ($item->text === '') {
                        continue;
                    }
                    $mcid = $paragraphMcids[$item->structure] ??= count($content);
                    $content[$mcid][] = $item;
                }
            }
            if (count($content) > self::MAX_ARRAY_ITEMS) {
                throw new InvalidArgumentException(
                    'A page cannot contain more than 8,191 paragraph, heading, list label and horizontal rule tags combined.'
                );
            }
            // With a small line height, a highlight can overlap text in an earlier paragraph.
            $foreground = '';
            foreach ($content as $mcid => $lines) {
                $fragment = "<< /Type /MCR /Pg {$pageId} 0 R /MCID {$mcid} >>";
                if ($lines instanceof HorizontalRule) {
                    $parent = self::structureParent($objects, $parts, $groupIds, $lines->group);
                    $objects[] = '';
                    $id = count($objects);
                    $parts[$parent]['children'][] = $id;
                    $parts[$id] = [
                        'role' => 'Figure',
                        'attributes' => ' /Lang (en) /Alt (Thematic break)',
                        'fragments' => [$fragment],
                    ];
                    $parents[] = "{$id} 0 R";
                    continue;
                }
                $paragraph = $lines[0]->structure;
                $role = $lines[0]->group?->role === 'LI' ? 'Lbl' : $lines[0]->role->name;
                $bookmark = $lines[0]->bookmark;
                if (!isset($paragraphIds[$paragraph])) {
                    $parent = self::structureParent($objects, $parts, $groupIds, $lines[0]->group);
                    $id = count($objects) + 1;
                    $parts[$parent]['children'][] = $id;
                    $paragraphIds[$paragraph] = $id;
                    // Galley omits HTML sections from the PDF structure tree, so paragraphs and headings
                    // can't inherit a section's language.
                    $tag = $lines[0]->language?->tag;
                    if ($tag !== null && strcasecmp($tag, $defaultLanguage) !== 0) {
                        $paragraphsByLanguage[$tag][] = $id;
                    }
                    $parts[$id] = ['role' => $role, 'fragments' => []];
                    $objects[] = '';
                }
                $id = $paragraphIds[$paragraph];
                $parents[] = "{$id} 0 R";
                $parts[$id]['fragments'][] = $fragment;
                [$behind, $strikes] = self::drawDecorations($lines, $paper, $stream, $usesWave);
                $foreground .= $behind."/{$role} << /MCID {$mcid} >> BDC\n";
                // PDF clipping paths must be set outside a text object. A single tagged paragraph can have different clips on successive lines.
                $text = '';
                $clip = null;
                foreach ($lines as $line) {
                    if ($bookmark !== null) {
                        $target = $bookmark->groupId === null ? $id : $groupIds[$bookmark->groupId];
                        // PDF destinations use unrotated page coordinates.
                        $left = $paper->orientation === PageOrientation::RotateLeft ? $line->textRightPx() : $line->leftPx;
                        $edge = $line->verticalTextEdgePx(bottom: $paper->orientation === PageOrientation::RotateRight);
                        $top = $paper->heightPx - max(0, min($edge, $paper->heightPx));
                        $bookmarks->add($target, $bookmark, $pageId, $pageIndex,
                            $left * self::POINTS_PER_PX, $top * self::POINTS_PER_PX, $line);
                    }
                    if ($line->clip !== $clip && $text !== '') {
                        $foreground .= self::clipped("BT\n".$text."ET\n", $clip, $paper);
                        $text = '';
                    }
                    $clip = $line->clip;
                    $text .= self::drawLine($line, $paper, $fontIds, $mapped, $languageIds);
                }
                $foreground .= self::clipped("BT\n".$text."ET\n", $clip, $paper)."EMC\n".$strikes;
            }
            $stream .= $foreground;
            unset($foreground);
            // Outlines paint after all text on each sheet and can overlap nearby text.
            foreach ($outlines as $item) {
                $stream .= self::drawOutline($paper, $item);
            }
            $outline = $flow->pageOutlineFor($pageName, $pageIndex);
            if ($outline !== null) {
                $stream .= self::drawOutline($paper, new Outline($paper->marginLeftPx, $paper->marginTopPx,
                    $paper->widthInsideMarginsPx, $paper->heightInsideMarginsPx, ...$outline));
            }
            $parentTree[] = $pageIndex.' ['.implode(' ', $parents).']';
            if (!$needsPageNumbers) {
                $objects[$contentId] = self::contentStream($stream);
                continue;
            }
            // Keep each page's body stream so we can free its layout before counter(pages) is known.
            $deferred[$contentId] = [$pageName, $backgroundLength];
            $objects[$contentId] = $stream;
        }

        $margins = null;
        $labels = new PdfPageLabels();
        $index = 0;
        $counters = ['pages' => count($papers)];
        foreach ($deferred as $contentId => [$name, $backgroundLength]) {
            $paper = $papers[$index];
            $rules = $flow->marginsFor($name, $index);
            self::applyPageCounters($counters, $rules);
            $boxes = $rules['boxes'];
            $labels->add($index, $counters['page'], $boxes);
            $strings->advance($index, $counters);
            $bookmarks->captureCounters($index, $counters);
            $stream = $objects[$contentId];
            if ($boxes !== []) {
                $margins ??= new MarginLayout($flow->language, $strings);
                $below = '';
                foreach ($margins->layers($paper, $boxes, $counters) as [$level, $items]) {
                    $layer = self::drawMarginBox($items, $paper, $fontIds, $mapped, $languageIds, $usesWave);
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
            $objects[$contentId] = self::contentStream($stream);
            ++$index;
        }
        unset($deferred);

        $fonts = self::fontResources($objects, $fontIds, $mapped);
        $properties = self::languageResources($languageIds);
        $forms = '';
        if ($usesWave) {
            $objects[] = self::waveForm();
            $forms = ' /XObject << /Wave '.count($objects).' 0 R >>';
        }
        $objects[2] = '<< /Type /Pages /Count '.count($kids).' /Kids ['.implode(' ', $kids).']'
            ." /MediaBox {$mediaBox} /Resources << /Font << {$fonts} >>{$properties}{$forms} >> >>";
        foreach ($paragraphsByLanguage as $tag => $ids) {
            $entry = self::languageEntry($objects, $tag, count($ids));
            foreach ($ids as $id) {
                $parts[$id]['attributes'] = $entry;
            }
        }
        self::writeStructure($objects, $parts);
        $objects[6] = self::numberTree($objects, $parentTree);
        $ranges = $labels->ranges(count($papers), self::NUMBER_TREE_CAPACITY);
        $labelEntry = $ranges === [] ? '' : ' /PageLabels '.self::numberTree($objects, $ranges);
        if (!$needsPageNumbers) {
            $bookmarks->useDefaultCounters(count($papers));
        }
        $outlineEntry = $bookmarks->write($objects);
        $objects[1] = "<< /Type /Catalog /Pages 2 0 R{$lang}{$preferences}{$outlineEntry}{$labelEntry}"
            .' /MarkInfo << /Marked true >> /StructTreeRoot 4 0 R >>';

        return [self::serialize($objects, $infoId), $papers];
    }

    public static function checkOpeningMargins(Paper $paper, array $rules, ?string $language): void
    {
        $counters = [];
        self::applyPageCounters($counters, $rules);
        if ($rules['boxes'] !== []) {
            iterator_count((new MarginLayout($language))->layers($paper, $rules['boxes'], $counters, beforePagination: true));
        }
    }

    public static function checkDeferredMargins(Flow $flow): void
    {
        $rules = $flow->marginsFor($flow->firstPageName, 0);
        $needsStrings = array_any($rules['boxes'], static fn (array $box) => $box['content']->stringNames !== []);
        $strings = $needsStrings ? new RunningStrings($flow) : null;
        $count = 0;
        try {
            foreach (TextLayout::sheets($flow) as [, $items]) {
                if ($count >= self::MAX_PAGES) {
                    return;
                }
                if ($strings !== null) {
                    iterator_count($strings->collect($count, $items));
                }
                ++$count;
            }
        } catch (InvalidArgumentException) {
            // The page count stays unknown if layout fails later.
            return;
        }
        $counters = ['pages' => $count];
        self::applyPageCounters($counters, $rules);
        $strings?->advance(0, $counters);
        iterator_count((new MarginLayout($flow->language, $strings))->layers($flow->paper, $rules['boxes'], $counters));
    }

    private static function applyPageCounters(array &$counters, array $rules): void
    {
        foreach ($rules['reset'] as [$counter, $value]) {
            $counters[$counter] = $value;
        }
        foreach ($rules['increment'] as [$counter, $step]) {
            $next = ($counters[$counter] ?? 0) + $step;
            if (!is_int($next)) {
                throw new InvalidArgumentException('The page counter is outside the supported integer range.');
            }
            $counters[$counter] = $next;
        }
        foreach ($rules['set'] as [$counter, $value]) {
            $counters[$counter] = $value;
        }
    }

    private static function drawMarginBox(
        array $items, Paper $paper, array &$fontIds, array &$mapped, array &$languageIds, bool &$usesWave,
    ): string {
        $stream = '';
        foreach ($items as $item) {
            if ($item instanceof Rectangle || $item instanceof BorderSide) {
                $stream .= self::drawShape($item, $paper);
            } elseif ($item instanceof Outline) {
                $stream .= self::drawOutline($paper, $item);
            } else {
                [$behind, $strikes] = self::drawDecorations([$item], $paper, $stream, $usesWave);
                $stream .= $behind."/Artifact << /Type /Pagination >> BDC\nBT\n"
                    .self::drawLine($item, $paper, $fontIds, $mapped, $languageIds)."ET\nEMC\n".$strikes;
            }
        }

        return $stream;
    }

    private static function contentStream(string $stream): string
    {
        return '<< /Length '.strlen($stream)." >>\nstream\n{$stream}endstream";
    }

    private static function fontResources(array &$objects, array $fontIds, array $mapped): string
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
                    $objects[] = self::contentStream(self::caseMap());
                    $mapId = count($objects);
                }
                $objects[] = $font." /ToUnicode {$mapId} 0 R >>";
                $resources[] = '/F'.($id + 1).' '.count($objects).' 0 R';
            }
        }

        return implode(' ', $resources);
    }

    private static function languageResources(array $languageIds): string
    {
        $entries = '';
        foreach ($languageIds as $tag => $id) {
            $entries .= " /L{$id} << /Lang ({$tag}) >>";
        }

        return $entries === '' ? '' : " /Properties <<{$entries} >>";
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
            endcmap
            CMapName currentdict /CMap defineresource pop
            end
            end

            CMAP;
    }

    private static function mediaBox(Paper $paper): string
    {
        return sprintf('[0 0 %.2F %.2F]', $paper->widthPx * self::POINTS_PER_PX, $paper->heightPx * self::POINTS_PER_PX);
    }

    private static function languageEntry(array &$objects, string $tag, int $uses): string
    {
        $literal = "({$tag})";
        $id = count($objects) + 1;
        $reference = "{$id} 0 R";
        $savings = $uses * (strlen($literal) - strlen($reference));
        // Each indirect object adds a 20-byte cross-reference entry.
        $cost = strlen("{$id} 0 obj\n\nendobj\n") + strlen($literal) + 20;
        if ($savings <= $cost) {
            return " /Lang {$literal}";
        }

        $objects[] = $literal;

        return " /Lang {$reference}";
    }

    private static function structureParent(array &$objects, array &$parts, array &$groupIds, ?StructureGroup $group): int
    {
        $missing = [];
        while ($group !== null) {
            $existing = $groupIds[$group->id] ?? null;
            // Div cannot be a direct child of L or LI.
            if ($existing !== null && (!in_array($group->role, ['L', 'LI'], true)
                || count($parts[$existing]['children']) < self::MAX_ARRAY_ITEMS)) {
                break;
            }
            $missing[] = $group;
            $group = $group->parent;
        }
        $parent = $group === null ? 5 : $groupIds[$group->id];
        while (($group = array_pop($missing)) !== null) {
            $objects[] = '';
            $id = count($objects);
            $groupIds[$group->id] = $id;
            $parts[$parent]['children'][] = $id;
            $parts[$id] = ['role' => $group->role, 'children' => []];
            $parent = $id;
        }

        return $parent;
    }

    private static function writeStructure(array &$objects, array $parts): void
    {
        $parents = [5 => 4];
        foreach ($parts as $id => $part) {
            $kids = isset($part['children'])
                ? self::structureKids($objects, $parents, $id, $part['children'])
                : implode(' ', $part['fragments']);
            $attributes = $part['attributes'] ?? '';
            $objects[$id] = "<< /Type /StructElem /S /{$part['role']} /P {$parents[$id]} 0 R{$attributes} /K [{$kids}] >>";
        }
    }

    private static function structureKids(array &$objects, array &$parents, int $parent, array $children): string
    {
        $references = [];
        if (count($children) > self::MAX_ARRAY_ITEMS) {
            foreach (array_chunk($children, self::MAX_ARRAY_ITEMS) as $chunk) {
                $id = count($objects) + 1;
                $kids = self::structureKids($objects, $parents, $id, $chunk);
                $objects[$id] = "<< /Type /StructElem /S /Div /P {$parent} 0 R /K [{$kids}] >>";
                $references[] = "{$id} 0 R";
            }

            return implode(' ', $references);
        }
        foreach ($children as $id) {
            $parents[$id] = $parent;
            $references[] = "{$id} 0 R";
        }

        return implode(' ', $references);
    }

    private static function numberTree(array &$objects, array $pairs): string
    {
        if (count($pairs) <= self::NUMBER_TREE_CAPACITY) {
            return '<< /Nums ['.implode(' ', $pairs).'] >>';
        }

        $leaves = [];
        foreach (array_chunk($pairs, self::NUMBER_TREE_CAPACITY, true) as $leaf) {
            $limits = array_key_first($leaf).' '.array_key_last($leaf);
            $objects[] = "<< /Limits [{$limits}] /Nums [".implode(' ', $leaf).'] >>';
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
                $entries[] = '/'.$field.' <'.self::encodeMetadata($field, $metadata[$name]).'>';
            }
        }

        return $entries === [] ? null : '<< '.implode(' ', $entries).' >>';
    }

    private static function encodeMetadata(string $field, string $value): string
    {
        if (preg_match('/[^\x20-\x7e]/', $value)) {
            if (!function_exists('mb_convert_encoding')) {
                throw new RuntimeException("Enable PHP's mbstring extension to encode PDF metadata"
                    ." that contains characters outside the printable ASCII range.");
            }
            self::checkMetadataSize($field, $value, self::MAX_UTF8_METADATA_BYTES);
            $value = "\xfe\xff".mb_convert_encoding($value, 'UTF-16BE', 'UTF-8');
        }
        self::checkMetadataSize($field, $value, self::MAX_STRING_BYTES);

        return bin2hex($value);
    }

    private static function checkMetadataSize(string $field, string $value, int $limit): void
    {
        if (strlen($value) > $limit) {
            throw new InvalidArgumentException("The PDF {$field} field exceeds 65,535 bytes after encoding.");
        }
    }

    private static function colorOperator(string $color, bool $stroke = false): string
    {
        if (!preg_match('/\A[0-9a-f]{6}\z/i', $color)) {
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

    private static function drawPageBorder(Paper $paper, array $colors, array $styles): string
    {
        $widths = [$paper->borderTopPx, $paper->borderRightPx, $paper->borderBottomPx, $paper->borderLeftPx];
        $visible = array_intersect_key($colors, array_filter($widths));
        if (count(array_unique($visible)) > 1 || in_array('double', array_intersect_key($styles, $visible), true)) {
            $stream = '';
            foreach (BorderSide::shapes($colors, $widths, $paper->marginLeftPx, $paper->marginTopPx,
                $paper->widthInsideMarginsPx, $paper->heightInsideMarginsPx, $styles) as $shape) {
                $stream .= self::drawShape($shape, $paper);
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

        return self::drawFrame($color, [$left, $bottom, $right, $top], [
            $left + $paper->borderLeftPx, $bottom + $paper->borderBottomPx,
            $right - $paper->borderRightPx, $top - $paper->borderTopPx,
        ]);
    }

    private static function drawOutline(Paper $paper, Outline $outline): string
    {
        $width = $outline->thicknessPx;
        $color = $outline->color;
        $left = $outline->leftPx;
        $top = $paper->heightPx - $outline->topPx;
        // A large negative offset can close the gap on just one axis.
        $x = min(-$outline->offsetPx, $outline->widthPx / 2);
        $y = min(-$outline->offsetPx, $outline->heightPx / 2);
        $clip = $outline->clip;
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
        if ($outline->style === 'double') {
            return self::drawFrame($color, $edge($width / 3), $edge(0))
                .self::drawFrame($color, $edge($width), $edge(2 * $width / 3));
        }

        return self::drawFrame($color, $edge($width), $edge(0));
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

    private static function waveForm(): string
    {
        $width = self::WAVE_WIDTH;
        $path = "1 w -3 .5 m -2 .5 -1 2.5 0 2.5 c\n";
        // Adjacent copies of the wave meet smoothly when the tangents at both ends are horizontal.
        for ($x = 0; $x < $width; $x += 6) {
            $path .= sprintf("%d 2.5 %d .5 %d .5 c %d .5 %d 2.5 %d 2.5 c\n",
                $x + 1, $x + 2, $x + 3, $x + 4, $x + 5, $x + 6);
        }
        $path .= sprintf("%d 2.5 %d .5 %d .5 c S\n", $width + 1, $width + 2, $width + 3);

        // Without a slight overlap at every sixteenth peak, antialiasing can leave a gap between copies of the wave.
        return "<< /Type /XObject /Subtype /Form /BBox [-.25 0 {$width}.25 3] /Resources << >> /Length "
            .strlen($path)." >>\nstream\n{$path}endstream";
    }

    private static function drawWave(Rectangle $bounds, Paper $paper, string $widthPt): string
    {
        $stroke = $bounds->heightPx / 3;
        $unit = $stroke * self::POINTS_PER_PX;
        $bottom = $paper->heightPx - $bounds->topPx - $bounds->heightPx;
        $stream = sprintf(
            "/Artifact BMC\nq\n%.6F %.6F %s %.6F re W n\n%s%.6F 0 0 %.6F %.6F %.6F cm\n/Wave Do\n",
            $bounds->leftPx * self::POINTS_PER_PX, $bottom * self::POINTS_PER_PX,
            $widthPt, $bounds->heightPx * self::POINTS_PER_PX,
            self::colorOperator($bounds->color, stroke: true), $unit, $unit,
            $bounds->leftPx * self::POINTS_PER_PX, $bottom * self::POINTS_PER_PX,
        );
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

    private static function drawDecorations(array $lines, Paper $paper, string &$stream, bool &$usesWave): array
    {
        // CSS Text Decoration Level 3 §5.1 places underlines and overlines
        // behind glyphs and strikethroughs in front.
        $underlines = $overlines = $strikes = '';
        foreach ($lines as $line) {
            $decorations = $line->decorations();
            foreach ($decorations['background'] ?? [] as $rectangle) {
                $stream .= self::drawDecoration($rectangle, $paper, $usesWave, $line->clip);
            }
            foreach ($decorations['underline'] ?? [] as $rectangle) {
                $underlines .= self::drawDecoration($rectangle, $paper, $usesWave, $line->clip);
            }
            foreach ($decorations['overline'] ?? [] as $rectangle) {
                $overlines .= self::drawDecoration($rectangle, $paper, $usesWave, $line->clip);
            }
            foreach ($decorations['line-through'] ?? [] as $rectangle) {
                $strikes .= self::drawDecoration($rectangle, $paper, $usesWave, $line->clip);
            }
        }

        return [$underlines.$overlines, $strikes];
    }

    private static function drawDecoration(
        Rectangle|PatternedLine $line,
        Paper $paper,
        bool &$usesWave,
        ?Clip $clip,
    ): string {
        if ($line instanceof Rectangle) {
            $area = $clip === null ? $line : $line->clipped($clip);

            return $area === null ? '' : self::drawShape($area, $paper);
        }

        return self::clipped(self::drawPattern($line, $paper, $usesWave), $clip, $paper);
    }

    private static function drawPattern(PatternedLine $line, Paper $paper, bool &$usesWave): string
    {
        $bounds = $line->bounds;
        $scale = self::POINTS_PER_PX;
        $widthPt = sprintf('%.6F', $bounds->widthPx * $scale);
        if ($widthPt === '0.000000') {
            return '';
        }
        if ($line->style === 'wavy') {
            $usesWave = true;

            return self::drawWave($bounds, $paper, $widthPt);
        }

        $x = $bounds->leftPx;
        $end = $x + $bounds->widthPx;
        $thickness = $bounds->heightPx;
        $y = $paper->heightPx - $bounds->topPx - $thickness / 2;
        if ($line->style === 'dotted') {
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
            "/Artifact BMC\nq\n%.6F %.6F %s %.6F re W n\n%s%.6F w %s\n%.6F %.6F m %.6F %.6F l S\nQ\nEMC\n",
            $bounds->leftPx * $scale, ($paper->heightPx - $bounds->topPx - $bounds->heightPx) * $scale,
            $widthPt, $bounds->heightPx * $scale,
            self::colorOperator($bounds->color, stroke: true), $thickness * $scale, $pattern,
            $x * $scale, $y * $scale, $end * $scale, $y * $scale,
        );
    }

    private static function points(int|float $pixels): string
    {
        $points = round($pixels * self::POINTS_PER_PX, 6);

        return sprintf($points === round($points, 2) ? '%.2F' : '%.6F', $points);
    }

    private static function drawBullet(Bullet $bullet, Paper $paper): string
    {
        // Paths keep bullet shapes independent of the PDF reader's fonts.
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
        // Four cubic Bézier curves approximate the circle, and the inner path keeps its center transparent.
        $stream .= self::circlePath(1);
        if ($bullet->symbol === ListSymbol::Circle) {
            $stream .= self::circlePath(2 / 3);
        }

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

    private static function drawShape(Rectangle|BorderSide $shape, Paper $paper): string
    {
        return "/Artifact BMC\n".self::shapePath($shape, $paper)."EMC\n";
    }

    private static function shapePath(Rectangle|BorderSide $shape, Paper $paper): string
    {
        $clip = '';
        if ($shape instanceof BorderSide) {
            // When filling a polygon directly, Poppler can shade a pixel just outside a straight edge.
            foreach ($shape->corners as $index => [$x, $y]) {
                $clip .= sprintf('%s %s %s ', self::points($x),
                    self::points($paper->heightPx - $y), $index === 0 ? 'm' : 'l');
            }
            $clip .= "h W n\n";
            $rectangle = $shape->bounds;
        } else {
            $rectangle = $shape;
        }

        $path = sprintf(
            '%s %s %s %s re',
            self::points($rectangle->leftPx),
            self::points($paper->heightPx - $rectangle->topPx - $rectangle->heightPx),
            self::points($rectangle->widthPx),
            self::points($rectangle->heightPx),
        );
        if ($rectangle->color === Color::TRANSPARENT) {
            return $path." n\n";
        }

        return "q\n".self::colorOperator($rectangle->color).$clip.$path." f\nQ\n";
    }

    private static function drawLine(TextLine $line, Paper $paper, array &$fontIds, array &$mapped, array &$languageIds): string
    {
        $fontId = $fontIds[$line->font->value] ??= 2 * count($fontIds) + 1;
        $stream = sprintf(
            '/F%d %.2F Tf 1 0 0 1 %s %s Tm ',
            $fontId,
            $line->fontSizePx * self::POINTS_PER_PX,
            self::points($line->leftPx),
            self::points($paper->heightPx - $line->baselinePx),
        );
        if ($line->wordSpacingPx !== 0.0) {
            $stream .= sprintf('%.6F Tw ', $line->wordSpacingPx * self::POINTS_PER_PX);
        }
        if ($line->letterSpacingPx !== 0.0) {
            $stream .= sprintf('%.6F Tc ', $line->letterSpacingPx * self::POINTS_PER_PX);
        }
        $stream .= self::showText($line, $fontId, $fontIds, $mapped, $languageIds);
        if ($line->color !== Color::BLACK) {
            $stream = self::colorOperator($line->color).$stream;
        }

        return $line->color === Color::BLACK && $line->colorChanges === [] ? $stream : $stream."0 g\n";
    }

    private static function spacingChanges(TextLine $line): array
    {
        $end = strlen($line->text);
        $words = $line->wordSpacingChanges;
        $letters = $line->letterSpacingChanges();
        if ($words === [] && $letters === [] && $line->wordSpacingPx === 0.0 && $line->letterSpacingPx === 0.0) {
            return [];
        }
        // PDF word and character spacing persist across line breaks and would affect
        // the extra space used for text extraction.
        if (($words === [] ? $line->wordSpacingPx : $words[array_key_last($words)]) != 0) {
            $reset = isset($letters[$end - 1]) && !str_ends_with($line->text, ' ') ? $end - 1 : $end;
            $words[$reset] = 0;
        }
        if (($letters === [] ? $line->letterSpacingPx : $letters[array_key_last($letters)]) != 0) {
            $letters[$end] = 0;
        }
        $changes = [];
        foreach (['Tw' => $words, 'Tc' => $letters] as $operator => $values) {
            foreach ($values as $at => $value) {
                $number = $value == 0 ? '0' : sprintf('%.6F', $value * self::POINTS_PER_PX);
                $changes[$at] = ($changes[$at] ?? '').$number.' '.$operator."\n";
            }
        }
        ksort($changes);

        return $changes;
    }

    private static function showText(
        TextLine $line,
        int $fontId,
        array &$fontIds,
        array &$mappedFonts,
        array &$languageIds,
    ): string {
        $fontSizePx = $line->fontSizePx;
        $text = $line->text;
        $original = $line->original;
        $hyphenAt = strlen($text) - $line->hyphenLength;
        $colors = $line->colorChanges;
        $languages = $line->languageChanges;
        $fonts = $line->fontChanges;
        $sizes = $line->sizeChanges;
        $rises = $line->riseChanges;
        $tabs = $line->tabAdjustments;
        $rise = 0;
        $spacing = self::spacingChanges($line);
        if ($line->spaceAfter) {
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
        do {
            if (key($spacing) === $offset) {
                if ($mapped) {
                    $stream .= sprintf("/F%d %.2F Tf\n", $fontId, $fontSizePx * self::POINTS_PER_PX);
                    $mapped = false;
                }
                $stream .= $spacing[$offset];
                next($spacing);
            }
            // A language change alone must preserve the paragraph's MCID
            // and text position. See W3C PDF19, example 3.
            if (key($languages) === $offset) {
                $stream .= $marked ? "EMC\n" : '';
                $language = $languages[$offset];
                $marked = $language !== null;
                if ($marked) {
                    $id = $languageIds[$language->tag] ??= count($languageIds) + 1;
                    if ($id > self::MAX_DICTIONARY_ENTRIES) {
                        throw new InvalidArgumentException('A PDF can contain up to 4,095 distinct inline language overrides.');
                    }
                    $stream .= "/Span /L{$id} BDC\n";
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
            $end = min($offset + self::MAX_STRING_BYTES, strlen($text), key($spacing) ?? PHP_INT_MAX,
                key($colors) ?? PHP_INT_MAX, key($languages) ?? PHP_INT_MAX, key($fonts) ?? PHP_INT_MAX,
                key($sizes) ?? PHP_INT_MAX, key($rises) ?? PHP_INT_MAX,
                $tab === null ? PHP_INT_MAX : $tab + 1);
            if ($line->hyphenLength > 0 && $offset < strlen($line->text)) {
                $end = min($end, $offset < $hyphenAt ? $hyphenAt : strlen($line->text));
            }
            $changed = $original !== null && $offset < $end && $original[$offset] !== $text[$offset];
            if ($switch || $changed !== $mapped) {
                if ($changed) {
                    $mappedFonts[$fontId] = true;
                }
                $stream .= sprintf('/F%d %.2F Tf ', $changed ? $fontId + 1 : $fontId, $fontSizePx * self::POINTS_PER_PX);
                $mapped = $changed;
            }
            if ($original !== null) {
                for ($i = $offset + 1; $i < $end; ++$i) {
                    if (($original[$i] !== $text[$i]) !== $mapped) {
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
            if ($tab === $end - 1) {
                $stream .= sprintf("[%.6F] TJ\n", -1000 * $tabs[$end - 1] / $fontSizePx);
                next($tabs);
            }
            $offset = $end;
        } while ($offset < strlen($text));
        if ($mapped) {
            $stream .= sprintf("/F%d %.2F Tf\n", $fontId, $fontSizePx * self::POINTS_PER_PX);
        }
        $stream .= $spacing[$offset] ?? '';
        if ($rise !== 0) {
            $stream .= "0 Ts\n";
        }

        // Consecutive lines can fall on different sheets.
        return $marked ? $stream."EMC\n" : $stream;
    }

    private static function serialize(array $objects, ?int $infoId): string
    {
        $pdf = "%PDF-1.4\n";
        $size = count($objects) + 1;
        $xref = "xref\n0 {$size}\n0000000000 65535 f \n";
        foreach ($objects as $id => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= "{$id} 0 obj\n{$object}\nendobj\n";
        }

        $offset = strlen($pdf);
        $info = $infoId === null ? '' : " /Info {$infoId} 0 R";

        return $pdf.$xref."trailer\n<< /Size {$size} /Root 1 0 R{$info} >>\nstartxref\n{$offset}\n%%EOF\n";
    }
}
