<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use PocketArc\Galley\PdfWriter;

final readonly class ExternalLink
{
    private function __construct(public string $url, public string $label) {}

    public static function forAnchor(Element $anchor, LinkNames $names): ?self
    {
        // Keep the URL intact because a PDF reader may interpret a repaired address differently.
        $url = $anchor->getAttribute('href') ?? '';
        if (strlen($url) > PdfWriter::MAX_STRING_BYTES
            || !preg_match('~\Ahttps?://(\[[a-f0-9:.]++\]|[a-z0-9.-]++)(?::([0-9]++))?(?=[/?#]|\z)~i', $url, $parts)
            || (isset($parts[2]) && $parts[2] > 65535) || !self::host($parts[1])) {
            return null;
        }
        $tail = substr($url, strlen($parts[0]));
        if (substr_count($tail, '#') > 1
            || preg_match('~[^a-z0-9._\x7e!$&\'()*+,;=:@/?#%-]|%(?![0-9a-f]{2})~i', $tail) !== 0) {
            return null;
        }

        return new self($url, $names->forAnchor($anchor));
    }

    private static function host(string $host): bool
    {
        if ($host[0] === '[') {
            $address = substr($host, 1, -1);

            return str_contains($address, ':') && inet_pton($address) !== false
                && (!str_contains($address, '.') || !preg_match('/[:.]0[0-9]++(?:\.|\z)/', $address));
        }
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }
        if (strlen($host) > 253) {
            return false;
        }
        // Reject abbreviated and nondecimal IPv4 addresses because readers can interpret them differently.
        if (preg_match('/(?:\A|\.)(?:[0-9]++|0x[0-9a-f]*+)\z/i', $host)) {
            return preg_match('/\A(?:0|[1-9][0-9]{0,2})(?:\.(?:0|[1-9][0-9]{0,2})){3}\z/', $host) === 1
                && inet_pton($host) !== false;
        }
        foreach (explode('.', $host) as $label) {
            if (!preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i', $label)) {
                return false;
            }
        }

        return true;
    }
}
