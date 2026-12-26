<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

enum WrapMode
{
    case AllowSplits;
    case KeepWords;
    case NoWrap;
}
