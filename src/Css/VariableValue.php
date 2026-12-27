<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;

final readonly class VariableValue
{
    private const int MAX_BYTES = 65536;
    private const string CALL = '/(?<![a-z0-9_#@\x80-\xff\x1e-])var\(/i';

    private function __construct(
        public string $property,
        private array $parts,
        public array $references,
    ) {}

    public static function parse(string $property, string $source, array $strings, int $depth = 0): self
    {
        $invalid = "Unsupported CSS declaration: {$property}: {$source}.";
        if ($depth > 32 || strlen($source) > self::MAX_BYTES) {
            throw new InvalidArgumentException($invalid);
        }
        $ordinary = $depth === 0 && !str_starts_with($property, '--');
        if ($ordinary && str_starts_with($source, '{')) {
            if (Tokenizer::declarationBoundary($source, '}', 1) !== strlen($source) - 1) {
                throw new InvalidArgumentException($invalid);
            }
        } elseif (Tokenizer::declarationBoundary($source, $ordinary ? ';!{' : ';!') !== strlen($source)) {
            throw new InvalidArgumentException($invalid);
        }
        $parts = $references = [];
        $offset = 0;
        while (preg_match(self::CALL, $source, $match, PREG_OFFSET_CAPTURE, $offset)) {
            $start = $match[0][1];
            $parts[] = substr($source, $offset, $start - $offset);
            $end = Tokenizer::functionEnd($source, $start + 3);
            if ($end === null) {
                throw new InvalidArgumentException($invalid);
            }
            $arguments = explode(',', substr($source, $start + 4, $end - $start - 5), 2);
            $name = trim($arguments[0]);
            if (!preg_match('/(*UTF)\A'.Tokenizer::ESCAPABLE_IDENTIFIER.'\z/', $name)) {
                throw new InvalidArgumentException($invalid);
            }
            $name = Tokenizer::identifierValue($name, $strings);
            if (!str_starts_with($name, '--') || $name === '--') {
                throw new InvalidArgumentException($invalid);
            }
            $references[$name] = true;
            $fallback = null;
            if (isset($arguments[1])) {
                $fallback = self::parse($property, $arguments[1], $strings, $depth + 1);
                $references += $fallback->references;
            }
            $parts[] = [$name, $fallback];
            $offset = $end;
        }
        $parts[] = substr($source, $offset);
        if ($ordinary && $references === []) {
            throw new InvalidArgumentException($invalid);
        }

        return new self($property, $parts, $references);
    }

    public function substitute(array $values): ?string
    {
        $result = '';
        foreach ($this->parts as $part) {
            if (is_string($part)) {
                $result .= $part;
            } else {
                [$name, $fallback] = $part;
                $value = $values[$name] ?? $fallback?->substitute($values);
                if ($value === null) {
                    return null;
                }
                // Variable substitution preserves token boundaries. A number and a unit in separate tokens
                // cannot form a length.
                $result .= "\v".$value."\v";
            }
            if (strlen($result) > self::MAX_BYTES) {
                return null;
            }
        }

        return $result;
    }
}
