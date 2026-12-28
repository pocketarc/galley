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
    ) {
        if ($page !== null && $page < 1) {
            throw new InvalidArgumentException('The opening page must be at least 1.');
        }
    }
}
