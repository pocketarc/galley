# Galley

`pocketarc/galley` is an experimental HTML-to-PDF engine written in PHP. It renders PDFs in the PHP process without a browser or external binaries.

Galley wraps printable ASCII text in Courier on US Letter pages by default. You can use plain text or mark it up with `<p>`, `<div>`, `<span>` and `<br>`. Set the paper size and margins with `@page` in a `<style>` element. Galley supports CSS for text wrapping, spacing and page breaks, as well as solid borders and background colors on `p` and `div` elements. Apply them in `<style>` or in a block's `style` attribute.

Galley uses one PDF tag per paragraph, even when the paragraph spans several pages. To set the PDF's document language, use the `lang` attribute on the root element, for example `<html lang="en-GB">`.

Galley uses the text of the HTML `<title>` element as the PDF document title and sets a viewer preference to show it in place of the file name. Install the PHP `mbstring` extension if your titles contain non-ASCII characters.

Galley rejects unsupported elements, attributes and styles before rendering. It doesn't load external resources.

## Try it locally

Use PHP 8.4 or later with `ext-dom`. Run `composer install` from the project root. Then run this example:

```php
<?php

use PocketArc\Galley\Pdf;

require 'vendor/autoload.php';

Pdf::html('<p>First page</p><p style="break-before: page">Second page</p>')
    ->save('example.pdf');
```

## Checks

| Command | Runs |
| --- | --- |
| `composer test` | PHPUnit |
| `composer analyse` | PHPStan |
| `composer proof` | Visual tests |
| `composer check` | All three checks |

For the visual tests, install Poppler and make sure `pdftoppm` is on your `PATH`.

Proof compares each page with the corresponding reference page at 96 dpi. By default, Proof uses 5-by-3-inch pages with half-inch margins. Use `@page` in a fixture to change the page size or margins.

Save local tests in `proof/fixtures/`. Use filenames that end in `-print.html`. Link each test to exactly one local HTML reference file. Use `<link rel="match" href="...">` if the output must match the reference or `<link rel="mismatch" href="...">` if it must differ.

Proof also runs all five [basic-pagination tests](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page) from Web Platform Tests (WPT) without modification. The tests and their [upstream license](proof/wpt/LICENSE.md) are in `proof/wpt/`. Proof's WPT results apply only to these five tests.

## Documentation

[Build the documentation site locally](docs/README.md). You can generate PDFs with Galley without installing Node.js.
