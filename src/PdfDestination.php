<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use PocketArc\Galley\Layout\LayoutTarget;

final readonly class PdfDestination
{
    private string $position;

    public function __construct(string $pageReference, Paper $paper, ?LayoutTarget $target = null)
    {
        // Use unrotated PDF coordinates for the displayed sheet's top-left corner.
        $left = $paper->orientation === PageOrientation::RotateLeft ? $paper->widthPt : 0;
        $rotatedRight = $paper->orientation === PageOrientation::RotateRight;
        if ($target === null) {
            $top = $rotatedRight ? 0 : $paper->heightPt;
        } else {
            $edge = $rotatedRight ? $target->bottomPx : $target->topPx;
            $top = $paper->heightPt - $edge * Paper::POINTS_PER_PX;
        }
        // Capture the coordinates before layout advances. Layout changes can move the target.
        $this->position = sprintf('%s /XYZ %.6F %.6F', $pageReference, $left, $top);
    }

    public function output(?int $zoomPercent = null): string
    {
        // Keep the reader's current zoom when the same position is opened from a link or bookmark.
        $zoom = $zoomPercent === null ? 'null' : sprintf('%.2F', $zoomPercent / 100);

        return "[{$this->position} {$zoom}]";
    }
}
