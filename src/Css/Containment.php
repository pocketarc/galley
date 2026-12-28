<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class Containment
{
    private function __construct(
        public bool $layout,
        public bool $style,
        public bool $paint,
        public bool $inlineSize,
    ) {}

    public static function content(bool $inlineSize = false): self
    {
        static $content = new self(true, true, true, false);
        static $withInlineSize = new self(true, true, true, true);

        return $inlineSize ? $withInlineSize : $content;
    }

    public static function parse(string $value): ?self
    {
        if ($value === 'content') {
            return self::content();
        }

        $types = [];
        foreach (preg_split('/\s+/', $value, 5) as $type) {
            if (isset($types[$type]) || !in_array($type, ['inline-size', 'layout', 'style', 'paint'], true)) {
                return null;
            }
            $types[$type] = true;
        }

        return new self(isset($types['layout']), isset($types['style']), isset($types['paint']), isset($types['inline-size']));
    }
}
