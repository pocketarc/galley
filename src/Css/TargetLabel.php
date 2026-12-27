<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;

final readonly class TargetLabel
{
    public string $key;

    public function __construct(public Element $element, public string $side)
    {
        $this->key = spl_object_id($element).$side;
    }
}
