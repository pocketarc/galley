<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Html\Block;
use PocketArc\Galley\Html\BreakType;
use PocketArc\Galley\Html\ElementStrings;
use PocketArc\Galley\Html\SpaceMode;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\Paper;

final class TrailingMargins
{
    public int $from = 0;
    private ?Generator $ahead = null;
    private ?int $width = null;
    private ?int $start = null;
    private ?int $margin = null;

    public function __construct(
        private readonly Closure $children,
        private readonly ?int $height,
        private readonly BlockWidth $parent,
        private readonly Closure $breakerFor,
        private readonly Closure $blockPaper,
    ) {}

    private static function siblings(Closure $children, ?int $height): Generator
    {
        // A separate iterator over the same children keeps lookahead from consuming link targets or running
        // headers. Evaluating width-dependent lengths immediately avoids retaining thousands of calculated
        // lengths.
        foreach ($children($height) as $part) {
            yield $part;
        }
    }

    public function pixels(Paper $paper, PageBreak &$before): ?int
    {
        $width = $paper->printableWidthPx;
        if (!$before->forcesPage() && $this->width === $width && $this->start === $this->from) {
            return $this->margin;
        }
        // The iterator is reusable for later siblings unless it's exhausted or a change in printable width could
        // give a skipped sibling a row.
        if ($this->ahead === null || !$this->ahead->valid()
            || (($this->width !== $width || $before->forcesPage()) && $this->ahead->key() > $this->from)) {
            $this->ahead = self::siblings($this->children, $this->height);
        }
        $this->width = $width;
        $this->start = $this->from;
        $this->margin = null;
        while ($this->ahead->valid() && $this->ahead->key() < $this->from) {
            $this->ahead->next();
        }
        // The first later sibling with a row rules out the current row as the last. Only the last row needs space
        // for the parent's bottom edge and any margins from trailing blocks without rows.
        $margin = 0;
        while ($this->ahead->valid()) {
            $part = $this->ahead->current();
            if ($part instanceof Block) {
                $gap = $this->measure($part, $this->parent, $width, $before);
                // After a forced break, the next sheet's width can change even if
                // the current sheet's width stays the same.
                if ($before->forcesPage()) {
                    $this->width = null;
                }
                if ($gap === null) {
                    return null;
                }
                $margin = max($margin, $gap);
            } elseif (!self::ignorableAfterBreak($part)) {
                return null;
            }
            $this->ahead->next();
        }

        return $this->margin = $margin;
    }

    private function measure(Block $block, BlockWidth $parent, int $width, PageBreak &$before): ?int
    {
        if ($block->separateOpening || $block->marker !== null || $block->minimumHeight > 0 || $block->intrinsicHeight > 0
            || $block->borderTop > 0 || $block->borderBottom > 0 || !$block->children instanceof Closure) {
            return null;
        }
        $before = $before->combine($block->breakBefore);
        $opening = $width;
        if ($block->openingPage !== null || $block->flowRoot) {
            [$paper, $changesName] = ($this->blockPaper)($block, $before);
            $opening = $paper->printableWidthPx;
            if ($changesName) {
                $this->width = null;
            }
        }
        foreach ([$block->paddingTop, $block->paddingBottom] as $padding) {
            try {
                if ((is_int($padding) ? $padding : $parent->childLength($padding, $opening)) > 0) {
                    return null;
                }
            } catch (InvalidArgumentException) {
                return null;
            }
        }
        $margin = 0;
        foreach ([$block->marginTop, $block->marginBottom] as $length) {
            try {
                $margin = max($margin, is_int($length) ? $length : $parent->childLength($length, $width));
            } catch (InvalidArgumentException) {
                // Only the sheet that contains the block should report invalid lengths.
            }
        }
        $constraint = null;
        foreach (($block->children)($block->height) as $child) {
            if ($child instanceof Block) {
                $constraint ??= new BlockWidth($block, $parent, ($this->breakerFor)($block->alignment->font));
                $gap = $this->measure($child, $constraint, $block->flowRoot ? $opening : $width, $before);
                // Even an empty child's positive margin gives the enclosing flow root a row.
                if ($gap === null || ($block->flowRoot && $gap > 0)) {
                    return null;
                }
                $margin = max($margin, $gap);
            } elseif (!self::ignorableAfterBreak($child)) {
                return null;
            }
        }

        $before = $before->combine($block->breakAfter);

        return $margin;
    }

    private static function ignorableAfterBreak(Block|BreakType|ElementStrings|InlineBox|TextRun|string $part): bool
    {
        if ($part instanceof TextRun) {
            return $part->text === TextRun::SOFT_HYPHEN
                || ($part->spaces === SpaceMode::Collapse && trim($part->text) === '');
        }

        return $part instanceof ElementStrings || $part instanceof InlineBox || $part === BreakType::Opportunity
            || (is_string($part) && trim($part) === '');
    }
}
