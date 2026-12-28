<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

enum ListSymbol: string
{
    case Disc = 'disc';
    case Circle = 'circle';
    case Square = 'square';
    case DisclosureOpen = 'disclosure-open';
    case DisclosureClosed = 'disclosure-closed';
    case None = 'none';
}
