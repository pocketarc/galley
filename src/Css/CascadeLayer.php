<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;

final class CascadeLayer
{
    private const string INVALID_RULE = 'The CSS @layer rule is invalid.';

    private array $children = [];
    public private(set) int $rank = 0;

    public function declare(string $prelude, bool $block, array $strings, bool $active): self
    {
        if ($block && $prelude === '') {
            $child = new self();
            if ($active) {
                $this->children[] = $child;
            }

            return $child;
        }
        if ($block && str_contains($prelude, ',')) {
            throw new InvalidArgumentException(self::INVALID_RULE);
        }
        $layer = $this;
        foreach (explode(',', $prelude) as $name) {
            $layer = $this;
            foreach (explode('.', trim($name)) as $part) {
                if (!preg_match('/\A'.Tokenizer::ESCAPABLE_IDENTIFIER.'\z/u', $part)) {
                    throw new InvalidArgumentException(self::INVALID_RULE);
                }
                $segment = Tokenizer::identifierValue($part, $strings);
                if (in_array(strtolower($segment), ['initial', 'inherit', 'unset', 'revert', 'revert-layer', 'revert-rule'], true)) {
                    throw new InvalidArgumentException(self::INVALID_RULE);
                }
                if ($active) {
                    $layer = $layer->children[':'.$segment] ??= new self();
                }
            }
        }

        return $layer;
    }

    public function order(): void
    {
        // Visit each parent before its children and later siblings before earlier ones.
        $stack = [$this];
        $rank = 0;
        while ($stack !== []) {
            $layer = array_pop($stack);
            $layer->rank = $rank--;
            foreach ($layer->children as $child) {
                $stack[] = $child;
            }
            $layer->children = [];
        }
    }
}
