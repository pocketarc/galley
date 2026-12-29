<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Html\TextRole;

final class SelectorParser
{
    // Deeply nested functions can exhaust small PHP stacks during parsing or matching.
    private const int MAX_NESTING = 64;
    private const string NTH = '/:nth-((?:last-)?(?:child|of-type))\(([^()]*?)(\)|\sof(?![a-z0-9_-]))/Ai';

    private int $offset = 0;
    private int $nextPrefix = 0;
    private array $prefixes = [];
    private bool $needsTotals = false;
    private array $filterAxes = [];
    private array $filters = [];

    public function __construct(private readonly string $source, private readonly array $strings) {}

    public function parse(): Selector
    {
        $specificity = [0, 0, 0, 0];
        $subject = $this->chain($specificity, 0);
        if ($this->offset !== strlen($this->source)) {
            throw Selector::unsupported($this->source, $this->strings);
        }

        return $this->selector($subject, $specificity);
    }

    private function selector(CompoundSelector $subject, array $specificity): Selector
    {
        return new Selector($subject, $this->prefixes, $this->needsTotals, $specificity, $this->filters);
    }

    private function chain(array &$specificity, int $depth): CompoundSelector
    {
        // Prefix 0 is a valid starting point for every branch at every element.
        // Nested branches share one tree walk. Reusing a combinator ID
        // can mix partial matches from different branches.
        $prefix = 0;
        while (true) {
            $compound = $this->compound($prefix, $specificity, $depth);
            $start = $this->offset;
            $this->skipWhitespace();
            $next = $this->source[$this->offset] ?? '';
            if ($next === '' || $next === ',' || $next === ')') {
                return $compound;
            }
            if ($next === '>' || $next === '+' || $next === '~') {
                $combinator = $next;
                ++$this->offset;
                $this->skipWhitespace();
            } elseif (strspn($this->source, "\v", $start) < $this->offset - $start) {
                $combinator = ' ';
            } else {
                throw Selector::unsupported($this->source, $this->strings);
            }
            $this->prefixes[$prefix][++$this->nextPrefix] = [$compound, $combinator];
            $prefix = $this->nextPrefix;
        }
    }

    private function skipWhitespace(): void
    {
        $this->offset += strspn($this->source, " \t\n\r\f\v", $this->offset);
    }

    private function compound(int $prefix, array &$specificity, int $depth): CompoundSelector
    {
        $selector = $this->source;
        $start = $this->offset;
        $tag = '';
        if (preg_match('/[a-z][a-z0-9_-]*|\*/Ai', $selector, $type, 0, $this->offset)) {
            if ($type[0] !== '*') {
                $tag = strtolower($type[0]);
                if (Markup::defaultDisplay($tag) === null) {
                    throw Selector::unsupported($selector, $this->strings);
                }
                ++$specificity[3];
            }
            $this->offset += strlen($type[0]);
        }

        $qualifiers = '';
        $positions = [];
        $attributes = [];
        $conditions = [];
        $headingTags = null;
        $empty = false;
        while ($this->offset < strlen($selector)) {
            if ($selector[$this->offset] === '[') {
                $attributes[] = AttributeSelector::read($selector, $this->offset, $this->strings);
                ++$specificity[2];
                continue;
            }
            if (preg_match('/:(is|where|not)\(/Ai', $selector, $token, 0, $this->offset)) {
                $this->offset += strlen($token[0]);
                $name = strtolower($token[1]);
                [$options, $maximum] = $this->arguments($depth + 1);
                $conditions[] = [$name === 'not', $options];
                if ($name !== 'where') {
                    self::addSpecificity($specificity, $maximum);
                }
                continue;
            }
            if (preg_match('/[.#][a-z_][a-z0-9_-]*/Ai', $selector, $token, 0, $this->offset)) {
                $qualifiers .= $token[0];
                ++$specificity[$token[0][0] === '#' ? 1 : 2];
            } elseif (preg_match('/:(?:root|scope)/Ai', $selector, $token, 0, $this->offset)) {
                // A document stylesheet has no separate scoping root.
                $qualifiers .= ':root';
                ++$specificity[2];
            } elseif (preg_match('/:empty/Ai', $selector, $token, 0, $this->offset)) {
                $empty = true;
                ++$specificity[2];
            } elseif (preg_match('/:heading(?:\(([^()]*)\))?/Ai', $selector, $token, 0, $this->offset)) {
                $tags = $this->headingTags($token[1] ?? null);
                $headingTags = $headingTags === null ? $tags : array_intersect_key($headingTags, $tags);
                ++$specificity[2];
            } elseif (preg_match('/:(first|last|only)-(child|of-type)/Ai', $selector, $token, 0, $this->offset)) {
                $which = strtolower($token[1]);
                $axis = strtolower($token[2]);
                if ($which !== 'last') {
                    $positions[$axis][] = AnPlusB::first();
                }
                if ($which !== 'first') {
                    $positions['last-'.$axis][] = AnPlusB::first();
                }
                ++$specificity[2];
            } elseif (preg_match(self::NTH, $selector, $token, 0, $this->offset)) {
                $this->offset += strlen($token[0]);
                $axis = strtolower($token[1]);
                $formula = AnPlusB::parse($token[2]) ?? throw Selector::unsupported($selector, $this->strings);
                ++$specificity[2];
                if ($token[3] !== ')') {
                    $axis = $this->filteredAxis($axis, $specificity, $depth + 1);
                }
                $positions[$axis][] = $formula;
                continue;
            } else {
                break;
            }
            $this->offset += strlen($token[0]);
        }
        if ($this->offset === $start) {
            throw Selector::unsupported($selector, $this->strings);
        }
        if (isset($positions['last-child']) || isset($positions['last-of-type'])) {
            $this->needsTotals = true;
        }

        return new CompoundSelector($prefix, $tag, $qualifiers, $positions, $attributes, $conditions, $headingTags, $empty);
    }

    private function headingTags(?string $arguments): array
    {
        if ($arguments === null) {
            return TextRole::HEADING_LEVELS;
        }

        $tags = [];
        foreach (explode(',', $arguments) as $argument) {
            $integer = trim($argument, " \t\n\r\f\v");
            if (!preg_match('/\A[+-]?[0-9]+\z/', $integer)) {
                throw Selector::unsupported($this->source, $this->strings);
            }
            $level = ltrim($integer, '+0');
            if (strlen($level) === 1) {
                $tags['h'.$level] = true;
            }
        }

        return array_intersect_key(TextRole::HEADING_LEVELS, $tags);
    }

    private function filteredAxis(string $axis, array &$specificity, int $depth): int
    {
        if ($axis !== 'child' && $axis !== 'last-child') {
            throw Selector::unsupported($this->source, $this->strings);
        }

        // Each filter needs its own prefix table for combinators because Galley scans the whole document once per filter.
        $parser = new self($this->source, $this->strings);
        $parser->offset = $this->offset;
        $parser->filterAxes = &$this->filterAxes;
        [$options, $maximum] = $parser->arguments($depth);
        $source = trim(substr($this->source, $this->offset, $parser->offset - $this->offset - 1));
        $key = Tokenizer::restore($source, $this->strings);
        $this->offset = $parser->offset;
        self::addSpecificity($specificity, $maximum);

        $subject = count($options) === 1 ? $options[0] : new CompoundSelector(0, '', '', conditions: [[false, $options]]);
        $reverse = $axis === 'last-child';
        $this->needsTotals = $this->needsTotals || $reverse;

        [$id, $filter] = $this->filterAxes[$key] ??= [
            count($this->filterAxes) + 1,
            $parser->selector($subject, $maximum),
        ];
        $this->filters[$id] ??= [$filter, false];
        if ($reverse) {
            $this->filters[$id][1] = true;

            return -$id;
        }

        return $id;
    }

    private static function addSpecificity(array &$specificity, array $rank): void
    {
        foreach ($rank as $index => $value) {
            $specificity[$index] += $value;
        }
    }

    private function arguments(int $depth): array
    {
        if ($depth > self::MAX_NESTING) {
            throw Selector::unsupported($this->source, $this->strings);
        }
        // Skipping an unsupported entry in `:not()` can include elements meant to be excluded.
        $options = [];
        $maximum = [0, 0, 0, 0];
        while (true) {
            $this->skipWhitespace();
            $rank = [0, 0, 0, 0];
            $options[] = $this->chain($rank, $depth);
            $maximum = max($maximum, $rank);
            $delimiter = $this->source[$this->offset] ?? '';
            if ($delimiter === ')') {
                ++$this->offset;
                break;
            }
            if ($delimiter !== ',') {
                throw Selector::unsupported($this->source, $this->strings);
            }
            ++$this->offset;
        }

        return [$options, $maximum];
    }
}
