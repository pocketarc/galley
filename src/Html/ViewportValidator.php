<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Closure;
use InvalidArgumentException;
use WeakMap;

final readonly class ViewportValidator
{
    private WeakMap $results;

    private function __construct(
        private ?self $parent, private array $groups, private string $signature, private Closure $sheetKey, private Closure $check,
    ) {
        $this->results = new WeakMap();
    }

    public static function extend(?self $parent, string $signature, Closure $sheetKey, Closure $check): self
    {
        $groups = $parent->groups ?? [];
        // Nesting depth does not affect identical border calculations on the same sheet.
        foreach ($groups as $group) {
            if (isset($group[$signature])) {
                return $parent;
            }
        }

        // Merging unequal sets would copy the larger set for each descendant.
        $group = [$signature => true];
        while (isset($groups[count($group)])) {
            $size = count($group);
            $group += $groups[$size];
            unset($groups[$size]);
        }
        $groups[count($group)] = $group;

        return new self($parent, $groups, $signature, $sheetKey, $check);
    }

    public function additions(?self $ancestor): iterable
    {
        for ($node = $this; $node !== $ancestor; $node = $node->parent) {
            yield $node->signature => $node->check;
        }
    }

    public function __invoke(string $name): void
    {
        // Two sheets can share a cached content height even if only one has fractional border terms.
        $this->validate($name, ($this->sheetKey)($name));
    }

    private function validate(string $name, object $key): void
    {
        if (!isset($this->results[$key])) {
            try {
                $this->parent?->validate($name, $key);
                ($this->check)($name);
                $this->results[$key] = true;
            } catch (InvalidArgumentException $error) {
                $this->results[$key] = $error;
            }
        }
        if ($this->results[$key] instanceof InvalidArgumentException) {
            throw $this->results[$key];
        }
    }
}
