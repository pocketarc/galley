<?php

declare(strict_types=1);

namespace PocketArc\Galley;

enum NavigationPanel: string
{
    case None = 'UseNone';
    case Bookmarks = 'UseOutlines';
    case Thumbnails = 'UseThumbs';
}
