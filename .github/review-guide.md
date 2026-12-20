# Galley

Galley renders HTML to PDF in PHP 8.4 or later with `ext-dom`. The renderer must run on shared hosting without a browser, shell commands or network access. Only Proof, the visual test runner, uses Poppler.

Check that Galley reports an error for unsupported input. Check for missing or duplicated text at page breaks. Make sure you can open and read the PDF.

Proof compares each page of a test fixture with the corresponding page of a reference PDF. Galley renders both PDFs. If Galley makes the same mistake in both, the test can pass. Look for independent checks of the layout and PDF structure.
