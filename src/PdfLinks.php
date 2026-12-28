<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use InvalidArgumentException;
use PocketArc\Galley\Html\ExternalLink;
use PocketArc\Galley\Html\InternalLink;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\Layout\LayoutTarget;
use PocketArc\Galley\Layout\TextLine;

final class PdfLinks
{
    private ?string $start = null;
    private array $destinations = [];
    private array $names = [];
    private array $lastLink = [];
    private array $links = [];

    public function start(Paper $paper, int $page): void
    {
        $top = $paper->orientation === PageOrientation::RotateRight ? 0 : $paper->heightPt;
        $this->start = self::position($paper, $page, $top);
    }

    public function destination(LayoutTarget $target, Paper $paper, int $page): void
    {
        $edge = $paper->orientation === PageOrientation::RotateRight ? $target->bottomPx : $target->topPx;
        $top = $paper->heightPt - $edge * Paper::POINTS_PER_PX;
        $this->destinations[$target->key] ??= self::position($paper, $page, $top);
        foreach ($target->names as $name) {
            $this->names[PdfWriter::encodeTextString('Dests', $name)] = $target->key;
        }
    }

    public function positionFor(LayoutTarget $target): ?string
    {
        return $this->destinations[$target->key] ?? null;
    }

    public function namedDestinations(array &$objects): array
    {
        // Sort the encoded bytes before adding the angle brackets. Shorter names then come before names that extend them.
        ksort($this->names, SORT_STRING);
        $pairs = [];
        $references = [];
        foreach ($this->names as $hex => $key) {
            if (!isset($references[$key])) {
                $objects[] = $this->destinations[$key];
                $references[$key] = count($objects).' 0 R';
            }
            $pairs["<{$hex}>"] = "<{$hex}> ".$references[$key];
        }

        return $pairs;
    }

    private static function position(Paper $paper, int $page, float $top): string
    {
        $left = $paper->orientation === PageOrientation::RotateLeft ? $paper->widthPt : 0;

        return sprintf('[%d 0 R /XYZ %.6F %.6F null]', $page, $left, $top);
    }

    public function tags(
        TextLine $line,
        Paper $paper,
        int $page,
        int $paragraph,
        array &$objects,
        array &$parents,
        array &$fragments,
    ): array {
        $tags = [];
        $ranges = $line->linkChanges === [] ? [[null, 0, 0, 0]] : $line->linkRanges();
        foreach ($ranges as $offset => [$link, $left, $right, $end]) {
            $mcid = count($parents);
            $reference = "<< /Type /MCR /Pg {$page} 0 R /MCID {$mcid} >>";
            $rect = $link === null ? null : self::rectangle($line, $paper, $left, $right);
            if ($rect === null) {
                $parents[] = "{$paragraph} 0 R";
                $fragments[] = $reference;
                $tags[$offset] = "/Span << /MCID {$mcid} >> BDC\n";
            } else {
                $id = $this->lastLink[$paragraph] ?? null;
                if ($id === null || $this->links[$id]['source'] !== $link
                    || $fragments[array_key_last($fragments)] !== "{$id} 0 R") {
                    $objects[] = '';
                    $id = $this->lastLink[$paragraph] = count($objects);
                    $fragments[] = "{$id} 0 R";
                    $this->links[$id] = ['parent' => $paragraph, 'source' => $link, 'label' => '', 'items' => []];
                }
                $parents[] = "{$id} 0 R";
                $tags[$offset] = "/Link << /MCID {$mcid} >> BDC\n";
                $this->links[$id]['items'][] = [$reference, $page, $rect];
                $remaining = PdfWriter::MAX_STRING_BYTES + 1 - strlen($this->links[$id]['label']);
                if ($link->label === '' && $remaining > 0) {
                    $length = max(0, min($end, strlen($line->text) - $line->hyphenLength) - $offset);
                    $source = substr($line->original ?? $line->text, $offset, $length);
                    $source = str_replace(TextRun::CONTINUATION, '', $source);
                    $label = WinAnsi::pdfText(WinAnsi::decode($source));
                    if ($end === strlen($line->text) && $line->spaceAfter) {
                        $label .= ' ';
                    }
                    $this->links[$id]['label'] .= substr($label, 0, $remaining);
                }
            }
            self::checkCount(count($parents));
            self::checkCount(count($fragments));
        }

        return $tags;
    }

    private static function rectangle(TextLine $line, Paper $paper, float $left, float $right): ?string
    {
        $scale = Paper::POINTS_PER_PX;
        $left = max(0, $left, $line->clip->left ?? 0) * $scale;
        $right = min($paper->widthPt, min($right, $line->clip->right ?? $right) * $scale);
        $top = max(0, $line->baselinePx - $line->baselineOffsetPx, $line->clip->top ?? 0);
        $bottom = min($line->baselinePx + $line->belowBaselinePx, $line->clip->bottom ?? $paper->heightPx);
        $y1 = max(0, $paper->heightPt - $bottom * $scale);
        $y2 = $paper->heightPt - $top * $scale;

        return $left < $right && $y1 < $y2 ? sprintf('[%.6F %.6F %.6F %.6F]', $left, $y1, $right, $y2) : null;
    }

    public static function checkCount(int $count): void
    {
        if ($count > PdfWriter::MAX_ARRAY_ITEMS) {
            throw new InvalidArgumentException('A PDF array of link annotations or tagged text fragments cannot exceed 8,191 entries.');
        }
    }

    private function linkEntry(InternalLink|ExternalLink $source, array &$objects, array &$actions): ?string
    {
        // PDF link annotations cannot contain both a web action and a page destination.
        if ($source instanceof ExternalLink) {
            // Store one action per address because a long URL can appear on every line of a wrapped link.
            if (!isset($actions[$source->url])) {
                $objects[] = '<< /S /URI /URI <'.bin2hex($source->url).'> >>';
                $actions[$source->url] = count($objects).' 0 R';
            }

            return '/A '.$actions[$source->url];
        }
        $destination = $source->key === null ? $this->start : ($this->destinations[$source->key] ?? null);

        return $destination === null ? null : '/Dest '.$destination;
    }

    public function write(array &$objects, array &$parentTree): void
    {
        // Resolve link destinations after all page objects have numbers.
        $actions = $annotations = [];
        $labels = [];
        foreach ($this->links as $id => $link) {
            $source = $link['source'];
            $entry = $this->linkEntry($source, $objects, $actions);
            $alt = '';
            if ($entry !== null && $source->label !== '') {
                $key = $source->label;
                if (!isset($labels[$key])) {
                    $objects[] = '<'.PdfWriter::encodeTextString('Alt', $source->label).'>';
                    $labels[$key] = count($objects).' 0 R';
                }
                $label = $labels[$key];
                $alt = " /Alt {$label}";
            } else {
                $label = rtrim($link['label'], ' ');
                if (strlen($label) > PdfWriter::MAX_STRING_BYTES) {
                    $label = substr($label, 0, PdfWriter::MAX_STRING_BYTES - 3).'...';
                }
                $label = '<'.WinAnsi::labelHex($label).'>';
                if ($entry !== null && count($link['items']) > 1) {
                    $objects[] = $label;
                    $label = count($objects).' 0 R';
                }
            }
            $kids = [];
            foreach ($link['items'] as [$reference, $page, $rect]) {
                $kids[] = $reference;
                self::checkCount(count($kids));
                if ($entry === null) {
                    continue;
                }
                $key = count($parentTree);
                $parentTree[] = "{$key} {$id} 0 R";
                $objects[] = "<< /Type /Annot /Subtype /Link /P {$page} 0 R /Rect {$rect} /Border [0 0 0]"
                    ." {$entry} /Contents {$label} /StructParent {$key} >>";
                $annotation = count($objects).' 0 R';
                $annotations[$page][] = $annotation;
                $kids[] = "<< /Type /OBJR /Pg {$page} 0 R /Obj {$annotation} >>";
                self::checkCount(count($kids));
            }
            $role = $entry === null ? 'Span' : 'Link';
            $objects[$id] = "<< /Type /StructElem /S /{$role} /P {$link['parent']} 0 R{$alt} /K [".implode(' ', $kids).'] >>';
        }
        foreach ($annotations as $page => $refs) {
            self::checkCount(count($refs));
            $objects[$page] = substr($objects[$page], 0, -2).'/Annots ['.implode(' ', $refs).'] >>';
        }
    }
}
