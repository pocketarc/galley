<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

enum TextSource: string
{
    case Text = 'text';
    case FirstLetter = 'first-letter';
    case Before = 'before';
    case After = 'after';
}
