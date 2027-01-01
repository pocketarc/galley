<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Closure;
use PocketArc\Galley\Css\FirstPageHeight;

final readonly class HeightResolver
{
    public function __construct(public int $axes, private ?Closure $resolve, public array $borderValidators = []) {}

    public function isDefinite(): bool
    {
        return $this->resolve !== null;
    }

    public function __invoke(string $name): ?FirstPageHeight
    {
        $block = $this->upperBound($name);
        if ($block?->deferredError !== null) {
            throw $block->deferredError;
        }
        if ($block?->height > 0) {
            $this->validateBorders($name);
        }

        return $block;
    }

    public function validateBorders(string $name): void
    {
        foreach ($this->borderValidators as $validate) {
            $validate($name);
        }
    }

    public function upperBound(string $name): ?FirstPageHeight
    {
        return $this->resolve?->__invoke($name);
    }
}
