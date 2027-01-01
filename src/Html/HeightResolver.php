<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Closure;
use PocketArc\Galley\Css\FirstPageHeight;

final readonly class HeightResolver
{
    public function __construct(public int $axes, private Closure $resolve) {}

    public function __invoke(string $name): FirstPageHeight
    {
        $block = $this->upperBound($name);
        if ($block->deferredError !== null) {
            throw $block->deferredError;
        }
        foreach ($block->borderValidators as $validate) {
            $validate($name);
        }

        return $block;
    }

    public function upperBound(string $name): FirstPageHeight
    {
        return ($this->resolve)($name);
    }
}
