<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use OverflowException;
use PocketArc\Galley\Html\TextRole;

final class SelectorParser
{
    // Deeply nested functions can exhaust small PHP stacks during parsing or matching.
    private const int MAX_NESTING = 64;
    private const string NTH = '/(*UTF):nth-((?:last-)?(?:child|of-type))\(\s*+((?:\+\x0b*+)?+[^()]*?)(?:\)|\s('
        .Tokenizer::ESCAPABLE_IDENTIFIER.'))/Air';

    private const string PSEUDO_ELEMENT = '/(?|::(marker|details-content)|::?((?:before|after)(?:::marker)?))(?![a-z0-9_-])/Ai';
    private const string TYPE = '/(?:(?:\*\x0b*+)?\|\x0b*+)?('.Tokenizer::ESCAPABLE_IDENTIFIER.'|\*)/Au';
    private const string CLASS_OR_ID = '/[.#]'.Tokenizer::ESCAPABLE_IDENTIFIER.'/Au';
    private const string DIRECTION = '/:[dD][iI][rR]\([\x09-\x0d ]*+('.Tokenizer::ESCAPABLE_IDENTIFIER.')[\x09-\x0d ]*+\)/Au';

    private int $offset = 0;
    private int $nextPrefix = 0;
    private array $prefixes = [];
    private bool $needsTotals = false;
    private array $filters = [];
    private array $relations = [];
    private array $languages = [];
    private array $directions = [];
    private ?string $pseudoElement = null;

    public function __construct(
        private readonly string $source,
        private readonly array $strings,
        private readonly bool $insideHas = false,
        private readonly bool $strict = false,
    ) {}

    public function entries(bool $nested = false): iterable
    {
        $start = $this->offset;
        $closing = [];
        while ($this->offset < strlen($this->source)) {
            $this->offset += strcspn($this->source, '()[],\\', $this->offset);
            if (!isset($this->source[$this->offset])) {
                break;
            }
            $token = $this->source[$this->offset++];
            if ($token === '\\') {
                if (!isset($this->source[$this->offset])) {
                    throw Selector::unsupported($this->source, $this->strings);
                }
                ++$this->offset;
            } elseif ($token === '(' || $token === '[') {
                $closing[] = $token === '(' ? ')' : ']';
            } elseif ($closing === [] && ($token === ',' || ($nested && $token === ')'))) {
                yield trim(substr($this->source, $start, $this->offset - $start - 1));
                if ($token === ')') {
                    return;
                }
                $start = $this->offset;
            } elseif ($token !== ',' && array_pop($closing) !== $token) {
                throw Selector::unsupported($this->source, $this->strings);
            }
        }
        if ($nested || $closing !== []) {
            throw Selector::unsupported($this->source, $this->strings);
        }
        yield trim(substr($this->source, $start));
    }

    public function parse(): Selector
    {
        $specificity = [0, 0, 0, 0];
        try {
            $subject = $this->chain($specificity, 0);
        } catch (OverflowException) {
            throw Selector::unsupported($this->source, $this->strings);
        }
        if ($this->offset !== strlen($this->source)) {
            throw Selector::unsupported($this->source, $this->strings);
        }

        return $this->selector($subject, $specificity);
    }

    private function selector(CompoundSelector $subject, array $specificity): Selector
    {
        return new Selector($subject, $this->prefixes, $this->needsTotals, $specificity,
            $this->filters, $this->relations, $this->languages, $this->pseudoElement, $this->directions);
    }

    private function chain(array &$specificity, int $depth): CompoundSelector
    {
        // Prefix 0 is a valid starting point for every branch at every element.
        // Nested branches share one tree walk. Reusing a combinator ID
        // can mix partial matches from different branches.
        $prefix = 0;
        while (true) {
            $compound = $this->compound($prefix, $specificity, $depth);
            $combinator = $this->combinator();
            if ($combinator === null) {
                return $compound;
            }
            $this->prefixes[$prefix][++$this->nextPrefix] = [$compound, $combinator];
            $prefix = $this->nextPrefix;
        }
    }

    private function relative(array &$specificity, int $depth): RelativeSelector
    {
        $steps = [];
        $combinator = $this->combinator(leading: true);
        if ($combinator === null) {
            throw Selector::unsupported($this->source, $this->strings);
        }
        do {
            $parser = new self($this->source, $this->strings, insideHas: true, strict: $this->strict);
            $parser->offset = $this->offset;
            $rank = [0, 0, 0, 0];
            $subject = $parser->compound(0, $rank, $depth);
            $this->offset = $parser->offset;
            self::addSpecificity($specificity, $rank);
            $steps[] = [$combinator, $parser->selector($subject, $rank)];
            $combinator = $this->combinator();
        } while ($combinator !== null);

        return new RelativeSelector($steps);
    }

    private function combinator(bool $leading = false): ?string
    {
        $start = $this->offset;
        $this->skipWhitespace();
        $next = $this->source[$this->offset] ?? '';
        if ($next === '' || $next === ',' || $next === ')') {
            return null;
        }
        if ($next === '>' || $next === '+' || $next === '~') {
            ++$this->offset;
            $this->skipWhitespace();

            return $next;
        }
        if ($leading || strspn($this->source, "\v", $start) < $this->offset - $start) {
            return ' ';
        }

        throw Selector::unsupported($this->source, $this->strings);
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
        // A space before `|p` starts a descendant selector. A space after the bar is invalid.
        $withoutNamespace = false;
        if (preg_match(self::TYPE, $selector, $type, 0, $this->offset)) {
            $withoutNamespace = $type[0][0] === '|';
            if ($type[1] !== '*') {
                $tag = Tokenizer::identifierValue($type[1], $this->strings);
                ++$specificity[3];
            }
            $this->offset += strlen($type[0]);
        }

        $required = [$prefix];
        $qualifiers = '';
        $positions = [];
        $attributes = [];
        $conditions = [];
        $allowedTags = null;
        $empty = false;
        while ($this->offset < strlen($selector)) {
            if (preg_match(self::PSEUDO_ELEMENT, $selector, $token, 0, $this->offset)) {
                $this->offset += strlen($token[0]);
                if ($depth !== 0 || $this->offset !== strlen($selector)) {
                    throw Selector::unsupported($selector, $this->strings);
                }
                $this->pseudoElement = strtolower($token[1]);
                $specificity[3] += str_contains($this->pseudoElement, '::') ? 2 : 1;
                break;
            }
            if ($selector[$this->offset] === '[') {
                $attributes[] = AttributeSelector::read($selector, $this->offset, $this->strings);
                ++$specificity[2];
                continue;
            }
            if (preg_match('/:(is|where|not|has)\(/Ai', $selector, $token, 0, $this->offset)) {
                $this->offset += strlen($token[0]);
                $name = strtolower($token[1]);
                [$options, $maximum] = $this->arguments($depth + 1, $name);
                if ($name === 'has') {
                    $this->relations[++$this->nextPrefix] = $options;
                    $required[] = $this->nextPrefix;
                } else {
                    $conditions[] = [$name === 'not', $options];
                }
                if ($name !== 'where') {
                    self::addSpecificity($specificity, $maximum);
                }
                continue;
            }
            if (preg_match(self::CLASS_OR_ID, $selector, $token, 0, $this->offset)) {
                // Some PHP 8.5 DOM builds reject valid non-ASCII selectors such as `.é`, so Galley matches
                // non-ASCII names directly.
                if (preg_match('/[\x1e\x80-\xff]/', $token[0])) {
                    $attributes[] = AttributeSelector::qualifier(Tokenizer::identifierValue($token[0], $this->strings));
                } else {
                    $qualifiers .= $token[0];
                }
                ++$specificity[$token[0][0] === '#' ? 1 : 2];
            } elseif (preg_match('/:(?:root|scope)/Ai', $selector, $token, 0, $this->offset)) {
                // A document stylesheet has no separate scoping root.
                $qualifiers .= ':root';
                ++$specificity[2];
            } elseif (preg_match('/:empty/Ai', $selector, $token, 0, $this->offset)) {
                $empty = true;
                ++$specificity[2];
            } elseif (preg_match(self::DIRECTION, $selector, $token, 0, $this->offset)) {
                $direction = Tokenizer::identifierValue($token[1], $this->strings);
                $this->directions[strtolower($direction)][++$this->nextPrefix] = true;
                $required[] = $this->nextPrefix;
                ++$specificity[2];
            } elseif (preg_match('/:lang\(([^()]*)\)/Ai', $selector, $token, 0, $this->offset)) {
                $this->languages[++$this->nextPrefix] = LanguageSelector::parse($token[1], $this->strings)
                    ?? throw Selector::unsupported($selector, $this->strings);
                $required[] = $this->nextPrefix;
                ++$specificity[2];
            } elseif (preg_match('/:(?:hover|active|focus(?:-visible|-within)?|target|visited)(?![a-z0-9_-])/Ai', $selector, $token, 0, $this->offset)) {
                // Galley has no user interaction, browsing history, or document URL fragment.
                $allowedTags = [];
                ++$specificity[2];
            } elseif (preg_match('/:open(?![a-z0-9_-])/Ai', $selector, $token, 0, $this->offset)) {
                $tags = ['details' => true];
                $allowedTags = $allowedTags === null ? $tags : array_intersect_key($allowedTags, $tags);
                $attributes[] = AttributeSelector::presence('open');
                ++$specificity[2];
            } elseif (preg_match('/:(any-link|link|local-link)/Ai', $selector, $token, 0, $this->offset)) {
                $name = strtolower($token[1]);
                $tags = ['a' => true, 'area' => true];
                $allowedTags = $allowedTags === null ? $tags : array_intersect_key($allowedTags, $tags);
                $attributes[] = $name === 'local-link' ? new LocalLink() : AttributeSelector::presence('href');
                ++$specificity[2];
            } elseif (preg_match('/:heading(?:\(([^()]*)\))?/Ai', $selector, $token, 0, $this->offset)) {
                $tags = $this->headingTags($token[1] ?? null);
                $allowedTags = $allowedTags === null ? $tags : array_intersect_key($allowedTags, $tags);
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
                $formula = AnPlusB::parse($token[2], $this->strings)
                    ?? throw Selector::unsupported($selector, $this->strings);
                ++$specificity[2];
                if (isset($token[3])) {
                    if (strcasecmp(Tokenizer::identifierValue($token[3], $this->strings), 'of') !== 0) {
                        throw Selector::unsupported($selector, $this->strings);
                    }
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

        return new CompoundSelector($required, $tag, $qualifiers, $positions, $attributes, $conditions,
            $allowedTags, $empty, $withoutNamespace);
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
        $parser = new self($this->source, $this->strings, $this->insideHas, $this->strict);
        $parser->offset = $this->offset;
        [$options, $maximum] = $parser->arguments($depth);
        $this->offset = $parser->offset;
        self::addSpecificity($specificity, $maximum);

        $subject = count($options) === 1 ? $options[0] : new CompoundSelector([0], '', '', conditions: [[false, $options]]);
        $reverse = $axis === 'last-child';
        $this->needsTotals = $this->needsTotals || $reverse;
        $this->filters[++$this->nextPrefix] = [$parser->selector($subject, $maximum), $reverse];

        return $this->nextPrefix;
    }

    private static function addSpecificity(array &$specificity, array $rank): void
    {
        foreach ($rank as $index => $value) {
            $specificity[$index] += $value;
        }
    }

    private function forgivingArguments(int $depth): array
    {
        $options = [];
        $maximum = [0, 0, 0, 0];
        foreach ($this->entries(nested: true) as $entry) {
            if ($entry === '') {
                continue;
            }
            // Parse each alternative independently so a failed alternative cannot leak partial matches or
            // specificity into the result.
            $parser = new self($entry, $this->strings, $this->insideHas);
            $parser->nextPrefix = $this->nextPrefix;
            $rank = [0, 0, 0, 0];
            try {
                $subject = $parser->chain($rank, $depth);
            } catch (InvalidArgumentException) {
                continue;
            }
            if ($parser->offset !== strlen($entry)) {
                continue;
            }
            $options[] = $subject;
            $maximum = max($maximum, $rank);
            $this->nextPrefix = $parser->nextPrefix;
            $this->needsTotals = $this->needsTotals || $parser->needsTotals;
            $this->filters += $parser->filters;
            $this->relations += $parser->relations;
            $this->languages += $parser->languages;
            foreach ($parser->directions as $direction => $ids) {
                $this->directions[$direction] ??= [];
                $this->directions[$direction] += $ids;
            }
            foreach ($parser->prefixes as $prefix => $steps) {
                $this->prefixes[$prefix] ??= [];
                $this->prefixes[$prefix] += $steps;
            }
        }

        return [$options, $maximum];
    }

    private function arguments(int $depth, string $name = 'of'): array
    {
        // Apply the nesting limit before skipping an alternative. Skipped input must not bypass the guard that
        // prevents stack exhaustion.
        if ($depth > self::MAX_NESTING) {
            throw new OverflowException();
        }
        if (!$this->strict && ($name === 'is' || $name === 'where')) {
            return $this->forgivingArguments($depth);
        }
        $relative = $name === 'has';
        if ($relative && $this->insideHas) {
            throw Selector::unsupported($this->source, $this->strings);
        }
        // Skipping an unsupported entry in `:not()` can include elements meant to be excluded.
        $options = [];
        $maximum = [0, 0, 0, 0];
        while (true) {
            $this->skipWhitespace();
            $rank = [0, 0, 0, 0];
            $options[] = $relative ? $this->relative($rank, $depth) : $this->chain($rank, $depth);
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
