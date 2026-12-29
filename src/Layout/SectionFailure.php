<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

enum SectionFailure
{
    case Block;
    case Width;
    case PageLimit;
}
