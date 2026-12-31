<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

enum DeclarationContext
{
    case Element;
    case PseudoElement;
    case Page;
    case MarginBox;

    public function isElement(): bool
    {
        return $this === self::Element || $this === self::PseudoElement;
    }
}
