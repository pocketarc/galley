# Galley

`pocketarc/galley` is an experimental HTML-to-PDF engine written in PHP. It renders PDFs in the PHP process without a browser or external binaries.

The first version wraps printable ASCII text in Courier on US Letter pages. It supports plain text, `<p>`, `<div>`, `<span>` and `<br>`. You can apply `break-before: page` as an inline style on `<p>` and `<div>`.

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

Proof reads local files that match `proof/fixtures/*-print.html`. Link each fixture to one local HTML reference with `<link rel="match" href="...">` or `<link rel="mismatch" href="...">`.

Proof compares the page counts and the images of each page at 96 dpi. It uses 5 by 3 inch pages with half-inch margins.

We wrote these tests for Galley. The results are not an upstream Web Platform Tests (WPT) score.

## Documentation

[Build the documentation site locally](docs/README.md). You can generate PDFs with Galley without installing Node.js.
