<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use InvalidArgumentException;

final class PageLimitExceeded extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('A document can have at most 8,191 pages.');
    }
}
