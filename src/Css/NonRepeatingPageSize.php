<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;

final class NonRepeatingPageSize extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('A :nth() rule changes the printable width or height after sheet 3.'
            .' In this layout, the printable size must stay the same for each page name and side.'
            .' Use a named page for a different size.');
    }
}
