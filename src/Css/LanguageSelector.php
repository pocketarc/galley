<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class LanguageSelector
{
    private const string IDENTIFIER = <<<'REGEX'
        ~\A (?: -? (?: [a-z_] | \\\* ) | -- ) (?: [a-z0-9_-]++ | \\\* )*+ \z~ix
        REGEX;

    private function __construct(private array $ranges) {}

    public static function parse(string $arguments, array $strings): ?self
    {
        $ranges = [];
        foreach (explode(',', $arguments) as $argument) {
            $token = trim($argument, " \t\n\r\f\v");
            if (preg_match('/\A\x1f(\d+)\x1f\z/', $token, $match)) {
                $range = $strings[$match[1]];
            } elseif (preg_match(self::IDENTIFIER, $token)) {
                $range = str_replace('\*', '*', $token);
            } else {
                return null;
            }
            $ranges[] = $range === '' ? [] : explode('-', strtolower($range));
        }

        return new self($ranges);
    }

    public function matches(array $subtags): bool
    {
        return array_any($this->ranges, static fn (array $range) => self::matchesRange($range, $subtags));
    }

    private static function matchesRange(array $range, array $subtags): bool
    {
        if ($range === [] || $subtags === []) {
            return $range === $subtags;
        }
        if ($range[0] !== '*' && $range[0] !== $subtags[0]) {
            return false;
        }

        $index = 1;
        for ($i = 1; $i < count($range); ++$i) {
            if ($range[$i] === '*') {
                continue;
            }
            // RFC 4647 §3.3.2 allows skipping script subtags such as Latn.
            // Never skip a singleton. It starts an extension or a private-use sequence.
            while (isset($subtags[$index]) && $subtags[$index] !== $range[$i]) {
                if (strlen($subtags[$index]) === 1) {
                    return false;
                }
                ++$index;
            }
            if (!isset($subtags[$index])) {
                return false;
            }
            ++$index;
        }

        return true;
    }
}
