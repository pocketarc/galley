<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class Containment
{
    private function __construct(
        public bool $layout,
        public bool $style,
        public bool $paint,
    ) {}

    public static function content(): self
    {
        static $content = new self(true, true, true);

        return $content;
    }

    public static function parse(string $value): ?self
    {
        if ($value === 'content') {
            return self::content();
        }

        $types = [];
        foreach (preg_split('/\s+/', $value, 4) as $type) {
            if (isset($types[$type]) || !in_array($type, ['layout', 'style', 'paint'], true)) {
                return null;
            }
            $types[$type] = true;
        }

        return new self(isset($types['layout']), isset($types['style']), isset($types['paint']));
    }
}
