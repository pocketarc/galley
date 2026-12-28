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
    ) {
        if ($page !== null && $target !== null) {
            throw new InvalidArgumentException('Choose either an opening page or an opening target.');
        }
        if ($target !== null && ($target === '' || str_contains($target, "\0") || preg_match('//u', $target) !== 1)) {
            throw new InvalidArgumentException('The opening target must be a nonempty UTF-8 string without null bytes.');
        }
        if ($page !== null && $page < 1) {
            throw new InvalidArgumentException('The opening page must be at least 1.');
        }
    }
}
