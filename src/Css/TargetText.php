<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;

final readonly class TargetText
{
    private const string PATTERN = <<<'REGEX'
        ~target-text\(\s*
            (?:
                attr\(\s*\|?(?<attribute>(?:--|-?[a-z_])[a-z0-9_-]*+)(?:\s+url)?\s*\)
                | \x1f(?<string>\d++)\x1f
                | url\(\s*(?:\x1f(?<quoted>\d++)\x1f|(?<url>[^"'\s()\\\x00-\x1f\x7f]++))\s*\)
            )
            \s*(?:,\s*content\s*)?\)\s*~Aix
        REGEX;

    private function __construct(private ?string $attribute, private string $url) {}

    public static function read(string $value, int &$offset, array $strings): ?self
    {
        if (!preg_match(self::PATTERN, $value, $token, PREG_UNMATCHED_AS_NULL, $offset)) {
            return null;
        }
        $index = $token['string'] ?? $token['quoted'];
        if ($index !== null && !isset($strings[$index])) {
            return null;
        }
        $offset += strlen($token[0]);

        return new self($token['attribute'] === null ? null : strtolower($token['attribute']),
            $index === null ? $token['url'] ?? '' : $strings[$index]);
    }

    public function resolve(Element $source, Stylesheet $styles): string
    {
        $url = $this->attribute === null ? $this->url : $source->getAttribute($this->attribute) ?? '';
        $url = str_replace(["\t", "\r", "\n"], '', trim($url, "\x00..\x20"));
        if (!str_starts_with($url, '#') || $url === '#') {
            return '';
        }

        // Match the literal fragment before decoding the ID.
        $id = preg_replace_callback('/[\x00-\x20"\x3c\x3e\x60\x7f-\xff]/',
            static fn (array $match) => rawurlencode($match[0]), substr($url, 1));
        $document = $source->ownerDocument;
        $target = $document->getElementById($id);
        if ($target === null && str_contains($id, '%')) {
            $id = rawurldecode($id);
            $target = $document->getElementById($id);
        }

        return $target !== null && $target->id === $id ? $styles->targetText($target) : '';
    }
}
