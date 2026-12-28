<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

final readonly class InternalLink
{
    public string $label;

    public function __construct(public ?string $key, string $label = '')
    {
        $this->label = trim(preg_replace('/[ \t\r\n\f]+/', ' ', $label), ' ');
    }
}
