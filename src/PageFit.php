<?php

declare(strict_types=1);

namespace PocketArc\Galley;

enum PageFit
{
    case Sheet;
    case Width;
    case Height;
    case Trim;
    case PrintableArea;
}
