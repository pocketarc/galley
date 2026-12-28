<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

final readonly class InternalLink
{
    public function __construct(public ?string $key, public string $label = '')
    {
    }
}
