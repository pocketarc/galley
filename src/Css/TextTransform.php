<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

enum TextTransform: string
{
    case None = 'none';
    case Uppercase = 'uppercase';
    case Lowercase = 'lowercase';
    case Capitalize = 'capitalize';
}
