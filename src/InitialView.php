<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use InvalidArgumentException;

final readonly class InitialView
{
    public function __construct(
        public ?int $page = null,
        public ?NavigationPanel $panel = null,
        public ?PageLayout $layout = null,
        public ?string $target = null,
        public ?int $zoomPercent = null,
        public ?PageFit $fit = null,
    ) {
        if ($page !== null && $target !== null) {
            throw new InvalidArgumentException('Choose either an opening page or an opening target.');
        }
        if ($target !== null && ($target === '' || str_contains($target, "\0") || preg_match('//u', $target) !== 1)) {
            throw new InvalidArgumentException('The opening target must be a nonempty UTF-8 string without null bytes.');
        }
        // The supported range follows the approximate Acrobat zoom range in Appendix C of the PDF 1.4 reference.
        // PDF readers may support a narrower range.
        if ($zoomPercent !== null && ($zoomPercent < 8 || $zoomPercent > 3200)) {
            throw new InvalidArgumentException('The opening zoom must be between 8% and 3200%.');
        }
        if ($fit !== null && $zoomPercent !== null) {
            throw new InvalidArgumentException('Set either an opening fit or a zoom percentage.');
        }
        if ($fit !== null && $target !== null) {
            throw new InvalidArgumentException('Fit cannot be combined with target.');
        }
        if ($page !== null && $page < 1) {
            throw new InvalidArgumentException('The opening page must be at least 1.');
        }
    }
}
