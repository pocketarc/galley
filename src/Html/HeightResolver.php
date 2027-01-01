<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Closure;
use PocketArc\Galley\Css\FirstPageHeight;

final readonly class HeightResolver
{
    public function __construct(public int $axes, private ?Closure $resolve, public array $viewportValidators = []) {}

    public function isDefinite(): bool
    {
        return $this->resolve !== null;
    }

    public function __invoke(string $name, bool $border = false): ?FirstPageHeight
    {
        $block = $this->resolved($name);
        if ($border || $block?->height > 0) {
            foreach ($this->viewportValidators['box'] ?? [] as $validate) {
                $validate($name);
            }
        }
        if ($border) {
            foreach ($this->viewportValidators['height'] ?? [] as $validate) {
                $validate($name);
            }
        }

        return $block;
    }

    public function resolved(string $name): ?FirstPageHeight
    {
        $block = $this->upperBound($name);
        if ($block?->deferredError !== null) {
            throw $block->deferredError;
        }

        return $block;
    }

    public function upperBound(string $name): ?FirstPageHeight
    {
        return $this->resolve?->__invoke($name);
    }
}
