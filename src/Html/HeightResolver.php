<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Closure;
use PocketArc\Galley\Css\FirstPageHeight;

final readonly class HeightResolver
{
    public function __construct(
        public int $axes, private ?Closure $resolve, public array $viewportValidators = [], public ?FirstPageWidth $width = null,
        public array $decoration = [],
        public ?FirstPageRow $row = null,
    ) {}

    public function isDefinite(): bool
    {
        return $this->resolve !== null;
    }

    public function forInline(array $validators, array $decoration): self
    {
        return $this->viewportValidators === $validators && $this->decoration === $decoration
            ? $this : new self($this->axes, $this->resolve, $validators, $this->width, $decoration, $this->row);
    }

    public function __invoke(string $name, bool $border = false): ?FirstPageHeight
    {
        $block = $this->resolved($name);
        if ($border || $block?->height > 0) {
            $this->validate($name);
        }

        return $block;
    }

    public function validate(string $name): void
    {
        foreach ($this->viewportValidators as $validate) {
            $validate($name);
        }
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
