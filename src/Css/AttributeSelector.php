<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;
use Dom\HTMLDocument;
use LogicException;

final readonly class AttributeSelector
{
    // Some HTML attribute values are ASCII case-insensitive by default.
    // https://html.spec.whatwg.org/multipage/semantics-other.html#case-sensitivity-of-selectors
    private const array INSENSITIVE = [
        'accept', 'accept-charset', 'align', 'alink', 'axis', 'bgcolor', 'charset', 'checked', 'clear',
        'codetype', 'color', 'compact', 'declare', 'defer', 'dir', 'direction', 'disabled', 'enctype',
        'face', 'frame', 'hreflang', 'http-equiv', 'lang', 'language', 'link', 'media', 'method', 'multiple',
        'nohref', 'noresize', 'noshade', 'nowrap', 'readonly', 'rel', 'rev', 'rules', 'scope', 'scrolling',
        'selected', 'shape', 'target', 'text', 'type', 'valign', 'valuetype', 'vlink',
    ];

    private const string PATTERN = '/\[[\x09-\x0d ]*+(?:(?:\*\x0b*+)?\|\x0b*+)?'
        .'(?<name>'.Tokenizer::ESCAPABLE_IDENTIFIER.')[\x09-\x0d ]*+'
        .'(?:(?<operator>[~|^$*]\x0b*+=|=)[\x09-\x0d ]*+'
        .'(?:\x1f(?<string>[0-9]++)\x1f|(?<identifier>'.Tokenizer::ESCAPABLE_IDENTIFIER.'))'
        .'[\x09-\x0d ]*+(?<flag>'.Tokenizer::ESCAPABLE_IDENTIFIER.')?[\x09-\x0d ]*+)?\]/Au';

    private function __construct(
        private string $name,
        private ?string $operator,
        private string $value,
        private bool $insensitive,
        private bool $foldInQuirksMode = false,
    ) {}

    public static function qualifier(string $token): self
    {
        $id = $token[0] === '#';

        return new self($id ? 'id' : 'class', $id ? '=' : '~=', substr($token, 1), false, foldInQuirksMode: true);
    }

    public static function presence(string $name): self
    {
        return new self($name, null, '', false);
    }

    public static function read(string $selector, int &$offset, array $strings): self
    {
        if (!preg_match(self::PATTERN, $selector, $parts, PREG_UNMATCHED_AS_NULL, $offset)) {
            throw Selector::unsupported($selector, $strings);
        }
        $offset += strlen($parts[0]);
        $name = strtolower(Tokenizer::identifierValue($parts['name'], $strings));
        if ($parts['operator'] === null) {
            return self::presence($name);
        }

        $operator = str_replace("\v", '', $parts['operator']);
        $value = $parts['identifier'] === null ? $strings[$parts['string']]
            : Tokenizer::identifierValue($parts['identifier'], $strings);
        $insensitive = match (strtolower(Tokenizer::identifierValue($parts['flag'] ?? '', $strings))) {
            'i' => true,
            's' => false,
            '' => in_array($name, self::INSENSITIVE, true),
            default => throw Selector::unsupported($selector, $strings),
        };

        return new self($name, $operator, $insensitive ? strtolower($value) : $value, $insensitive);
    }

    public function matches(Element $element): bool
    {
        $actual = $element->getAttribute($this->name);
        if ($actual === null || $this->operator === null) {
            return $actual !== null;
        }
        $value = $this->value;
        if ($this->insensitive) {
            $actual = strtolower($actual);
        } elseif ($this->foldInQuirksMode && $element->ownerDocument instanceof HTMLDocument
            && $element->ownerDocument->doctype === null) {
            $actual = strtolower($actual);
            $value = strtolower($value);
        }

        return match ($this->operator) {
            '=' => $actual === $value,
            '~=' => $value !== '' && strpbrk($value, " \t\n\f\r") === false
                && str_contains(' '.strtr($actual, "\t\n\f\r", '    ').' ', ' '.$value.' '),
            '|=' => $actual === $value || str_starts_with($actual, $value.'-'),
            '^=' => $value !== '' && str_starts_with($actual, $value),
            '$=' => $value !== '' && str_ends_with($actual, $value),
            '*=' => $value !== '' && str_contains($actual, $value),
            default => throw new LogicException('Unknown CSS attribute operator.'),
        };
    }
}
