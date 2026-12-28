<?php

declare(strict_types=1);

namespace PocketArc\Galley;

enum PageLayout
{
    case SinglePage;
    case OneColumn;
    case TwoColumnLeft;
    case TwoColumnRight;
}
