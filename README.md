# Galley

`pocketarc/galley` is an experimental HTML-to-PDF engine written in PHP. It renders PDFs in the PHP process without a browser or external binaries.

You can pass UTF-8 HTML to `Pdf::html()` with or without a leading byte order mark. You can omit the `type` attribute on `<style>`, set it to `text/css` or leave it empty.

Galley prints on US Letter pages in Courier by default. It supports printable ASCII, nonbreaking spaces, the currency signs €, £, ¥, ¢, and ¤, and common punctuation. You can use plain text or mark it up with `<p>`, `<div>`, `<span>` and `<br>`. For proportional text, pass `font: Font::Helvetica` (sans-serif) or `font: Font::TimesRoman` (serif) to `Pdf::html()`.

In HTML, `café`, `caf&eacute;` and `cafe&#x301;` are rendered as `café`. Readers can copy `café` from each form. Galley combines a letter and an accent when the resulting letter is present in its built-in fonts. Place the letter and its accent in one text node. With `text-transform: uppercase`, Galley prints the word as `CAFÉ`. Readers can copy `café` from the result.

Galley prints `Straße`, `25 µm` and `ƒ` with all twelve built-in fonts. With `text-transform: uppercase`, the rendered text is `STRASSE`, while copied text remains `Straße`. Galley cannot print uppercase `µ` or `ƒ` with its built-in fonts. Case changes that require uppercase `µ` or `ƒ` are unsupported.

Use `20 °C`, `12 × 8 cm`, `½` or `©` directly in page text. HTML character references such as `&times;` and CSS escapes such as `\D7` render the same multiplication sign as a literal `×`.

For `€25`, use `€25` or `&euro;25` in HTML. In CSS, use `content: "€25"` or `content: "\20AC 25"`. The space ends the escape and does not appear in the price. Each sign is as wide as one digit in each of the twelve built-in fonts.

Set `font-family` on the root element, `body` or any block inside `body`. In this example, Galley prints `h1` headings in Helvetica, stock codes in Courier and the rest of the text in Times-Roman.

```css
:root { font-family: serif }
h1 { font-family: sans-serif }
.code { font-family: monospace }
```

List the families in order of preference. Include at least one supported family. Galley uses the first available family in the list.

| Generic family | PDF font |
| --- | --- |
| `monospace` | Courier |
| `serif` | Times-Roman |
| `sans-serif` | Helvetica |

For `font-family: "明朝", serif`, Galley skips the unavailable `明朝` family and uses Times-Roman.

Use `Times\ Roman` for Times-Roman. In `Missing\,Serif, Courier`, the first comma is part of `Missing,Serif`. The fallback font is Courier.

Each block inherits its parent's font unless you set `font-family` on the block. By default, Galley uses the root element's font for page numbers. For layout, the root element's `font-family` takes precedence over the font you pass to `Pdf::html()`. Galley still uses the font you pass to `Pdf::html()` to evaluate media queries and calculate the root element's `font-size`.

Use `h1 { font-weight: bold }` to print level 1 headings in bold. Courier, Times-Roman and Helvetica each have regular and bold faces. Galley calculates line breaks using the glyph widths of the selected face. Nested blocks inherit the font weight unless you set a different weight. Use `font-weight: normal` to return to the regular face.

Use `font-weight: calc(400 + 100)` for the regular face or `font-weight: calc(500 + 1 / 3)` for the bold face. The final result is limited to the range from 1 to 1000. The calculated weight for a child with `lighter` or `bolder` is based on the parent's calculated weight.

To make bold text the default for the document, pass `font: Font::CourierBold`, `font: Font::TimesBold` or `font: Font::HelveticaBold` to `Pdf::html()`.

Set `font-style: italic` or `font-style: oblique` on a heading or any other block. With either value, Galley uses Times Italic, Courier Oblique or Helvetica Oblique, depending on the font family. For bold italics, add `font-weight: bold`. To return to upright text without changing the weight, set `font-style: normal`.

For `font-style: oblique 10deg`, Galley selects the family's built-in italic or oblique face. The selected face retains its built-in slant. Zero and negative angles use the upright face because standard PDF fonts have no backslanted face. The `font` shorthand also accepts `font: oblique calc(20deg / 2) bold 16px Times`.

| Inline elements | Default formatting |
|---|---|
| `<strong>`, `<b>` | Heavier font weight |
| `<em>`, `<i>`, `<cite>`, `<dfn>`, `<var>` | Italic |
| `<code>`, `<kbd>`, `<samp>` | Monospace |
| `<a>` | Anchors with `href` print in blue with a solid underline. |
| `<abbr>` | Dotted underline with a `title` attribute. |
| `<u>`, `<ins>` | Underline |
| `<s>`, `<del>` | Strikethrough |
| `<q>` | Straight quotation marks |
| `<mark>` | Black text on a yellow background |
| `<small>` | Smaller text |
| `<sub>` | Smaller text below the baseline |
| `<sup>` | Smaller text above the baseline |

To print curly quotation marks around `<q>` text, set `body { quotes: "“" "”" "‘" "’" }`. Galley also accepts « », ‹ ›, ‚ „, en and em dashes, bullets, and ellipses. With `text-transform: capitalize`, Galley treats the curly apostrophe in `today’s` as part of the word and produces `Today’s`.

Wrap an inline quotation in `<q>`. In every language, Galley uses straight double quotes for the outermost quotation and straight single quotes for all nested quotations. To print `[one (two)]` for `<q>one <q>two</q></q>`, set `body { quotes: "[" "]" "(" ")" }`. Use `quotes: none` to hide the quotation marks. You can use the optional `cite` attribute in CSS selectors and `attr()`.

Define `--outer: "[" "]"` and `--inner: "(" ")"` on the parent. Set `quotes: var(--outer) var(--inner)` on each paragraph. Override `--inner` with `"«" "»"` in one paragraph. For `<q>one <q>two</q></q>`, the result is `[one «two»]`.

You can nest inline elements to combine styles.

```html
<p>Press <kbd>Enter</kbd> to <strong>confirm <em>all</em> orders</strong>.</p>
```

By default, Galley prints `Enter` in Courier and `confirm all orders` in bold. The word `all` is both bold and italic.

You can set `font-family`, `font-weight`, `font-style`, `font-size` and `line-height` on any of these elements or on `<span>`. You can also use the `font` shorthand.

In `<p>Fare <strong style="font-size: 150%">$18</strong> per trip</p>`, Galley prints `$18` in a larger bold font. The price shares a baseline with the surrounding text.

Galley calculates the space above and below the baseline separately to fit every element on the line. The block's `line-height` sets the minimum line height, even if all the inline text is smaller.

To determine where to wrap a line, Galley measures each character in its own font. Galley groups the entire paragraph under one paragraph tag in the PDF.

Wrap a word or phrase in `<mark>` to highlight it. In `<p>Board at <mark>Gate 4</mark>.</p>`, Galley highlights only `Gate 4`.

To change the default colors, use `mark { color: navy; background: #fce98c }`. You can set `background` or `background-color` on any inline text element. If the text wraps, Galley highlights each part separately.

Use `mark { background: rgb(0 0 0 / 40%) }` for a black highlight at 40% opacity. On white, the highlight is gray. On yellow, it is dark yellow. Text remains opaque.

Use `background-color: transparent` or `background: none` to clear an element's background. The background behind the element stays visible.

Use `background: inherit` to inherit the parent's background color and clipping area. Use `background-color: inherit` or `background-clip: inherit` to inherit one property. The child element resolves inherited `currentColor` against its own text color.

To remove the default highlight from `<mark>` and use the parent element's text color, set `mark { background: transparent; color: inherit }`.

Use `<small>` for fine print. In `H<sub>2</sub>O`, the 2 is a subscript. In `m<sup>2</sup>`, the 2 is a superscript. All three elements use `font-size: smaller` by default.

To align a subscript or superscript with its parent's baseline, set `vertical-align: baseline`. To raise inline text, set `vertical-align` to a positive length. To lower it, use a negative length.

With `line-height: 32px`, `vertical-align: calc(25% - 2px)` shifts text up by 6 pixels. A child with `vertical-align: inherit` shifts up another 6 pixels even when its line height differs.

Set `--rise: 25%` on a paragraph and `vertical-align: var(--rise)` on a span. With a 16-pixel line height on the span, the 25% shift is 4 pixels. In a page margin box, the label is at the top when `--edge` is missing and `vertical-align: var(--edge, top)` is used. Use `z-index: var(--level, 0)` to control which box appears in front.

Use `vertical-align: text-top` to align the top edges of text at different font sizes. In a 32-pixel paragraph, 16-pixel text is raised by 12 pixels. Add `baseline-shift: 2px` to raise it by another 2 pixels. You can also write `vertical-align: text-top 2px`.

Use `vertical-align: top`, `center` or `bottom` to position a span within its line. A wrapped span is positioned separately on each line. Its position can differ between lines when a neighboring span is taller.

To print a link destination after its text, use `a:link::after { content: " (" attr(href) ")" }`. For `<a href="/guide">Guide</a>`, the printed text is `Guide (/guide)`. Every hyperlink matches `:link`, and none matches `:visited`. Galley does not fetch link destinations. Links print as text by default. Pass `internalLinks: true` to `Pdf::html()` to create a link from `<a href="#fees">Fees</a>` to `<h2 id="fees">Fees</h2>` in the PDF output. You can also use `<a name="fees">` as a target. With only internal links enabled, external URLs and links to hidden or missing targets remain inactive.

Pass `externalLinks: true` to `Pdf::html()` to make web links such as `<a href="https://example.org/guide">Guide</a>` clickable. Galley accepts absolute HTTP and HTTPS URLs and never fetches these addresses. A PDF reader may follow them. Enable this option only for destinations you trust. The generated PDF contains the full address, including any query string. You can enable `internalLinks` and `externalLinks` separately or together.

With internal links enabled, add `<a href="#">Back to top</a>` to your HTML. In the rendered PDF, click <a href="#">Back to top</a> to reach the first sheet. The fallback also applies to the `#top` fragment when no ID or named anchor matches. An empty `href=""` does not activate the fallback.

Add an `aria-label` to give a clickable link a more descriptive name for screen reader users. For example, use `<a href="#fees" aria-label="Details about fees">Details</a>`. The visible text in the PDF remains `Details`. Start the label with the visible link text.

Use `aria-labelledby` to name a clickable link with text from the document. Use `<a id="more" href="#fees" aria-labelledby="more fees">Read more</a>` and `<h2 id="fees">About fees</h2>`. The link prints as `Read more` and its accessible name is `Read more About fees`. The IDs are processed in the order you list them. The PDF includes text from a hidden element when you reference it directly.

To link to a section from outside the PDF, use `Pdf::html($html, namedDestinations: ['fees'])` with `<h2 id="fees">Fees</h2>`. In viewers that support named destinations, `guide.pdf#nameddest=fees` opens at that heading even if it moves to a different page. Galley adds only the names you list to the PDF. You can use this option with or without `internalLinks`.

Galley parses `:hover`, `:active`, `:focus`, `:focus-visible`, `:focus-within` and `:target` selectors. Print output does not match any of these selectors. In print, `a:not(:hover)` matches every anchor. In print, a heading with `id="fees"` does not match `:target` merely because an internal link points to `#fees`.

Use `a:local-link` to select links with an empty `href` or a fragment such as `#fees`. Fragment-only links still match when the destination is missing. To print addresses for links outside the document, add `a:link:not(:local-link)::after { content: " (" attr(href) ")" }`.

To print a heading's text beside a link, use `a::after { content: " - " target-text(attr(href)) }`. With `<a href="#terms">See</a>` and `<h2 id="terms">Payment terms</h2>`, the rendered link text is `See - Payment terms`. Galley resolves IDs in the current document. Generated text and hidden descendants are excluded.

For the heading `<h2 id="東京">Tokyo</h2>`, use `nav::after { content: target-text("#東京") }` to print `Tokyo`. The page font can lack glyphs for `東京` because only the heading text is printed.

Use `target-text(attr(href), before)` to copy the `::before` text from the destination. If the rendered heading is `Part 2. Fees`, a link can reuse the `Part 2.` prefix without repeating the counter rules. Use `after` to copy the `::after` text.

To print a heading's initial beside a link, use `a::before { content: target-text(attr(href), first-letter) " / " }`. A link to `(A)ppendix` starts with `(A) / `. A generated prefix can provide the initial.

Use `a::before { content: target-counters(attr(href), Part, ".") " " }` to print the section number before the link text. If the destination has an outer `Part` counter of 2 and an inner `Part` counter of 3, the prefix is `2.3 `. Use `target-counter(attr(href), Part)` to print only `3`. Both functions read element counters.

To print a page number after each table-of-contents entry, use `nav a::after { content: " ... " target-counter(attr(href), page) }`. For `<a href="#terms">Terms</a>`, the page number is the page on which the element with `id="terms"` starts. Use `target-counter(attr(href), page, lower-roman)` to print Roman numerals.

To align page numbers at the right edge of a contents page, use `nav a::after { content: leader(dotted) target-counter(attr(href), page) }`. Each entry needs its own line. Use `leader(solid)` for underscores and `leader(space)` for a blank gap. Use `leader(".-")` to repeat a pattern.

In older documents, a link to `#fees` can point to `<a name="fees">Fees</a>`. Galley checks for an element with `id="fees"` first. If no element has that ID, it uses the first anchor with `name="fees"`. Use `id` in new documents.

With `<abbr title="Estimated time of arrival">ETA</abbr>`, Galley prints only ETA with a dotted underline. To remove the underline, omit `title` or use `abbr { text-decoration: none }`.

Galley prints `9 am` for `<time datetime="09:00">9 am</time>` and `$18` for `<data value="18">$18</data>`. You can use `datetime` and `value` in CSS selectors. To print `9 am` in navy, use `time[datetime="09:00"] { color: navy }`.

To show a price change, use `<p>Price <del>$24</del> <ins>$18</ins></p>`. Galley strikes through the old price and underlines the new one.

On `<ins>` and `<del>`, use `datetime` to style edits by date and `cite` to style them by source. Galley omits both attribute values from the printed text.

To draw a solid navy underline under a heading, use `h2 { text-decoration: underline navy }`. The underline stays navy even if you change the color of a word in the heading.

Use `u { text-underline-position: under }` to place the underline below letters such as g and y. The underline position is based on the lowest text on each line, including subscripts. Add `text-underline-offset: 2px` to increase clearance by two pixels. With `from-font`, the offset starts at the font's preferred underline position.

To double-underline a total, use `.total { text-decoration: underline double 1px navy }`. Galley draws two navy lines with a one-pixel gap between them. Each line is one pixel thick. Use `text-underline-offset` to move both lines together.

Use `text-decoration: underline dashed 2px` for a dashed underline. Each dash is six pixels long, with six pixels between dashes. Use `text-decoration: underline dotted 2px` for round dots two pixels in diameter.

Use `text-decoration: underline wavy 2px` to draw a wavy underline. The stroke is 2 pixels thick and the peaks are 12 pixels apart.

Use `text-decoration: underline 4px rgb(0 0 0 / 40%)` for a black underline with 40% opacity. The underline appears gray on white and dark yellow on yellow. The text color stays the same. You can use the same declaration in a page label.

Use `text-decoration: spelling-error` for a red wavy underline or `text-decoration: grammar-error` for a green one. Galley renders these marks only on text you select with CSS. It does not check spelling or grammar.

To remove the default underline from inserted text, use `ins { text-decoration: none }`. You can remove a decoration only on the element where it starts.

Use `ins { text-decoration-color: transparent }` to hide the underline on inserted text. Any underline from a parent element remains visible.

This CSS draws a navy underline 2 pixels thick and 4 pixels below the baseline.

```css
ins {
  text-decoration: underline 2px navy;
  text-underline-offset: 4px;
}
```

A child element inherits the `4px` offset regardless of its font size. To scale the offset with the font size, use a percentage. For example, `text-underline-offset: 20%` gives a `4px` offset at a font size of `20px`. A child with a font size of `30px` inherits `20%`, so its own underline sits `6px` below the baseline.

With `text-underline-offset: calc(10% + 0.1em)` on a 20-pixel parent, a child with a 30-pixel font has its own underline 5 pixels below the baseline. The percentage contributes 3 pixels based on the child's font size. The remaining 2 pixels come from the parent's fixed length.

Use the `font` shorthand to set several font properties in one declaration. If you omit the style, weight or line height, Galley resets each omitted property to `normal`.

For example, with `h1 { font: italic bold 24px/1.5 serif }`, Galley prints headings in 24-pixel Times Bold Italic with a 36-pixel line height.

Use `:root { --heading: bold 24px/1.5 "Times Roman" }` and `h2 { font: var(--heading); font-size: 20px }`. This produces bold text with a 1.5 line-height multiplier. At 20 pixels, consecutive lines are 30 pixels apart.

You can also use `font` in `@page` and its margin boxes.

Use `font: inherit` to restore the parent element's font settings after an earlier rule changed them.

```css
h2 { font: bold large sans-serif }
h2.note { font: inherit }
```

Headings with the `note` class inherit their parent's font family, size, style, weight and line height. In Galley, `font: unset` has the same effect because all five properties inherit by default.

Use `font: initial` to reset all five properties to their CSS initial values. To reset only the weight to `normal`, use `font-weight: initial`.

On the root element, `inherit` and `unset` both use each property's initial value.

In Galley, `small` sets the font size to `13px`, `medium` to `16px` and `large` to `18px`. These sizes stay the same when you change the parent element's font size.

Use `larger` or `smaller` to scale the parent element's font size. Galley multiplies it by 6/5 for `larger` or 5/6 for `smaller` and rounds the result to the nearest pixel. If the parent's font size is `20px`, `h2 { font-size: larger }` sets the heading's font size to `24px`.

Use `<main>`, `<article>`, `<section>`, `<aside>`, `<nav>`, `<header>`, `<footer>`, `<hgroup>` and `<search>` to organize your document. Galley renders each as a block by default, like `<div>`. To insert a page break between adjacent articles, use `article + article { break-before: page }`. Each `<header>` or `<footer>` appears once in the document. To repeat a label on every page, use a page margin box.

Use `<hr>` to draw a gray line two pixels thick between sections. For a centered navy line half the width of its containing block, use `hr { width: 50%; border: 0; border-top: 2px solid navy }`.

Use `<figure>` to group a quotation in `<blockquote>` with its attribution in `<figcaption>`. Galley adds no margins to these blocks. To indent the quotation, use `blockquote { margin-left: 24px }`. To keep the quotation and attribution on the same page when they fit, use `figure { break-inside: avoid }`.

Use `<ol>` and `<li>` for numbered steps. With `<ol start="4" type="I">`, the first two markers are `IV.` and `V.`. Add `reversed` to `<ol>` to count down. Use `<li value="8">` to restart numbering at 8. By default, each list has 40 pixels of left padding and no vertical margins. Set `list-style-type: none` to hide the markers and keep the `list-item` counter.

Use `<ul>` or `<menu>` for a bulleted list. Put each item in an `<li>`. By default, Galley draws a solid disc at the first level, a hollow circle at the second and a square at deeper levels. Ordered lists count toward the nesting depth. For square bullets, set `list-style-type: square` on the list or an individual item. Galley draws bullets as shapes, so they don't appear in copied text.

Use `ul { list-style: disclosure-closed inside }` to put a right-pointing triangle before each item. Set `list-style-type: disclosure-open` for a downward triangle. The triangles are static. When text is copied, the triangles are omitted.

Use `<details open><summary>Returns</summary><p>Keep the receipt.</p></details>` to print the summary and its contents. Omit `open` to print only the summary. Use `details:open > summary { color: navy }` to style an open section. Readers cannot expand or collapse sections in the PDF.

Use `@media print { details::details-content { content-visibility: visible } }` to print the contents of every disclosure. The `open` attribute and summary triangle remain unchanged, and `:open` continues to match details elements. Use `details:open::details-content { padding-left: 16px }` to indent the contents of open sections.

To number headings, use `h2 { display: list-item; list-style: decimal inside }`. The heading keeps its PDF tag, and its number is excluded from the default bookmark. You can also set `display: list-item` on paragraphs and inline text elements such as `span`. Each element becomes a block.

Add a first step to an ordered list with `ol::before { display: list-item; content: "Check stock" }`. Numbering for the first `<li>` starts at 2. Use `ol::before::marker { color: navy }` to color only the generated number. To add a final step, use `ol::after` and `ol::after::marker`.

Set `:root { --marker: decimal inside; --step: chapter 2 }`. Use `ol { list-style: var(--marker) }` to put the number on the first line of each item. Use `body { counter-reset: chapter }`, `h2 { counter-increment: var(--step) }`, and `h2::before { content: counter(chapter) ". " }` to number headings 2, 4, 6, and so on.

Use `list-style: inside` to place the marker on the first line of a list item. Wrapped lines start at the item's content edge. To specify the marker type as well, use a declaration such as `list-style: upper-roman inside`. Galley rejects marker images because it cannot load images.

For list markers such as `(A)` and `(B)`, define `@counter-style Step { system: extends upper-alpha; prefix: "("; suffix: ") " }`. Set `list-style-type: Step` on the list. To alternate between `+` and `-`, use `list-style-type: symbols(cyclic "+" "-")`. To repeat the same marker with a trailing space, use `list-style-type: "[ ] "`.

Use `li::marker` to style the bullet or number separately from the list item text. For example, `li::marker { color: navy }` makes bullets and numbers navy. Use `li::marker { font-weight: bold }` to make numbers and custom text bold. For a label such as `(3)`, use `li::marker { content: "(" counter(list-item) ") " }`. The space after the closing parenthesis separates the label from the item text.

Use `<dl>` for a description list, `<dt>` for each term and `<dd>` for each description. By default, `<dd>` has a left margin of `40px`. Set `dd { margin-inline-start: 0 }` to align descriptions with their terms. The list has no top or bottom margin by default.

Use `<address>` for contact information. Galley prints it in italics by default. For upright text, use `address { font-style: normal }`.

Use `<h1>` through `<h6>` for headings. Galley records each heading's level in the PDF. If your PDF reader supports heading navigation, you can jump between sections. By default, Galley uses the same font, size and spacing for headings and paragraphs. To make level 2 headings navy and add space above them, use `h2 { color: navy; padding-top: 8px }`.

Set `font-size` and `line-height` on `body`, a heading or any other content block. For example, with `body { font-size: 16px; line-height: 1.5 } h1 { font-size: 150% }`, each `h1` inherits the unitless line height of `1.5`. Galley multiplies each block's font size by `1.5`. The line height is 24 pixels for body text and 36 pixels for `h1` headings. To use a line height of 24 pixels for both, set `line-height: 24px` on `body` instead. Page headers and footers stay the same in both cases.

`:heading` matches all HTML headings. `:heading(1, 2)` matches only headings at levels 1 and 2. To indent each paragraph that immediately follows a level 2 heading, use `:heading(2) + p { padding-left: 12px }`. Changing a heading's bookmark level doesn't affect which selectors it matches.

Galley adds a PDF bookmark for each HTML heading with visible text. For example, `<h1>Orders</h1><h2>Returns</h2>` puts Returns under Orders in the bookmarks panel. Select a bookmark to jump to the heading's first line, even if the heading spans multiple pages. If you use CSS to change how a heading is capitalized in print, the bookmark label keeps the original capitalization.

Pass `initialView: new InitialView(page: 2, panel: NavigationPanel::Bookmarks)` to `Pdf::html()` to add PDF 1.4 viewer hints for the second sheet and a visible bookmarks panel. Import `InitialView` and `NavigationPanel` from `PocketArc\Galley`. The `initialView` argument is optional. Sheet numbers start at 1 and include inserted blank sheets. The panel request is omitted when the document has no bookmarks. PDF viewers may ignore these hints.

Use `initialView: new InitialView(target: 'fees')` to open the PDF at `<h2 id="fees">Fees</h2>`. The PDF uses the heading's final position when pagination moves it to a later page. Use either `page` or `target`. You can leave both out.

Use `initialView: new InitialView(target: 'fees', zoomPercent: 125)` to request 125% zoom when the PDF opens at the fees section. Pass `page` instead of `target` to choose a sheet. With `zoomPercent` alone, the PDF opens on the first sheet. Set `zoomPercent` to a whole number from 8 to 3200. A PDF reader may adjust or ignore the requested zoom.

Use `initialView: new InitialView(page: 2, fit: PageFit::Width)` to fit the second sheet to the reader's window width. Import `PageFit` from `PocketArc\Galley`. Use `PageFit::Trim` to fit the page without bleed or printer's marks. Use `PageFit::PrintableArea` to focus on the space inside the margins, page borders and padding. No page number is required. Omit `page` to use the first sheet by default. `fit` cannot be combined with `target` or `zoomPercent`.

Use CSS to control PDF bookmarks for headings and paragraphs without changing the printed page or PDF structure tags. With `h2 { bookmark-state: closed }`, bookmarks for level 2 headings start collapsed when you open the PDF. Expand a bookmark in the bookmarks panel to see its children. Set `bookmark-level: none` to omit a bookmark. Use `p.total { bookmark-level: 2; bookmark-label: "Total" }` to add a level 2 bookmark labeled "Total" for each paragraph with the `total` class.

Use `h2 { bookmark-label: attr(data-short, content()) }` to set a short bookmark label for a heading. For `<h2 data-short="Rates">Shipping rates by region</h2>`, Galley displays `Rates` in the bookmarks panel and prints `Shipping rates by region`. If `data-short` is missing, Galley uses the heading text as the bookmark label.

Use `h2 { bookmark-label: attr(data-label) }` with `<h2 data-label="注文">Orders</h2>`. The bookmarks panel shows `注文`, and the page shows `Orders`. Quoted bookmark labels and attribute values can contain Unicode characters that the built-in fonts do not support.

Use `h2 { --short: attr(data-short, content()); string-set: title var(--short); bookmark-label: var(--short) }` with `@page { @top-left { content: string(title) } }`. For `<h2 data-short="Stock">Inventory</h2>`, the header and bookmark both show `Stock`. The printed heading still shows `Inventory`.

Use `h2 { bookmark-label: attr(data-short, attr(title, content())) }` to try `data-short` first, then `title`, then the heading text. The next choice is used only when the current attribute is missing. The bookmark label is empty when `data-short` is empty.

With `<h2 data-order.id="A17">Orders</h2>`, `h2::before { content: attr(data-order\.id) " " }` prints `A17 Orders`. The backslash escapes the period in the CSS name.

Use `h2::before { content: attr(data-number) ". " }` to print `<h2 data-number="3">Returns</h2>` as `3. Returns`. To reuse the number and title in a page header, store them with `h2 { string-set: section content(before) " " content() }`. Print them with `@page { @top-center { content: string(section) } }`. Use `content(after)` to get the text from `::after`. The default PDF bookmark label is `Returns`.

Set `:root { --label: "Orders" }` and use `h2::before { content: var(--label) " " }` to print `Orders 17` for `<h2>17</h2>`. With `@page { @top-left { content: var(--label) } }`, the same label appears in the page header.

To number `h2` headings, reset the counter with `body { counter-reset: chapter }`. Increment it with `h2 { counter-increment: chapter }`. Print the number before each heading with `h2::before { content: counter(chapter) ". " }`. Galley skips hidden headings and continues numbering across page breaks. For nested numbers such as `2.1`, use `counters(chapter, ".")`.

Use `aside { contain: style }` to create a local counter scope for headings in an aside. With `body { counter-reset: chapter }` and `h2 { counter-increment: chapter }`, the heading before the aside, the two headings inside it and the heading after it are numbered `1`, `1`, `2` and `2`. Use `h2::before { content: counters(chapter, ".") " " }` to print `1`, `1.1`, `1.2` and `2`. The quote depth inside the aside starts at the surrounding depth. The outer quote depth resumes after the aside.

Use `counter-set: part\ 8 9` to set the `part 8` counter to 9. Read it with `counter(part\ 8)`.

You can use calculations in counter declarations, `bookmark-level`, and the `z-index` of a page margin box. For example, `counter-increment: chapter calc(3 / 2)` adds 2 to the chapter number. A step of `calc(-3 / 2)` subtracts 1. The final result is rounded to the nearest integer. Halfway values round toward positive infinity.

To count down, reset the counter with `body { counter-reset: reversed(step) }`. Set the step with `h2 { counter-increment: step -1 }`. Display the number with `h2::before { content: counter(step) ". " }`. Galley numbers three visible headings 3, 2 and 1. To print 10 first, set `counter-reset: reversed(step) 11`. Keep `-1` because the default increment is 1.

To number only the bookmarks, use `h2 { counter-increment: chapter; bookmark-label: counter(chapter) ". " content() }`. You can use the same number in `string-set`. For both properties, Galley reads the counter after applying the heading's counter changes and before processing `::before`. If an element counter and a page counter share a name, Galley uses the element counter for both properties while it is in scope.

To print a heading number in bold navy type, use `h2::before { content: attr(data-number) ". "; font-weight: bold; color: navy }`. The heading text retains its own font and color. You can apply the same inline text styles to `::after`.

Use `h2::before { display: block; content: attr(data-code) }` to print a code above a heading. A generated block can be empty. With `h2::after { display: block; content: ""; border-top: 1px solid }`, a line appears below the heading. The default bookmark contains only the heading text.

Apply `contain: paint` to a generated block to clip only the label.

```css
p::before {
  display: block;
  content: attr(data-code);
  width: 60px;
  white-space: nowrap;
  contain: paint;
  text-overflow: "..";
}
```

If the code exceeds 60px, Galley clips it and adds two dots at the end. The paragraph text below the label spans the full width of the paragraph.

Use `content-visibility: hidden` to hide a label's text. Set `contain-intrinsic-height` to reserve space for the label.

In this example, Galley reserves 24 pixels above the paragraph text if the paragraph has a `data-code` attribute.

```css
p::before {
    content: attr(data-code raw-string);
    display: block;
    content-visibility: hidden;
    contain-intrinsic-height: 24px;
}
```

If the attribute is missing, Galley omits the `::before` box. Galley excludes the hidden text from bookmarks and running titles.

You can also use these properties on a `span` with `display: block`.

To put a code before the heading text, use `bookmark-label: attr(data-code) " - " content()`.

Use `h2 { bookmark-label: content() " / p. " counter(page) }` to include the destination page number in the bookmarks panel. If the `Returns` heading starts on page 3, the bookmark label is `Returns / p. 3`. The printed heading is still `Returns`.

Use `h2 { bookmark-label: counter(page, devanagari) ". " content() }` for a `Returns` heading on page 3. The bookmarks panel shows `३. Returns`. Printed output shows `Returns`.

To number PDF bookmarks for unnumbered headings, use a named counter style in `bookmark-label`.

```css
@counter-style Part {
  system: fixed;
  symbols: 甲 乙;
}

h2 {
  counter-increment: part;
  bookmark-label: counter(part, Part) " " content();
}
```

Galley prints the headings `Orders` and `Returns` on the page and labels the bookmarks `甲 Orders` and `乙 Returns`.

Galley checks its built-in fonts only for characters in the printed counter text.

Use `h2 { counter-increment: part; bookmark-label: counter(part, lower-greek) ". " content() }` to label successive bookmarks `α. Orders` and `β. Returns`. The sequence continues with `αα` after `ω`.

With `h2 { bookmark-label: counter(page, japanese) ". " content() }`, the `Returns` heading on page 12 appears as `十二. Returns` in the bookmarks panel. Use `cjk-decimal` to produce `一二. Returns`.

Set the paper size with an `@page` rule in a `<style>` element. You can set the page margins and padding in the same rule. To control text wrapping, spacing and page breaks, put the CSS in the `<style>` element or in a block's `style` attribute.

Use `<pre>` to print code in Courier with the spaces and line breaks you typed. By default, Galley throws `InvalidArgumentException` if a line is too wide to fit. To wrap lines after a run of spaces, use `pre { white-space: pre-wrap }`. To wrap after any space, even in the middle of an indent, use `white-space: break-spaces`.

`white-space: preserve-spaces` preserves repeated spaces and converts each tab and line feed to one space. In Galley, a line can wrap after a run of spaces. Use `nowrap` to keep it together.

Use `white-space: discard` to print `AB 12` as `AB12`. With this value, Galley removes spaces, tabs, and line feeds. To allow a break between `AB` and `12`, write `AB<wbr>12`.

To set tab stops four spaces apart, use `pre { tab-size: 4 }`. To set them 48 pixels apart regardless of the font, use `tab-size: 48px`. The default is eight spaces.

With `line-height: clamp(1, 3 / 2, 2)`, the lines are 30 pixels apart at a font size of 20 pixels and 15 pixels apart at 10 pixels. With `tab-size: min(4, 5 / 2)`, a tab interval spans two and a half spaces in the block's font.

Use `tab-size: calc(5 / 2)` to place tab stops two and a half spaces apart. With a 20-pixel Courier font, the interval is 30 pixels. A child block with a 10-pixel Courier font has a 15-pixel interval. Set `tab-size: calc(2ch + 6px)` on the parent to keep the interval at 30 pixels in both blocks.

Use `text-wrap: balance` to even out lines in a heading or short paragraph. The line count stays the same, and each group of up to ten lines between forced breaks is balanced separately.

Set `text-wrap-style: stable` to disable inherited balancing. The `nowrap` value is unchanged. Galley fills each line in order for both `stable` and `auto`.

Use `text-wrap: avoid-short-last-line` when a paragraph's final line is too short. If the final line uses less than one-third of the available width, Galley checks for an earlier break. Galley uses that break only when the preceding line is at least half full. The number of lines stays the same.

Set `text-wrap: pretty` on body text to reduce hyphenation and avoid short final lines by rebalancing the preceding lines. The `pretty` wrapping pass is limited to the last four lines between forced breaks. Earlier lines stay in place.

Use `white-space: pre-wrap` with `text-wrap: balance` to preserve repeated spaces and tab stops. At a soft line break, spaces hang past the text and do not affect alignment. With `white-space: break-spaces`, each space counts toward the line width.

Use `white-space: pre-line` to print a mailing address with the line breaks from your HTML. Galley collapses each run of spaces and tabs to a single space and wraps long lines to fit. To treat line breaks inside a nested `<span>` as spaces, set `white-space: normal` on that span.

To keep a gate number on one line, use `<span style="white-space: nowrap">Gate 12</span>`. Galley can put the entire phrase on the next line. By default, `InvalidArgumentException` is raised when a phrase is too wide for an empty line. Galley still starts a new line at `<br>`.

Write `12&nbsp;kg` to keep the number and unit on the same line. If there is too little space left, Galley puts both on the next line if they fit there. Galley can split a pair wider than a full line. To prevent this, use `<span style="white-space: nowrap">12&nbsp;kg</span>`. With `nowrap`, `InvalidArgumentException` is raised for an oversized pair unless a scroll container clips the overflow.

Use `<wbr>` to mark where Galley can wrap a long code without adding a space or hyphen. If `BOX-<wbr>123456` fits on one line, Galley prints `BOX-123456`. In a column six characters wide, Galley prints `BOX-` on the first line and `123456` on the second.

You can also use a zero-width space (U+200B) to mark an optional line break. In both `BOX-&#8203;123456` and `BOX-&ZeroWidthSpace;123456`, Galley can break the line after the hyphen. Galley omits the zero-width space from copied text and PDF bookmarks.

Write `book&shy;shop` to allow the word to split across two lines. If the whole word fits, the output is `bookshop`. If only the first part and the hyphen fit, the first line ends with `book-` and the next line starts with `shop`. Use `hyphens: none` to ignore soft hyphens. The default is `hyphens: manual`.

To print `book=` above `shop` when `book&shy;shop` breaks across lines, set `hyphenate-character` to `"="`. Set it to an empty string (`""`) to leave the break unmarked. With `auto`, the ordinary hyphen is used.

Use `word-break: break-all` to fill the remaining space on a line with part of a word, even if the whole word fits on the next line. In a column six Courier characters wide, Galley splits `ID ABCDEF` into `ID ABC` and `DEF`. With `word-break: normal`, Galley puts `ID` on the first line and `ABCDEF` on the second.

By default, Galley splits words that are too wide for one line. To print a code in one piece, set `overflow-wrap: normal` on the block that contains it. If the code is too wide, `InvalidArgumentException` is raised unless a scroll container clips the overflow. With `overflow-wrap: anywhere` or `overflow-wrap: break-word`, Galley can split the code if necessary.

Set `line-break: anywhere` on a block to fill each line before wrapping. Galley can break a line between any two characters. In a Courier column six characters wide, Galley splits `ID ABCDEF` into `ID ABC` and `DEF`. With the default setting, `line-break: auto`, Galley prints `ID` on the first line and keeps `ABCDEF` together on the second.

Use `text-transform: uppercase` to print a heading in capitals. To keep part of the heading in its original case, set `text-transform: none` on a span. For example, Galley prints `<p style="text-transform: uppercase">Order <span style="text-transform: none">id</span></p>` as `ORDER id`. You can still copy and search for `Order id` in the PDF.

Galley supports `initial`, `inherit` and `unset` for text color, case, spacing, white space, line breaks, indentation, alignment and justification.

For example, use `initial` to reset the color and case of an order number inside a heading.

```html
<style>
  h2 { color: navy; text-transform: uppercase }
  h2 code { color: initial; text-transform: initial }
</style>
<h2>Order <code>ab-17</code></h2>
```

In the PDF, `ORDER` is navy and `ab-17` is black. To print `ORDER AB-17` entirely in navy, replace both instances of `initial` with `inherit` or `unset`. Both keywords have the same effect here because `color` and `text-transform` are inherited by default.

Use `p:nth-of-type(even) { background: #eef }` to shade every second paragraph under each parent. If a parent contains a `div` followed by two paragraphs, Galley shades the second paragraph. With `p:nth-child(even)`, Galley counts the `div` too and shades the first paragraph instead. Neither count resets at a page break.

Galley counts only siblings that match the selector list after `of`. To shade every second item paragraph that lacks the `hidden` attribute, use `:nth-child(even of p.item:not([hidden])) { background: #eef }`. Use `:nth-last-child(1 of p.item)` to select the last item paragraph, even if a total follows it.

Use `p:nth-child(2\6e +1 \6f f .item) { color: navy }` to color odd-numbered items navy. The escapes encode `n` and `o`. The resulting formula is `2n+1 of .item`.

Use `.order p` to style every paragraph inside an element with the `order` class. Use `.order > p` to style only its direct child paragraphs.

Use `* { color: navy }` to set the text color on every element, including the `<head>` the HTML parser adds if you omit it.

Use `*|p` to select paragraphs in any namespace. HTML paragraphs match both `p` and `*|p`. Use `|p` to select only elements without a namespace. HTML paragraphs do not match `|p`. Named prefixes and `@namespace` rules are rejected.

Use `:has()` to set the body text to green when `<head>` contains a `<meta name="author">` element.

```css
html:has(> head > meta[name="author"]) body { color: green }
```

Galley stores the author in the PDF's document properties. Nothing in `<head>` takes up space on the page.

The selector `.heading + p` matches a paragraph that immediately follows `.heading` under the same parent. The selector `.heading ~ p` matches every later paragraph under that parent. Hidden elements still count as siblings.

You can use `img, p.café { color: navy }` in a stylesheet shared by a web page and a print document. Galley prints the text of `<p class="café">` in navy. The `img` selector is valid in the stylesheet, but Galley rejects `<img>` in the print document's HTML. You can also use `.-paid` and `#--receipt` without escaping the leading hyphens.

Use `.print\:paid` to match `class="print:paid"` and `[data-order\.id]` to match an element with `data-order.id`. For `id="123"`, use `#\31 23`. The space terminates the hexadecimal escape for `1`.

To override `style="color: red"` on a paragraph, use `p { c\6f lor: green !\69 mportant }`. In this rule, `\6f` encodes `o` and `\69` encodes `i`. Each escape ends at the following space.

With `--gap: 4px`, `padding-left: c\61 lc(v\61 r(--gap) + 8px)` adds 12 pixels of padding. The `\61` escape supplies the `a` in both `calc()` and `var()`.

Use `p:f\69 rst-child::b\65 fore { content: "1. " }` to put `1.` before the content of a paragraph that is the first child of its parent. This selector has the same specificity as `p:first-child::before`.

Use `p.note:empty { display: none }` to hide blank notes and their padding. A paragraph still matches `:empty` if it contains only spaces, tabs, line feeds or comments. If it contains a child element, even a hidden `span`, it no longer matches. Use either `:root` or `:scope` to select the document's `html` element. To tighten the line spacing only when `html` has the `compact` class, use `html:root.compact { line-height: 18px }`.

Use `p:is(.paid, .shipped):not(.draft) { color: green }` to print paid or shipped orders in green unless they're drafts. Replace `:is(.paid, .shipped)` with `:where(.paid, .shipped)` to match the same orders without counting either class toward specificity. Empty and unsupported entries in `:is()` and `:where()` are skipped. For example, `p:is(.paid, :unknown)` matches paid paragraphs. If every entry is invalid, no element matches the selector. Arguments for `:not()`, `:has()` and `@supports selector()` must all be valid.

Use `section:has(> p.refund) { break-before: page }` to start a section on a new sheet if one of its direct children is a refund paragraph. Use `h2:has(+ p.refund) { color: navy }` to color a heading navy if the next sibling element is a refund paragraph. Galley matches `:has()` against the HTML tree, including hidden elements.

Use `p[data-status="paid"] { color: green }` to print paid orders in green. To match `Paid` and `PAID` too, add `i` after the value, as in `p[data-status="paid" i]`.

Both `[data-city=東京]` and `[data-city="東京"]` match an element whose `data-city` value is `東京`. Galley checks that the selected font covers printed text. The `i` flag makes ASCII letters case-insensitive. `[data-item=café i]` matches `Café` and skips `CAFÉ` because `É` is not ASCII.

Use `p:lang(fr) { color: navy }` to style French paragraphs. This includes paragraphs that inherit their language from a section with `lang="fr-CA"`. With `p[lang|=fr]`, Galley checks only the paragraph's own `lang` attribute. Use `:lang(fr, nl)` to match French or Dutch and `:lang("")` to match text whose language is unknown.

Use `p { text-indent: 2em }` to indent the first line of each paragraph by two ems. If you separate list entries with `<br>`, use `text-indent: 2em hanging each-line`. The first line of each entry starts at the left edge. Wrapped lines start two ems farther in.

With `text-indent: clamp(12px, 10%, 24px)`, the first line starts 12 pixels from the edge of a 100-pixel column and 24 pixels from the edge of a 300-pixel column. The same comparisons apply to letter and word spacing, tab widths, vertical alignment, decoration thickness, and underline offsets.

Use `p { --gap: 4px; word-spacing: var(--gap); text-indent: calc(3 * var(--gap)) }` to add 4 pixels to word spacing and indent the first line by 12 pixels. Override `--gap` on one paragraph to change both distances.

Use `text-indent: calc(10% + 1ch)` to add one digit's width to 10 percent of the block's content width. In 20-pixel Courier, the indent is 24 pixels on a 120-pixel line and 30 pixels on a 180-pixel line. Add `hanging` to apply the indent to wrapped lines instead of the first line.

On a heading, `letter-spacing: 2px` adds two pixels between adjacent characters. `word-spacing: 4px` adds another four pixels to each space between words. Galley accounts for both settings when wrapping text. To restore the font's usual letter or word spacing on a child block, set the corresponding property to `normal`.

Set `letter-spacing: 10%` to add two pixels between letters at a font size of 20 pixels. At 10 pixels, the same rule adds one pixel. At a boundary between 20-pixel and 10-pixel text, the gap is 1.5 pixels. `word-spacing` also accepts percentages. Each percentage must resolve to a whole number of pixels for every font size that uses it.

Use `word-spacing: calc(1ch - 10%)` to combine lengths and percentages. In 20-pixel Courier, each space is 10 pixels wider with this value. For a child with a 10-pixel font, the inherited length is 12 pixels, and the percentage term contributes -1 pixel.

Use `word-spacing: calc(0.5 * 2ch)` to add one digit's width to each space. In 20-pixel Courier, this adds 12 pixels. `text-indent`, `letter-spacing`, and `word-spacing` accept up to 32 number, length, or percentage operands in one calculation. Multiplication and division come first.

Set `text-align` on `html`, `body` or any block inside `body`. Nested blocks inherit the alignment. Use `left`, `center` or `right` to align each line. For example, use `<p style="text-align: right">Total 42</p>` to align the total with the paragraph's right edge.

With `text-align: justify`, Galley distributes the extra space between words on wrapped lines. The last line and each line before a `<br>` stay left-aligned. To center those lines, use `text-align: justify; text-align-last: center`. To justify every line, use `text-align: justify-all`.

Use `text-justify: inter-character` with `text-align: justify-all` to spread the letters of a short label across a block. For example, in Courier, Galley renders `<p style="text-align: justify-all; text-justify: inter-character">ABC</p>` with A at the left edge, B in the middle and C at the right edge. With the default value, `auto`, Galley adds space only between words. Use `text-justify: none` to disable stretching.

Galley lays out text from left to right, so `start` means `left` and `end` means `right`.

Use `@page :first { background: #eef }` to shade the entire first sheet, including its margins. Use `html { background: ivory }` to fill the area inside the margins on every sheet. To leave the page border and padding clear, set `background-clip: content-box` on `html`.

When `html` has a nontransparent background color, Galley paints the `body` background only inside the body box. When the background color of `html` is transparent, Galley uses the background color and `background-clip` value of `body` for each page's canvas unless `html` or `body` has containment.

To draw a line under a paragraph, use `<p style="border-bottom: 2px solid navy">Total</p>`.

On blocks and in `@page`, use `border-top`, `border-right`, `border-bottom` or `border-left` to set the width, style and color of one border.

With `border-width: 1px 2px 3px`, the top border is 1 pixel wide, the left and right borders are 2 pixels wide and the bottom border is 3 pixels wide. To set the left border width separately, add a fourth value.

With `border: clamp(3px, .25em, 5px) solid navy`, the border is 3 pixels wide at a font size of 12 pixels, 4 pixels wide at a font size of 16 pixels and 5 pixels wide at a font size of 24 pixels. `min()`, `max()` and `clamp()` are supported for outline widths and clipping offsets.

With `border: calc(.2em + 2px) solid navy`, a 20-pixel font size gives a 6-pixel border. The calculation uses the font on the block, page, or margin box where the border is set. A negative result produces a zero-width border.

Border widths, outline widths and outline offsets are snapped to a 96-pixel-per-inch grid. A positive width below `1px` becomes `1px`. A width of `2.9px` becomes `2px`. An offset of `-0.5px` becomes `-1px`. The final value is snapped after the full calculation is evaluated.

Use `border-style: solid none` to draw only the top and bottom borders. To hide just the left border, set `border-left-style: none`. Borders with a style of `none` or `hidden` take up no space. You can also set these styles in `@page`.

Use `border: inherit` to copy the parent's border widths, styles and colors on all four sides. You can then override individual sides.

```css
section { border: 2px dashed navy }
section > p { border: inherit; border-bottom-style: solid }
```

Each paragraph directly inside the section has a solid bottom border and dashed borders on the other three sides. All four borders are navy and 2 pixels wide.

In Galley's horizontal left-to-right layout, `border-inline: inherit` copies only the left and right borders.

Use `outline: inherit` to copy the parent's outline without changing the child's `outline-offset`.

Use `border-width: inherit` to inherit the parent's border widths, even when the parent's border style is `none`.

```css
section { font-size: 20px; border-width: 0.2em }
section > p { font-size: 12px; border: solid navy; border-width: inherit }
```

Each paragraph directly inside the section has a 4-pixel solid navy border. Galley calculates `0.2em` using the section's 20-pixel font size. The paragraph's 12-pixel font size has no effect on the inherited width.

Use `border-inline-width: inherit` to inherit only the left and right border widths. Use `outline-width: inherit` to inherit the outline width.

Use `border-style: inherit` to inherit the parent's border style for each side. You can set the width and color separately.

Suppose a section has a 4-pixel dashed navy border. With `section > p { border-style: inherit; border-width: 1px; border-color: green }`, each paragraph directly inside the section has a 1-pixel dashed green border.

In Galley's horizontal, left-to-right layout, `border-inline-style: inherit` inherits only the left and right border styles. Use `outline-style: inherit` to inherit the parent's outline style.

Use `border-bottom: 2px dashed navy` for a row of short lines or `outline: 2px dotted navy` for a frame of round dots. Apply either style to blocks, pages and page margin boxes. Background is visible through the gaps. Borders affect layout. Outlines do not affect layout.

Use `border: 4px inset gray` for a sunken box. Use `outset` for a raised box. Use `groove` for a narrow channel and `ridge` for a raised rim. The `groove` and `ridge` styles each draw two bands within the specified width. All four styles work on outlines.

By default, solid borders are `3px` wide and match the text color. With `border-color: navy teal`, the top and bottom borders are navy and the left and right borders are teal. Use `border-left-color: red` to change only the color of the left border. You can also set border colors in `@page`.

Use `border-color: inherit` to copy the parent's border colors. In this example, each paragraph directly inside a section has a navy border, even though the section has no visible border.

```css
section {
  border-color: navy;
}

section > p {
  border: 1px solid;
  border-color: inherit;
}
```

If you set the section's border color to `currentColor`, each paragraph's border matches its own text color. To inherit the parent's outline color, use `outline-color: inherit`.

Use `border: 6px double navy` to draw two 2-pixel navy lines with a 2-pixel gap. The total border width is 6 pixels. By default, the block's background shows through the gap. To show the background behind the block, use `background-clip: padding-box`. You can also use double borders in `@page`.

Use `border-color: initial` to match the border color to the text color without changing the border width or style. Use `border: initial` to remove all four borders and reset their widths and colors. Since border properties do not inherit by default, `unset` has the same effect as `initial`. Both keywords work on blocks and in `@page` rules.

Use `border: 6px solid rgb(0 0 0 / 40%)` to create a black border with 40% opacity. On a yellow block, the rendered border is dark yellow. Add `background-clip: padding-box` to show the color behind the block through the border.

Use `border: 4px solid transparent` to reserve space for a border without drawing a line. By default, you see the block's background through the border. Set `background-clip: padding-box` to see the background behind the block instead.

Use `padding` to set the space inside a block. In `<p style="padding: 7px 12px 11px">Order 17</p>`, Galley leaves 7 pixels above the text, 12 pixels on each side and 11 pixels below it. When a paragraph spans pages, Galley applies top padding only above the first line and bottom padding only below the last. Vertical padding takes up space even if the block is empty.

Percentage padding on every side of a block is calculated from the containing block's content width. In a 200-pixel-wide column, `padding-block: 5% 10%` adds 10 pixels above the content and 20 pixels below it. If the last line is on the next sheet and the containing block's content width there is 300 pixels, the bottom padding is 30 pixels.

Use `background: yellow content-box` to fill a paragraph's content box with yellow and leave its padding clear. If you set the background color separately, put `background-clip: content-box` after the color declaration. If you later use the `background` shorthand without a box value, you reset `background-clip` to `border-box`.

Set `box-sizing: border-box` to include padding and borders in a block's dimensions and limits.

Child elements default to `box-sizing: content-box` even when their parent uses `border-box`. To include a paragraph's padding and borders in its specified width, inherit `box-sizing` from the parent section.

```css
section {
  box-sizing: border-box;
}

section > p {
  box-sizing: inherit;
  width: 100%;
  padding: 0 8px;
}
```

In `@page`, `box-sizing: inherit` takes its value from the root `html` element. In a margin box, it takes its value from the selected page.

Use this reset to include padding and borders in the specified `width` of each block and its `::before` and `::after` boxes.

```css
html { box-sizing: border-box }
*, *::before, *::after { box-sizing: inherit }
```

The width of inline text stays the same.

For an open `<details>` element, add `details::details-content { box-sizing: inherit }`. The `::details-content` pseudo-element and its descendants then use the same `box-sizing` value as `<details>`.

To exclude padding and borders from the specified `width` of every `<section>` and its descendants, add `section { box-sizing: content-box }`.

Use `*, *::before, *::after { margin: 0; padding: 0; box-sizing: border-box }` to set all margins and padding to zero. With `border-box`, each block's specified width and height include its padding and borders.

The reset removes the default indentation from lists and descriptions. Galley rejects the layout if an outside list marker extends past the edge of the sheet. To restore list indentation, add `ol, ul, menu { padding-left: 40px }` after the reset.

Galley rejects nonzero margins or padding on inline text.

Use `margin: inherit` or `padding: inherit` to copy the parent's margins or padding. You can also inherit spacing on one side or both sides of an axis.

```css
section { width: 200px; font-size: 20px; padding-inline: calc(10% + 0.5em) }
section > p { font-size: 12px; padding-inline: inherit }
```

The paragraph has 30 pixels of padding on the left and right. Galley calculates `10%` of the section's 200-pixel content width (20 pixels) and adds `0.5em` at the section's 20-pixel font size (10 pixels).

For an inherited `auto` margin, Galley uses the space available to the child.

`padding-inline: calc(10% + 4px)` resolves to 16 pixels per side in a 120-pixel column and 24 pixels per side in a 200-pixel column on the next sheet.

When you use `padding-inline: clamp(8px, 5%, 10px)`, each side is 8 pixels in a 120-pixel column and 10 pixels in a 240-pixel column. You can use `min()` and `max()` for `margin` and `padding`.

Define `:root { --gutter: 5% }` and use `p { padding-inline: var(--gutter) }` to set padding on both sides of each paragraph. In a 200-pixel column, each side has 10 pixels of padding. In a 120-pixel column, each side has 6 pixels.

In a 200-pixel column, `margin-inline: auto calc(10% + 4px)` gives a 100-pixel-wide paragraph a 24-pixel right margin. The automatic left margin is 76 pixels.

Set `width`, `height`, `min-width`, `max-width`, `min-height` or `max-height` to `inherit` to copy the parent's computed value. You can also use logical property names such as `inline-size` and `max-block-size`. In Galley's horizontal left-to-right layout, these correspond to `width` and `max-height`.

```css
section { font-size: 20px; width: calc(50% + 1em) }
section > p { font-size: 12px; width: inherit }
```

In a 400-pixel column, the section is 220 pixels wide. Galley resolves `1em` against the section's font size, so the paragraph inherits `calc(50% + 20px)`. The paragraph's `50%` is half the section's width, giving it a width of 130 pixels (110 pixels + 20 pixels).

With 20px text, `width: calc(100% - 2em)` subtracts 40px from the parent width. A 160px parent gives the paragraph a preferred width of 120px. On the next sheet, a 240px parent gives it a preferred width of 200px. `min-width` and `max-width` then determine the used width from that preferred width.

With `width: calc((min(100%, 240px) - 20px) / 2)`, the paragraph is 90 pixels wide in a 200-pixel column and 110 pixels wide in a 300-pixel column. Galley evaluates the grouped expression by subtracting 20 pixels before dividing by two.

For `text-indent: abs(10% - 20px)`, a 100-pixel column produces a 10-pixel indent, 200 pixels produces none, and 400 pixels produces a 20-pixel indent.

`sign()` returns -1, 0, or 1 for numbers, lengths, angles, times, frequencies, and resolutions. For example, `sign(1s - 1000ms)` returns 0, and `sign(1ch - 2ch)` returns -1. Layout calculations can mix absolute lengths or use one relative unit at a time. Media queries can compare font units with pixels.

With Courier set to 20px, `width: round(down, 100%, 1ch)` fits as many whole characters as the column can hold. Each character is 12 pixels wide. A 130-pixel column leaves the paragraph 120 pixels wide. `mod(-18px, 5px)` gives 2 pixels, and `rem(-18px, 5px)` gives -3 pixels.

The units in `line-height: calc(24px / 16px)` cancel, leaving a multiplier of 1.5. A child with 12-pixel text inherits the multiplier. Its line height is 18 pixels. You can multiply a ratio by a length. For example, `calc(1in / 12pt * 2px)` evaluates to 12 pixels.

Use `padding-left: 9.6e1\70 x` for 96 pixels of padding. The `\70` escape supplies the `p` in `px`. Write the number and exponent without escapes.

Scientific notation is valid in CSS lengths and calculations. For example, `9.6e1px` and `2.54E+0cm` both equal 96 pixels. In a 192-pixel column, the text width is 92 pixels with `width: calc(5e1% - 4px)`.

Galley keeps fractions until the calculation finishes. In a 191-pixel column, `width: calc(50% + .5px)` adds half a pixel to 95.5 pixels and produces a width of 96 pixels. The final width must be a whole number of pixels.

Use `width: round(50%, 1px)` to round half the column width to the nearest pixel. In a 191-pixel column, the paragraph width is 96 pixels, enough for eight characters in 20-pixel Courier. In a 189-pixel column, the paragraph width is 95 pixels, and the eighth character wraps.

With `width: clamp(120px, 75%, 180px)`, the paragraph is 120 pixels wide in a 140-pixel column, 150 pixels wide in a 200-pixel column and 180 pixels wide in a 280-pixel column. Use `min()` for an upper limit or `max()` for a lower limit.

In a parent with an 80-pixel content height, `height: calc(50% + 8px)` gives the child a height of 48 pixels. If the parent grows with its content, the entire calculation behaves like `auto` for the child, even with `0%` in place of `50%`.

For example, `<p style="box-sizing: border-box; width: 100%; padding: 0 10px; border: 2px solid">Total 42</p>` is exactly as wide as its parent's content area. On each side, 10 pixels of padding and a 2-pixel border leave 12 fewer pixels for text. With the default `content-box`, `width: 100%` applies to the paragraph's content alone. The padding and borders would require 24 extra pixels, so Galley rejects the paragraph for overflow. Margins are always outside the border box.

Use `overflow: clip` on a block inside `body` to clip parts of letters, decorations, and list markers that extend past the padding edge. Use `overflow: clip visible` for horizontal-only clipping. The first value controls horizontal clipping and the second controls vertical clipping. Clipping keeps the text in the PDF and preserves page breaks. Galley rejects content that does not fit the block.

Use `overflow: hidden`, `auto` or `scroll` to clip a block and keep its children's margins inside it. Printed output contains no scrollbars. `overflow-clip-margin` can shrink the visible area. The visible area ends at or inside the padding edge.

Set `overflow: inherit` on a child block to copy the parent's computed `overflow-x` and `overflow-y` values. To copy just one value, set `overflow-x: inherit` or `overflow-y: inherit`.

Use `overflow-clip-margin: inherit` to copy the parent's box keyword and computed distance in pixels. Galley applies that distance to the corresponding box on the child. For example, set `font-size: 20px` and `overflow-clip-margin: -.2em` on the parent. The inherited inset is 4 pixels even if the child's font size is `10px`.

For a label that may be too wide, use `<p style="width: 6ch; font-size: 20px; white-space: nowrap; overflow: hidden">BOX-123456</p>`. In Courier, the reader sees `BOX-12`. The full label remains in the PDF. Clipping cannot redact text. Height limits still apply.

Add `text-overflow: ellipsis` to that paragraph to render `BOX-1…`. The ellipsis marks the cut after the visible prefix and uses the paragraph's font and color. Line breaks and the text stored in the PDF remain unchanged. Use `text-overflow: clip` to restore the default.

To print `BOX-..` in the same space, set `text-overflow` to `".."`. Use `""` to hide a partial character at the end without adding a marker. The first character remains in place even when the edge cuts through it.

When you specify two values for `text-overflow`, put the left marker first and the right marker second. Galley prints horizontal lines from left to right without scrolling. Only the right marker can appear. For example, Galley prints `BOX-..` with either `text-overflow: ".."` or `text-overflow: clip ".."`.

Use `overflow: clip; overflow-clip-margin: content-box 3px` to let ink extend 3 pixels beyond the content edge. The default edge is `padding-box`. You can also use `border-box`. A negative length moves the edge inward, as described in the [CSS Overflow editor's draft](https://drafts.csswg.org/css-overflow-3/#overflow-clip-margin). A child cannot paint past an ancestor's clip.

Use `section { contain: layout }` to keep child margins inside a section without clipping its contents. If you set `break-before: page` on the first child, the child starts on the next page. The section's top border and padding stay on the current page.

With `contain: inline-size`, a block's width is independent of its contents. Galley already uses the available width or the width you set. If the height is `auto`, Galley still calculates it from the contents, which can span several sheets. To clip overflow as well, use `contain: inline-size paint`.

Use `contain: content` to combine `layout`, `style` and `paint`. Galley also clips the section's contents. Its descendants have their own scope for counters and quote nesting.

Use `section { contain: paint }` to clip the section's contents at the padding edge and keep child margins separate from the section's margins. Set `overflow-clip-margin: 4px` to allow up to four pixels of extra ink beyond the padding edge. The ink reaches that allowance when content paints there. Clipped text remains in the PDF and can be copied. Use `contain: style paint` to isolate counter changes and quote nesting.

Set `--axes: clip visible` and `--cut: -0.5em` on a parent. For a block with `overflow: var(--axes); overflow-clip-margin: var(--cut)`, 8 pixels are clipped from the left and right edges when the block's font size is 16 pixels. `em` clip margins use the font size of the block that applies them. Vertical overflow remains visible.

Use `overflow-clip-margin: content-box calc(4px - 0.5em)` to move the clip inside the content edge by 6 pixels when the block font size is 20 pixels. The block's clip can expand or shrink on each page without changing text layout or page breaks.

Use `section { outline: 2px solid navy; outline-offset: 4px }` to frame a section while keeping its text in place. The outline starts 4 pixels outside the border. A negative offset moves the line inward and can cover text. Galley draws a separate outline on each sheet occupied by the section. A block with no height has no outline.

Use `outline: 6px solid rgb(0 0 0 / 40%)` to set a black outline with 40% opacity. Set `outline-offset: inset` to place the outline inside the border edge. The background shows through it.

Use `outline: auto` for a three-pixel solid line in Galley's accent color (`#b3d7ff`). Use `outline: auto navy` to set a different color. When `outline-style: auto` is set, `outline-width` is ignored, including a value of zero. For other styles, set `outline-color: auto` to use the text color.

Use `outline-offset: inherit` to copy the parent's computed offset. The `outline` shorthand does not reset `outline-offset`.

```css
section { outline: 6px solid navy; outline-offset: inset }
section > p { outline: 2px dotted navy; outline-offset: inherit }
```

The paragraph inherits `inset`. Its outline is 2 pixels wide, so its offset is `-2px`. If you set `outline-offset: -6px` on the section, the paragraph inherits `-6px`.

Use `outline-offset: inset` to draw the outline just inside the border edge. With `outline: calc(0.2em + 2px) double navy` and a font size of 20 pixels, the outline width is 6 pixels. The offset tracks the final outline width when a later declaration sets a different outline width.

To frame one sheet, use `html { box-sizing: border-box; height: 100%; border: 1px solid }`. The border fits inside the printable area. A percentage height on a child uses its containing block's content height. If that height depends on the content, a percentage `height` behaves like `auto` and a percentage `min-height` adds no minimum. A fixed height must fit on one sheet.

Set `height: 120px; max-height: 80px` to limit a block to 80 pixels. A larger `min-height` overrides `max-height`. With `height: auto`, the block grows to the height of its contents. Content that exceeds the limit is rejected even when it spans multiple sheets. Set `max-block-size: none` to remove the limit.

`min-width` and `max-width` apply to `html`, `body` and every block inside `body`. For example, `<p style="width: 50%; min-width: 144px; max-width: 168px">Order 1042</p>` is 144 pixels wide when its parent is 180 pixels wide. When the parent is 360 pixels wide, the paragraph is 168 pixels wide. If the minimum exceeds the maximum, Galley uses the minimum.

Use `margin-block: 8px 12px` on paragraphs to leave 8 pixels above and 12 pixels below. Where two paragraphs meet, the margins collapse to 12 pixels. Top and bottom margins accept nonnegative lengths, percentages, calculations, and `auto`, which is zero. For a 200-pixel column, Galley resolves `margin-block: 5% 10%` to 10 pixels above a paragraph and 20 pixels below it before adjacent margins collapse.

By default, an automatic page break drops both adjoining margins. A forced page break keeps the next block's top margin. Set `margin-break: keep` to retain a block's top margin after either kind of break. Set `margin-break: discard` to remove that margin at the start of any page, including the first. Galley applies `margin-break` only to block-start margins.

To center a block, set `margin: 0 auto`. Galley divides the remaining space equally between the left and right margins. In a 200-pixel parent, `<p style="max-width: 240px; margin: 0 auto">Order 17</p>` fills the available width. In a 300-pixel parent, the paragraph is 240 pixels wide with 30 pixels on each side. To align a block with its parent's right edge, set `margin-left: auto` and leave the right margin at zero. On each sheet, Galley uses the parent's content width to calculate percentage values for left and right margins and padding.

Galley supports horizontal, left-to-right layout only. Use `<html dir="ltr">` to set the direction in HTML. Use `dir="auto"` when the direction resolves to left to right. In CSS, `p:dir(ltr)` matches paragraphs with left-to-right HTML direction, including inherited direction. The selector `p[dir=ltr]` matches only paragraphs with their own `dir=ltr` attribute. The CSS defaults are `writing-mode: horizontal-tb` and `direction: ltr`.

Use `<bdi>` to keep a code or name from setting the surrounding text direction. The default direction for `<bdi>` is `dir="auto"`. `<bdo>` must have `dir="ltr"` in Galley.

Use logical properties to set sizes, margins and padding on `html`, `body` and their block descendants. You can also set the width, style and color of each border.

| Logical size property | Physical equivalent |
| --- | --- |
| `inline-size` | `width` |
| `min-inline-size` | `min-width` |
| `max-inline-size` | `max-width` |
| `block-size` | `height` |
| `min-block-size` | `min-height` |
| `max-block-size` | `max-height` |

To center a paragraph horizontally and add padding above and below the text, use the following HTML.

```html
<p style="inline-size: 10ch; margin-inline: auto; padding-block: 4px 6px">Order 1042</p>
```

Galley divides the remaining width equally between the left and right margins. The paragraph has 4 pixels of padding above the text and 6 below.

On pages and in margin boxes, the `inline` direction is left to right and the `block` direction is top to bottom. In this example, the left page margin is 24 pixels and the right page margin is 40 pixels. The header has a 2-pixel navy border along its bottom edge.

```css
@page {
  margin-inline: 24px 40px;

  @top-center {
    content: "Orders";
    border-block-end: 2px solid navy;
  }
}
```

For a paragraph with horizontal, left-to-right text, set `border-inline-style: solid; border-inline-width: 4px 1px`. The paragraph has a solid `4px` left border and a solid `1px` right border. Use `border-block-style` and `border-block-width` for the top and bottom borders.

Galley applies the same cascade rules to logical properties and their physical equivalents. For example, `padding-left: 8px; padding-inline-start: 12px` sets the left padding to 12 pixels because `padding-inline-start` comes last.

Supported color inputs include all 148 [CSS named colors](https://www.w3.org/TR/css-color-4/#named-colors), hex values, `rgb()`, `rgba()`, `hsl()`, `hsla()`, `hwb()`, `lab()`, `oklab()`, `lch()` and `oklch()`. The ten predefined CSS Color 4 names accepted by the `color()` function are `srgb`, `srgb-linear`, `display-p3`, `display-p3-linear`, `a98-rgb`, `prophoto-rgb`, `rec2020`, `xyz`, `xyz-d50` and `xyz-d65`. Three-digit and six-digit hex colors are opaque. In a four-digit color, the last digit specifies alpha. In an eight-digit color, the last two digits specify alpha. Use `F` or `FF` for full opacity and `0` or `00` for full transparency.

Galley prints only in the light color scheme. It prints `light-dark(navy, white)` as navy, even when `color-scheme: dark` is set. If a valid `color-scheme` list includes light, Galley uses light directly. Otherwise, Galley falls back to light. Both `light-dark()` arguments must parse as colors that Galley supports.

Galley prints CSS system colors with a fixed light palette on every machine. `Canvas` is white, `CanvasText` is black, and `LinkText` matches the link blue. The `Mark` background and `MarkText` text match `<mark>`'s yellow background and black text.

Use `background: color-mix(in srgb, currentColor 25%, white)` to create a pale background. With navy text, this produces `#bfbfdf`. If no percentages are given, each color contributes an equal share.

Use `color-mix(in srgb, red calc(100% / 4), blue)` to calculate color shares. Red has a 25% share and blue has a 75% share. The printed result is `#4000bf`.

Set `background` to `color-mix(in srgb, red 40%, transparent)` to print red at 40% opacity. On a white page, the result is pink (`#ff9999`). Use translucent colors in `light-dark()` for backgrounds, borders, outlines, and text decorations.

In `color-mix(in srgb, rgb(none 0 0), white)`, the first color's missing red channel is filled from white. Both red channels are now 255. The result is `#ff8080`.

In `color-mix(in hsl, lch(100% 0 0), blue)`, conversion to HSL removes white's hue. The mix then uses blue's hue and produces `#9f9fdf`.

Mixing the same colors in different spaces produces different results. With equal shares of black and white, `color-mix(black, white)` uses Oklab and produces `#636363`. With `in srgb`, it produces `#808080`. With `in srgb-linear`, it produces `#bcbcbc`. You can also mix colors in Lab, LCH, and OKLCH.

In `color-mix(in hsl, red, blue)`, the shorter path between the hues passes through magenta. Use `color-mix(in hsl longer hue, red, blue)` for the path through lime green.

In `color-mix(in xyz, color(display-p3 1 0 0), white)`, `display-p3` identifies the red input's color space, and `xyz` selects the space for the mix. In the PDF, the result uses sRGB.

Set `:root { --accent: navy }`. Use `p { background: var(--accent); color: contrast-color(var(--accent)) }` for white text on navy. Override `--accent` on a paragraph to change both colors. Use `var(--accent, navy)` to supply a fallback when the property is missing or depends on itself.

With `--ink: green`, Galley renders `color: var(--ink, [;])` as green text. The semicolon remains inside the bracketed fallback. Punctuation also remains inside fallbacks enclosed by parentheses or braces. If `--ink` is missing, Galley rejects `[;]` as a color.

Use `color: contrast-color(navy)` for white text on a navy background. CSS leaves the contrast algorithm up to the renderer. Galley returns black or white for the supplied opaque color. Set the background separately. The argument must be opaque.

Use `print-color-adjust: var(--ink, exact)` to supply a print hint. The specified colors appear in the PDF for both `exact` and `economy`. When `color-scheme: var(--scheme)` has the value `only dark`, the PDF contains the light colors.

The `economy` hint allows a rendering engine to save ink. Galley does not remove colors or pass CSS print hints to the printer.

Both `rgb()` and `rgba()` accept spaces or commas between channels. With spaces, you can mix numbers and percentages, as in `rgb(0 50% 0 / 1)`. With commas, use three numbers or three percentages. In either syntax, omit the alpha channel or set it to `1` or `100%` for full opacity.

CSS escapes work in color names and function names. In `r\67 b(0 51 102)`, the escape `\67` produces `g`. The space ends the escape, and the following `b` remains part of `rgb`. The result is `#003366`.

Use `rgb(calc(255 / 2) 0 0 / calc(100% / 4))` to set the red channel to half intensity and opacity to 25%. Galley prints the red channel as 128 when the calculation yields 127.5.

For example, `rebeccapurple`, `#639`, `#639f`, `#663399`, `#663399ff`, `rgb(102 51 153)`, `rgb(102, 51, 153)` and `rgba(40%, 20%, 60%, 100%)` all specify the same shade of purple.

In `rgb(calc(50% + 10% * sign(1em - 10px)) 0 0)`, the red channel depends on the computed font size. Red is 40% below 10 pixels, 50% at 10 pixels, and 60% above 10 pixels.

Use `hsl()` or `hsla()` to set hue, saturation and lightness. `hsl(270 50% 40%)`, `rebeccapurple` and `color(srgb 0.4 0.2 0.6)` all give you the same purple. For a lighter purple, increase the lightness to `60%`.

Use `hsl(calc(1turn / 3) 100% 50% / calc(2 / 5))` for lime green at 40% opacity. The hue is 120 degrees. Calculated hues also work in `hwb()`, `lch()` and `oklch()`.

Use `hwb()` to mix a hue with white and black. Separate the values with spaces. For example, `hwb(270 20% 40%)` and `#663399` specify the same purple. If white and black total 100% or more, the shade of gray depends only on their ratio.

In `hsl(0 calc(50% * 2) calc(100% / 4))`, the saturation is 100% and the lightness is 25%. The result is `#800000`. In `hwb(240 calc(20 * 2) calc(40 * 2))`, the white and black amounts total 120%. White makes up one third of the normalized mixture. The result is `#555555`.

In `color(srgb …)`, specify the red, green and blue channels in that order. For each channel, use a number from 0 to 1 or a percentage from 0% to 100%.

Use `lab(50% 0 0)` or `oklab(50% 0 0)` for neutral gray. In Galley output, the `lab()` form is `#777777` and the `oklab()` form is `#636363`. For the same lightness without a percentage, use `50` in `lab()` and `0.5` in `oklab()`.

Use `lch()` or `oklch()` to set lightness, chroma and hue. For example, `oklch(55% 0.2 270)` is equivalent to `oklab(55% 0 -0.2)`. The `100%` chroma value is `150` for `lch()` and `0.4` for `oklch()`.

In `color(srgb calc(1 / 3) 0 calc(100% / 5))`, the red channel is one third of full intensity and the blue channel is 20%. The result is `#550033`. You can use calculations in the other predefined color spaces and in `lab()`, `lch()`, `oklab()` and `oklch()`.

Use `color(srgb-linear ...)` for linear-light values. Galley converts these values to sRGB for the PDF. `color(srgb-linear .5 .5 .5)` prints as `#bcbcbc`. `color(srgb .5 .5 .5)` prints as `#808080`. The maximum is 1,024 significant digits for each HWB, linear sRGB or linear Display P3 channel.

Use `color(display-p3 ...)` or `color(display-p3-linear ...)` for Display P3 colors. For example, Galley converts `color(display-p3 0.21604 0.49418 0.13151)` and `color(display-p3-linear 0.0383 0.2087 0.0156)` to the same sRGB value, `#008000`.

Use `xyz` or `xyz-d65` for the D65 white point. Use `xyz-d50` for D50. Both `color(xyz 0.216595 0.1459994 0.594365)` and `color(xyz-d50 0.2004941 0.140872 0.4470838)` print as `#7654cd`.

For borders, backgrounds, text decorations and outlines, use `transparent`, `#0000` or a color with zero alpha, such as `rgb(0 0 0 / 0)`. For backgrounds, borders, outlines, and text decorations, use hexadecimal colors or color functions such as `rgb()` and `hsl()` to set partial opacity. Galley rounds alpha to one of 256 levels. Text colors must be fully opaque.

Text is black by default. Set `color` on `html` to change the text color throughout the document, including headers and footers.

The `body` element inherits its text color from `html`. Nested blocks inherit their text color from their parent. To change only the body text, set `color` on `body`.

Set `color` on a `<span>` to change the color of part of a line.

```html
<p style="color: navy">Order 17 <span style="color: green">Paid</span></p>
```

Galley prints "Order 17" in navy and "Paid" in green. You can change color within a word without adding a space or a line break. Galley uses one PDF tag for the entire paragraph, even when it spans multiple pages.

The page context inherits its text color from `html`. Each margin box inherits its text color from the page context. Set `color` in `@page` to change the color of all margin labels on matching pages. Set `color` in an individual margin box to change only that label.

Use `currentColor` to match a background or border to the text color. If you specify only a border width and the `solid` style, the border color defaults to `currentColor`. For example, Galley renders `<p style="color: navy; border: 2px solid">Total</p>` as navy text inside a navy border.

Use `@page { size: A4; margin: 10mm }` to print on a sheet that is 210 mm wide and 297 mm tall. For landscape output, use `size: A4 landscape`. Galley accepts `A3`, `A5`, `B4`, `B5`, `JIS-B4`, `JIS-B5`, `letter`, `legal` and `ledger`. Each size defaults to portrait. You can put `portrait` or `landscape` before or after the name.

For A4, the Galley layout is 794 by 1,123 CSS pixels. Each 10 mm page margin is 38 pixels. Read `$pdf->paper->widthPt` and `$pdf->paper->heightPt` for the physical sheet size in PDF points before rotation.

Use `@page { size: calc(420mm / 2) 297mm; margin: calc(10 * 1mm) }` for A4 with 10 mm margins. Galley rounds the final margin to 38 pixels. Rounding each millimeter first gives 40 pixels.

With `@page { font-size: 20px; size: calc(2in + 1em) calc(3in - 8px) }`, the sheet measures 212 by 280 CSS pixels. A single calculation can set both dimensions of a square sheet.

Use `@page { size: 400px 200px; margin: 20px; max-width: 300px }` to limit the printable width to 300 pixels. The resulting sheet is 340 pixels wide, with a 20-pixel margin on each side. You can also set `min-width`, `min-height` and `max-height`. If the minimum exceeds the maximum, the computed size is the minimum.

With `box-sizing: border-box` in `@page`, the specified width and height include padding and borders. The same applies to minimum and maximum widths and heights. For example, consider `@page { width: 300px; padding: 8px; border: 2px solid; margin: 20px; box-sizing: border-box }`. Subtract 8 pixels of padding and 2 pixels of border on each side from the 300-pixel width. That leaves 280 pixels for text. The two 20-pixel margins bring the sheet width to 340 pixels.

To center a 240 × 120 pixel printable area on a 400 × 200 pixel sheet, use `@page { size: 400px 200px; width: 240px; height: 120px; margin: auto }`. The left and right margins are 80 pixels each. The top and bottom margins are 40 pixels each.

When two opposite `auto` margins in `@page` share an odd number of pixels, Galley rounds up the left or top margin to the next whole pixel. For a 201-pixel-wide page box on a 400-pixel-wide sheet, Galley sets the left margin to 100 pixels and the right margin to 99 pixels.

Use `@page { size: A4; width: 80%; height: 80%; margin: auto }` to center a page box measuring 635 by 898 layout pixels on an A4 PDF sheet (210 by 297 mm). With `width: 80%` and `margin: 10%`, the box and side margins exactly fill the sheet width before rounding, so Galley keeps the original sheet width and calculates the printable width from the rounded margins.

Use `@page :first` to set the size or margins of the first sheet. For example, `@page { size: landscape } @page :first { size: portrait }` makes the first sheet portrait and all subsequent sheets landscape. `$pdf->paper` describes the first sheet. `$pdf->papers` lists all sheets in page order. If you specify a block's width as a percentage, Galley calculates it from the parent's content width on each page.

Set `:root { --sheet: Notes; --keep: avoid }` and `@page Notes { size: letter landscape }`. With `section { page: var(--sheet) }` and `figure { break-inside: var(--keep) }`, sections use landscape Letter sheets. In Galley, each figure stays together when it fits on one sheet.

Use `p { orphans: 2; widows: 2 }` to keep at least two lines of a paragraph on each side of a page break when space allows. Galley defaults to one line on each side. Set either property to `initial` to use the CSS default of two lines.

Use `break-before: page` to start a section on a new page. If your template already uses `page-break-before: always`, you can keep it. Galley treats both declarations as the same property and value in the CSS cascade. You can also use `page-break-after` and `page-break-inside`.

To start each section on a right-hand page, set `section { break-before: right }`. Set `section > article { break-before: inherit }` to start each article directly inside the section on a right-hand page too. If the section starts with an article, Galley inserts only one break. Before a later article, Galley may insert a blank left-hand page.

Use `section + section { break-before: right }` to start each new section on a right-hand page. If the previous section ends on the right, Galley inserts a blank left-hand page. The blank page counts toward the page total and can show a page number. Use `left` to start on the left. In Galley, `recto` means `right` and `verso` means `left`.

Use `@page :blank { @top-center { content: none } }` to hide the centered header on pages that Galley inserts when a left or right break occurs. The footer is still printed. Use `@page :blank:left` to select only blank left-hand pages. A page containing an empty block with a fixed height does not match `:blank`.

Use `@page :nth(3) { @top-center { content: "Notes" } }` to print a header on the third sheet. To select sheets 1, 4, 7 and so on, use `:nth(3n + 1)`. Galley counts inserted blank sheets. Changing the page name or resetting `counter(page)` does not restart the count.

See the [CSS draft](https://www.w3.org/TR/css-gcpm-3/#document-page-selectors) for the definition of `:nth()` for pages. In Galley, `:nth()` and `:first` have the same specificity. The CSS Working Group has an [open question about page selector specificity](https://github.com/w3c/csswg-drafts/issues/3524).

You can select pages by position only within the whole document. Galley rejects `@page Notes:nth(2)` and `@page :nth(2 of Notes)`.

Use `@page :nth(4) { width: 240px }` to narrow only the fourth sheet. Galley uses per-sheet layout when you use `@page :nth()` to give the fourth sheet or any later sheet a different printable width or height than usual for its side. In per-sheet layout, you can force page breaks, including `left` and `right` breaks. If widths simply alternate between left and right sheets, Galley uses the regular break planner and its restrictions on forced breaks still apply. Both layouts have the same restrictions on page name changes, `avoid`, `widows` and `orphans`.

The regular break planner checks the printable width and height of each sheet after sheet 3. Even sheets must match sheet 2 and odd sheets must match sheet 3. Galley calculates both reference sizes using the current sheet's page name, even if sheets 2 and 3 had different names. Inserted blank sheets can have their own dimensions.

Use `break-before: p\61 ge` to start a new page. In `@page :\66 irst`, the escape supplies the `f` in `:first`. Keep the colon literal.

To print an appendix in landscape, add `@page appendix { size: landscape }` and `.appendix { page: appendix }` to your stylesheet. Wrap the appendix in `<div class="appendix">`. Galley starts a new sheet when the page name changes. The first paragraph after the appendix uses the surrounding page style again. Page names are case-sensitive.

To keep paragraphs on the appendix's landscape sheets, override their usual page name with `.appendix p { page: inherit }`. If the parent's computed `page` value is `auto`, the paragraph inherits `auto`. Galley then uses the page name of the nearest ancestor with a named page to select the sheet.

Use `page: report\:paid` with `@page report\:paid` to name a page `report:paid`. The escaped colon is part of the name.

To center a page number such as "Page 2 of 5" in the bottom margin, use `@page { @bottom-center { content: "Page " counter(page) " of " counter(pages) } }`. To hide the number on the cover, add `@page :first { @bottom-center { content: none } }`. The cover still counts as page 1. Each header or footer must fit on one line within its margin.

Each page has 16 margin boxes for single-line labels. Use `@page { @right-middle { content: counter(page) } }` to center the page number in the right margin. Use `@bottom-right-corner` to put it where the bottom and right margins meet. Text in the side margins stays horizontal. Galley lays out body text independently of margin labels.

To print `[Orders]` in the top center margin box, add `<h2>Orders</h2>` to the page. Store the heading text with `h2 { string-set: section content() }`. Print it in square brackets with `@page { quotes: "[" "]"; @top-center { content: open-quote string(section) close-quote } }`. Each margin box starts at the outermost quotation level on every page.

To print a white heading on a navy band between the two top corners, use `@page { @top-center { content: "Orders"; background: navy; color: white } }`. Set `content: ""` to keep the band without the heading. Set `content: none` to remove both.

To repeat the current section title at the top of each page, use `h2 { string-set: section content() }` and `@page { @top-center { content: string(section) } }`. Galley prints the text of the first `h2` on each page. If a page has no new `h2`, Galley repeats the most recent title from an earlier page. Use `string(section, first-except)` to hide the title on pages where a new section begins.

Use `h2 { string-set: 章 content() }` and `@page { @top-center { content: string(章) } }` to repeat the section heading. For `<h2>Orders</h2>`, the header is `Orders`. The string identifier `章` does not appear in the PDF.

Start the section with `<section title="Orders">`. Use `section { string-set: chapter attr(title) }` to set the running title. Add `@page { @top-center { content: string(chapter) } }` to print the title on each page until the next section. A section can span several pages and contain other blocks. Galley creates no heading or bookmark for the `title` attribute.

Use `<data value="A17">Apples</data>` to print `Apples` in the body. Add `data { string-set: item attr(value) }` to store `A17` in the named string `item`. Use `@page { @top-center { content: string(item, first) " - " string(item, last) } }` to print the first and last item codes in each page header.

To print a title only in the page margin, put the heading first in its section. Use `h2.running { display: none; string-set: section content() }` and `@page { @top-center { content: string(section) } }`. If you insert a page break before the section, Galley prints the title on the new page. Galley reserves no space for the hidden heading and creates no bookmark for it. If you use only the HTML `hidden` attribute, the running title stays the same.

To include a section's first page number in the header, use `h2 { string-set: section content() " / p. " counter(page) }` and `@page { @top-left { content: string(section) } }`. If the Returns section starts on page 3, you'll see `Returns / p. 3` in the header on page 4 and subsequent pages until the next section starts.

If each directory entry starts with an `h2`, use these CSS rules to print the range of initials in each page header.

```css
h2 {
  string-set: initialLetter content(first-letter);
}

@page {
  @top-center {
    content: string(initialLetter, first) " - " string(initialLetter, last);
  }
}
```

A page that starts with Apples and ends with Oranges has the header `A - O`.

To leave 8 pixels between the page number and the right edge of its margin box, use `@page { @bottom-right { content: counter(page); padding-right: 8px } }`. By default, the background covers the padding. To limit the background to the content area, set `background-clip: content-box`.

To draw a navy line below a running header, use `@page { @top-center { content: "Orders"; border-bottom: 2px solid navy } }`. If `@top-center` is the only box in the top row, the line spans the space between the corner boxes. For a line without header text, set `content: ""`.

Set `margin-right: 6px` on `@top-left` and `margin-left: 6px` on `@top-right`. By default, each background extends to the outer edge of the box's border. When the boxes are adjacent, the gap between their backgrounds is 12 pixels. Use `background-clip` to change where each background ends.

For a full-width header on a page with 40-pixel margins, set the left and right header margins to `-40px`.

```css
@page {
  margin: 40px;
  @top-center {
    content: "Orders";
    margin: 0 -40px;
    color: white;
    background: navy;
  }
}
```

The navy background spans the sheet. The document body still has 40-pixel margins. Keep the border of the page margin box within the sheet.

To center a title 100 pixels wide in a 50-pixel top margin, use `@page { margin-top: 50px; @top-center { content: "Orders"; width: 100px; height: 24px; margin: auto; background: yellow } }`. The box is 24 pixels high, with 13 pixels of space above and below it. Padding and borders add to the specified width and height.

A 31-pixel header in a 100-pixel top margin has 69 pixels left for its margins. With `margin-top: 90px` and `margin-bottom: auto`, Galley leaves 69 pixels above the header and none below. The header sits flush against the page area.

To fit the yellow background to the page label, use `@page { @bottom-right { content: "P" counter(page); font: 20px/24px Courier; width: max-content; height: max-content; background: yellow } }`. The box is 24 pixels wide for `P9` and 36 pixels wide for `P10`. Both boxes are 24 pixels high. Galley adds padding and borders to these dimensions even with `box-sizing: border-box`.

To limit a centered header to 120 pixels wide, use `@page { @top-center { content: "Orders"; max-width: 120px; box-sizing: border-box; padding: 0 8px; border: 2px solid } }`. With 8 pixels of padding and a 2-pixel border on each side, the title has up to 100 pixels of space. The text must fit on one line. You can also set `min-width`, `min-height` and `max-height`.

This rule places the first and last letters of `ORDERS` at opposite ends of a 120-pixel margin box.

```css
@page {
  @top-center {
    content: "ORDERS";
    width: 120px;
    text-align: justify-all;
    text-justify: inter-character;
  }
}
```

A page label occupies a single line. With `text-align: justify` alone, that line is left-aligned. To inherit the alignment set on `@page`, use `text-align: inherit` in the margin box.

Use `@page { @top-left { content: "Orders"; text-indent: 12px } }` to indent the top-left header by 12 pixels. Set `text-indent` on `@page` to indent every label. Galley calculates percentage indents from the width of each margin box's content area, excluding padding and borders.

In `@page` and its margin boxes, you can use viewport units for `text-indent`, `word-spacing`, `letter-spacing` and `text-underline-offset`. In margin boxes, you can also use them for `text-decoration-thickness`.

Galley calculates viewport lengths in `@page` and its margin boxes from the full default paper dimensions. On HTML elements, Galley uses the first page's printable area.

For example, suppose the default paper width is 400 pixels and you set `@page { size: 300px; margin: 50px }`. The printable width is 200 pixels.

If you set `text-indent: 5vw` in the header's margin box, the indent is 20 pixels (5% of 400 pixels). If you set it on `html` and the header inherits it, the indent is 10 pixels (5% of 200 pixels).

To give a title a double underline, use `@page { @top-center { content: "Orders"; text-decoration: underline double 1px navy; text-underline-offset: 3px } }`. Both lines end at the last letter. To draw a rule across the full width of the box, use `border-bottom`.

To frame a running header without changing its size, set `outline` on the `@top-center` margin box.

```css
@page {
  margin: 40px;

  @top-center {
    content: "Orders";
    width: 100px;
    height: 24px;
    margin: auto;
    outline: 2px solid navy;
    outline-offset: 2px;
  }
}
```

In this example, the outline starts 2px outside the box. Any part of the outline beyond the edge of the sheet is clipped.

Use `z-index` to control which margin box appears on top. In this example, the navy outline remains visible where it overlaps the yellow background.

```css
@page {
  @top-left { content: "Orders"; outline: 2px solid navy; z-index: 1 }
  @top-right { content: counter(page); background: yellow }
}
```

Use a negative `z-index` to place the entire margin box, including its background, behind the document.

Set `font-family`, `font-weight` or `font-style` in `@page` for all margin labels on a page. To change one label, override any of these properties in its margin box. In this example, Galley prints the title "Orders" in Helvetica and the page number in bold Helvetica. The body font stays the same.

```css
@page {
  font-family: sans-serif;
  @top-left { content: "Orders" }
  @bottom-right { content: counter(page); font-weight: bold }
}
```

Set `:root { --ink: navy }` and `@page { @top-left { content: "Orders"; color: var(--ink) } }`. The header prints in navy. Add `@page :left { --ink: green }` to print the header in green on left-hand pages. Body text that refers to `--ink` uses the root value.

Set `font-size` and `line-height` in `@page` or in an individual margin box. For example, use `@page { @bottom-right { content: counter(page); font-size: 12px; line-height: 1.5 } }` to print the page number at the right end of the bottom margin. Galley prints the number in 12-pixel type with an 18-pixel line height. The body text stays at its original font size.

Use `@page { @bottom-right { content: "Page " counter(page, lower-roman); text-transform: uppercase } }` to print `PAGE IV` on the fourth sheet. A PDF viewer that supports page labels still shows `iv` in its page number field. To apply the same case to all margin boxes, set `text-transform` on `@page`.

In page margins, Galley collapses consecutive ordinary spaces into one. To put two spaces between `Page` and the page number, use `@page { @top-right { content: "Page\A0\A0" counter(page) } }`. Each `\A0` is a nonbreaking space.

Set `letter-spacing` and `word-spacing` on `@page` to adjust all margin labels on a page. To adjust one label, set the properties on its margin box. For example, use `@page { @top-right { content: "Order 17"; letter-spacing: 1px; word-spacing: 3px } }` for the top-right label. Galley adds one pixel between adjacent characters and three more pixels to the space between `Order` and `17`. The label still ends at the right edge of its box.

Use `:left` and `:right` to put page numbers at the outer edges of facing pages.

```css
@page :right {
  @bottom-right { content: counter(page); }
}

@page :left {
  @bottom-left { content: counter(page); }
}
```

The first page starts on the right by default. Put `break-before: left` on the first block to start on the left without adding a blank page. Pages alternate sides even if you restart page numbering.

To leave extra space for binding, swap the left and right margins on facing pages. This example sets the inside margin to 72 pixels and the outside margin to 36 pixels.

```css
@page :right { margin: 48px 36px 48px 72px }
@page :left  { margin: 48px 72px 48px 36px }
```

Facing pages can have different printable heights. For example, increasing the top margin on left-hand pages to make room for a taller header leaves less room for lines of text.

Galley can rewrap text when the printable width changes at an automatic page break after the second sheet. Any line must be able to start a new sheet.

- Use the same page name throughout or leave all sheets unnamed. To choose the starting side, set `break-before: left` or `break-before: right` on the first block. In layouts that use the regular break planner, Galley uses the section planner for subsequent forced breaks.
- Set `widows` and `orphans` to 1. Omit break avoidance.
- Blocks with text or child rows must have automatic height and no minimum height.
- The first line must fit with the top padding, top border and any retained top margin. The last row must fit with the bottom padding, borders and enclosed margins of every block that ends there. Galley ignores trailing collapsed whitespace and metadata when identifying the last row. In a continuous flow, the printable width can change at an automatic page break after sheet two. If there isn't enough room for the bottom edges, Galley rewraps the last child's final line of text or moves its final empty row to the next sheet. Galley calculates percentage margins and padding from the containing block's content width on the sheet where they appear.
- Adjoining vertical margins can collapse. Use `margin-break: keep` to retain a top margin at an automatic page break.
- An empty block or a horizontal rule can occupy its own row, even at the top of a sheet. You can set `height` or `min-height` on either. Galley checks whether the row fits using both properties, vertical padding, top and bottom borders and any enclosed margins. If the row does not fit, Galley measures the whole row again using the next sheet's printable width. The row must have a positive height and fit on that sheet.
- The `leader()` pattern and the following label must fit together on one line. Galley uses the printable width of the sheet where they appear.
- Lines in the same paragraph can have different heights. Galley measures each line using inline font sizes, line heights and vertical alignment. For the first line of a list item, Galley includes the height of the marker, whether it's inside or outside. If a line is too tall for the remaining space, Galley rewraps it at the next sheet's printable width and measures it again. Each line must fit on the sheet where it starts.

For other layouts, Galley uses the regular break planner. The printable width can change automatically between the first and second sheets. To change it after the second sheet, force a page break or change the page name.

Use `counter(page, lower-roman)` for lowercase Roman numerals (i, ii, iii) or `counter(page, upper-alpha)` for uppercase letters (A, B, C).

To count appendix sheets separately, set `page` to `Appendix` on the appendix element.

```css
.appendix { page: Appendix }
@page Appendix {
  counter-increment: appendix;
  @bottom-center { content: counter(appendix, upper-alpha) " / " counter(page) }
}
```

The `appendix` counter increases only on sheets named `Appendix`. The `page` counter increases on every sheet. If the appendix starts on page 5, the first two footers are `A / 5` and `B / 6`.

To print the next page number in a footer, use `@page { @bottom-right { counter-increment: page; content: "Next " counter(page) } }`. The first footer shows `Next 2`. The page numbers in the header and on the next sheet stay the same. `counter(pages)` always returns the total number of sheets.

Use `counter(page, symbols(cyclic "Front" "Back"))` to alternate page labels between `Front` and `Back`. With `symbols(alphabetic "A" "B")`, the first four labels are `A`, `B`, `AA` and `AB`. Use quoted strings for symbols. Galley falls back to decimal numbers if the formatted value would exceed 60 Unicode code points.

A margin box shows only one value for each page counter. A local reset hides the outer value. With no values to separate, Galley renders `counters(page, ".", lower-roman)` and `counter(page, lower-roman)` identically.

Define `@counter-style Side { system: cyclic; symbols: Front Back }` once. Use `counter(page, Side)` in both the header and the footer. The labels alternate between `Front` and `Back` on successive pages. On each page, the header and footer have the same label. The name `Side` is case-sensitive. Write `counter(page, \53 ide)` to select `Side`. The space ends the hexadecimal escape for `S`. If you define `Side` again, the last matching definition replaces the entire earlier rule.

Define `@counter-style Folio { system: extends decimal; pad: 3 "0"; }`. Use `counter(page, Folio)` to print page numbers as `001`, `002` and `003`. To print `-2` as `(2)`, add `negative: "(" ")";` to `Folio`. Both parentheses count toward the minimum length of three characters.

In `@counter-style`, you can calculate the start of a `fixed` sequence, either the lower or upper bound of a `range`, the width in `pad`, and the weights in `additive-symbols`. For example, `pad: calc(5 / 2) "0"` rounds the width to 3. With a decimal style, page 7 is formatted as `007`.

Define `@counter-style Opening { system: alphabetic; symbols: A B; range: 1 2; fallback: decimal-leading-zero }`. Use `counter(page, Opening)` to label the first four sheets `A`, `B`, `03` and `04`. The page counter continues to increase when the style changes.

Define `Tally` with `@counter-style Tally { system: additive; additive-symbols: 5 V, 1 I }`. List the weights in descending order. Galley starts with the largest weight that fits. Use `counter(page, Tally)` to print `IIII`, `V` and `VI` on sheets 4 through 6.

Use `@counter-style Ticket { system: extends Folio; pad: 4 "0" }` to pad `Folio` labels with leading zeros to a minimum of four characters. You can define `Folio` after `Ticket`. If `Folio` uses decimal digits, Galley prints `0001` on the first sheet for `counter(page, Ticket)`.

To start numbering at 10, use `@page :first { counter-set: page 10 }`. The second page is numbered 11. Restarting page numbering leaves `counter(pages)` unchanged. It always counts every page in the document.

Galley uses the page numbers printed in the margins as PDF page labels. Suppose the front matter is numbered `i` and `ii`, and page numbering restarts at `1` in Chapter 1. In a PDF viewer that supports page labels, you can enter `1` to go straight to Chapter 1. For a footer like `Page 7 of 12`, Galley uses only the current page number (`7`) as the label.

If the header and footer have different `page` values, Galley uses the running page number in decimal for the PDF viewer's page label. If only the counter styles differ, Galley uses the shared value in decimal.

Use pixels (`px`), inches (`in`), centimeters (`cm`), millimeters (`mm`), quarter-millimeters (`Q`), points (`pt`), or picas (`pc`) for absolute lengths. The `width` property must resolve to whole pixels. For example, `12pt` and `1pc` both equal `16px`. The value `width: 12.7mm` is accepted (48 pixels). The value `width: 10mm` is rejected (about 37.8 pixels). Border widths, outline widths, and outline offsets may resolve to fractional pixels. Galley snaps these values to the pixel grid after calculating them. The value `border-width: 10mm` resolves to 37 pixels.

Set the document's default text size with `font-size` on `:root`. When you size a block, `1em` equals the block's font size and `1rem` equals the root element's font size. Use `@page { margin: 10px 20px 30px 40px }` to set the top, right, bottom and left margins in that order. If you specify page margins as percentages, Galley uses the sheet width for the left and right margins and the sheet height for the top and bottom margins.

Use `@page { margin: 24px; padding: 8px 12px }` to leave space between the page margins and the text. The text starts 36 pixels from the left edge of the sheet. A header in `@top-left` still starts 24 pixels from that edge. In `@page`, Galley calculates percentage margins and padding from the exact starting dimensions of the selected sheet. For each side, Galley evaluates the full expression and rounds the result once to the nearest pixel. With `@page { size: A4; margin: 10% }`, the left and right margins are 79 pixels each. The top and bottom margins are 112 pixels each.

Use `@page { margin: 24px; border: 2px solid navy; padding: 8px }` to draw a navy border on every sheet. The outer edge of the border is 24 pixels from the edge of the sheet. With a 2-pixel border and 8 pixels of padding, the text starts 34 pixels from the sheet edge. On a fixed-size sheet, thicker borders leave less room for text. A border on `body` extends across page breaks. Its top edge appears only on the first sheet and its bottom edge only on the last.

Use `@page :first { visibility: hidden }` to hide the first page's background, border, outline and margin boxes. The border still takes up space. The document text and its background stay visible. To keep the page number visible, set `visibility: visible` on the margin box that contains it.

In `@page`, use `size: 3.35in 2.15in` to print a card that measures 241.2 by 154.8 points. Galley uses 322 by 206 pixels for layout. A `0.1in` page margin is rounded to 10 pixels on each side.

Use `@page { size: A4; bleed: 3mm; background: navy }` to print a navy background 3 mm past each edge. The printed sheet measures 216 by 303 mm. Trimming it to A4 leaves the text and margins in their original positions.

Use `@page { marks: crop cross }` to add crop lines and registration crosses outside the bleed area. Crop lines show where to trim the page. Printers use the crosses to align color separations. When crop marks are enabled, the default bleed is 6 points. Set `bleed: 0` to keep the marks and disable automatic bleed.

Use `@page :first { page-orientation: rotate-right }` to rotate the first page 90 degrees clockwise after layout. The text and margin labels rotate together. Line breaks and page breaks stay the same. Use `rotate-left` for a counterclockwise rotation or `upright` to cancel a rotation. To give the text more horizontal space during layout, use `size: landscape`.

To draw an outline on each page, use `@page { margin: 24px; outline: 2px solid navy; outline-offset: 6px }`. The outer edge of the outline is 16 pixels from the edge of the sheet. There are 6 pixels between the inner edge of the outline and the area inside the page margins. You can change the outline without moving the text or changing the page breaks.

Use `@page { outline: 6px double navy }` to draw two navy lines, each 2 pixels thick, with a 2-pixel gap between them. Set `outline-offset` to move both lines together.

Use `width: 10ch` to fit ten digits on one line. One `ch` is the width of the digit `0` in the selected font. At a font size of 16 pixels, `10ch` is 96 pixels in Courier and 80 pixels in Times-Roman. In Helvetica at the same size, `10ch` is 88.96 pixels. The `width` value is rejected because it does not resolve to a whole number of pixels. At a font size of 25 pixels, `10ch` in Helvetica is exactly 139 pixels. In both Helvetica and Times-Roman, `W` is wider than `0`.

`1rch` is the width of `0` in the root element's font. Suppose you set the root font to Times-Roman and the paragraph font to Courier, both at `16px`. In that paragraph, `10rch` equals `80px` and `10ch` equals `96px`.

Use `ex` for the current font's x-height and `cap` for the height of its capital letters. Use `rex` and `rcap` for the same measurements in the root element's font. With Times-Roman at `20px`, `padding-top: 1ex` is equivalent to `padding-top: 9px`. Galley's built-in fonts have no glyph for 水 (water), the reference ideograph for `ic` and `ric`. In these fonts, `1ic` equals `1em` and `1ric` equals `1rem`.

Set `:root { line-height: 1.5 }` to adjust line spacing for body text and page labels. At the default font size of 16 pixels, the line height is 24 pixels. At that font size, `150%`, `1.5em` and `24px` give you the same spacing. An explicit line height must resolve to a positive whole number of pixels. Use `normal` for the default line height. Galley multiplies the font size by 1.25 and rounds the result up to a whole pixel.

With a 20-pixel parent font size, the computed values for `font: clamp(12px, 80%, 18px)/max(1em + 4px, 18px) Courier` are a 16-pixel child font size and a 20-pixel line height. In `@page`, the computed sheet width for `size: min(12em, 240px) 160px` has an upper bound of 240px. The width reaches 240px only when the page font is at least 20px.

In `@page` and its margin boxes, you can use viewport units for `font-size` and `line-height`. Galley calculates these lengths from the full width and height of the default paper, even if you set a different page size in CSS.

With `new Paper(400, 200, 20)` and `@page { size: 300px; font: 5vw/12vh Courier }`, the page labels have a 20-pixel font and a 24-pixel line height.

A header with `font-size: 3vw` has a 12-pixel font and inherits the 24-pixel line height. If you set `line-height: 1.5` on the page instead, the header inherits the multiplier. Its line height is 1.5 times its own font size, or 18 pixels.

On HTML elements, Galley calculates viewport lengths from the printable area. Viewport units are invalid for `font-size` and `line-height` on these elements.

With a parent font size of 20 pixels, `font: calc(50% + 2px)/calc(100% + 4px) Courier` sets a 12-pixel font size and a 16-pixel line height. Children inherit the 16-pixel line height. To scale line height with each child's font size, use a unitless number such as `line-height: calc(3 / 2)`.

Use `lh` and `rlh` to specify block sizes and page margins in lines of text. One `lh` is the element's line height. One `rlh` is the root element's line height. When both are 24 pixels, `min-height: 3lh` gives the block a minimum height of 72 pixels. With `@page { margin: 1rlh }`, each page has a 24-pixel margin on every side. In media queries, Galley uses the initial line height of 20 pixels for both units. Galley uses the same value for both units in the root element's `font-size` and `line-height` properties.

Galley has no size containers. Container units are relative to the same dimensions as viewport units. On HTML elements, Galley uses the first sheet's printable area. In `@page` and its margin boxes, Galley uses the full default paper size. In a 120-pixel column on a sheet with a 200-pixel printable width, `width: 50cqw` gives 100 pixels. `width: 50%` gives 60 pixels.

In `@page` and its margin boxes, viewport units are relative to the full default paper size you pass to Galley, before any CSS changes to the sheet size. The CSS Working Group is [discussing this tentative rule](https://github.com/w3c/csswg-drafts/issues/5437).

In `@page`, Galley resolves viewport units in `size`, `bleed`, width, height, size limits, margins and padding against the exact input dimensions before CSS applies. Percentages in the same calculation are relative to the sheet dimensions set by `size`. If you pass an A4 `Paper` to `Pdf::html()` and use `@page { size: 100vw 100vh }`, the PDF page measures 210 by 297 mm. Galley still uses whole pixels for text and layout. On A4 paper, the layout measures 794 by 1,123 pixels.

With `new Paper(480, 288, 48)` and `@page { size: 200vh 100vw; margin: 10vw }`, Galley produces a sheet 576 pixels wide and 480 pixels tall with 48-pixel margins.

On HTML elements, viewport units are relative to the first sheet's printable area. In this example, `100vw` in a paragraph is 480 pixels (576 pixels minus 48 pixels on each side).

For block dimensions, `100vw` and `100vi` equal the first sheet's printable width. `100vh` and `100vb` equal its printable height. Use `50vmin` for half the shorter side of the printable area and `50vmax` for half the longer side. These lengths stay the same even if a later sheet has a different size. In print, the small, large and dynamic variants of each viewport unit equal the base unit. For example, `svh`, `lvh` and `dvh` all equal `vh`.

Put `@layer base, print;` before your rules. With `@layer base { #total { color: red } }` and `@layer print { p { color: navy } }`, `<p id="total">Total</p>` prints in navy. Layer order is evaluated before selector specificity. Normal declarations outside all layers take precedence over layered declarations. For `!important` declarations, the order reverses. The first layer takes precedence. At equal importance, inline styles take precedence over both.

Use `revert-layer` to restore one property's value from an earlier cascade layer. With `@layer base { p { color: navy } }` and `@layer print { p { color: red; font-weight: bold } .note { color: revert-layer } }`, `<p class="note">Note</p>` prints in bold navy. Other paragraphs print in bold red.

Use `revert` to ignore all author declarations for a property on one element. For example, `strong { font-weight: normal }` makes `<strong>` text regular. Add `style="font-weight: revert"` to a `<strong>` element to restore its default bold weight.

To undo a group of declarations, use `all: revert-layer` for one layer or `all: revert` for all author styles. Custom properties and `direction` remain unchanged. A property's value can still come from a later declaration such as `color: navy`.

Use `@supports (display: grid)` to keep grid rules in a shared stylesheet. Galley skips that group. Put the print fallback in `@supports not (display: grid)`. Use `@supports selector(p:has(> strong))` to test a selector. Galley checks whether it can parse the selector, even when no paragraph matches it.

In `@supports s\65 lector(p) \61 nd (color: navy)`, the escaped names stand for `selector` and `and`. The query matches when both the selector and the color declaration are supported by Galley.

Use CSS escapes in at-rule names. For example, set the top-left margin content to `Orders` with `@p\61 ge { @t\6f p-left { content: "Orders" } }`. Write the `@` sign directly before the name.

To print a page number only when the renderer supports a centered footer, wrap `@page { @bottom-center { content: counter(page) } }` in `@supports at-rule(@bottom-center)`. The query checks one rule name. Galley supports all 16 page margin boxes.

Pass the `Paper` from an A4 document to `Pdf::html()` to reuse its dimensions. The query `(width: 210mm) and (aspect-ratio: 70/99)` matches that paper even though the layout uses 794 by 1,123 pixels. A sheet set to `794px 1123px` has different physical dimensions.

Use `@media print` or `<style media="print">` for print styles. Galley evaluates media queries against the full paper size you pass to `Pdf::html()` before applying any `@page` rules. For example, `@media (400px <= width < 700px)` matches sheets at least 400 pixels wide and less than 700 pixels wide. Use `@media (aspect-ratio > 1)` for sheets wider than they are tall.

In media queries, `width` and `height` are the full dimensions of the paper you pass to `Pdf::html()`. Galley resolves viewport and container units against the printable area of that paper before applying any `@page` rules. With `new Paper(480, 288, 48)`, the printable area is 384 pixels wide, and `100vw` is 384 pixels. The query `(width: calc(100vw + 96px))` matches because the left and right margins add up to 96 pixels. If you use either type of unit in a query, Galley applies margin changes in that query's `@page` rules but ignores `size`.

Galley accepts CSS escapes in media types. For example, `@media \70 rint` matches `@media print`. The space terminates the escape sequence for `p`.

Only `print` and `all` match PDF output. In a shared stylesheet, Galley applies `@media handheld, print` because the list includes `print`. `@media handheld` alone has no effect on PDF output, but Galley still validates its conditions and declarations. Galley applies `not` to the entire query. Reserved CSS media type names are rejected.

Use `device-width`, `device-height` and `device-aspect-ratio` in older stylesheets with Galley. Galley evaluates these queries against the full sheet size passed to `Pdf::html()`. For new stylesheets, use `width`, `height` and `aspect-ratio`.

Galley evaluates `@media (width >= calc(30em - .5px))` with an initial font size of 16 pixels. The limit is 479.5 pixels. A 480-pixel sheet matches the rule even if the document sets a larger font.

Use `@media (aspect-ratio >= calc(16 / 9))` for sheets at least 16 units wide for every 9 units of height. You can also calculate each part separately, as in `(aspect-ratio: calc(8 * 2) / max(8, 9))`.

You can write either side of an aspect ratio in scientific notation. For example, `(aspect-ratio: 4.8e2 / 2.88e2)` matches the same sheets as `(aspect-ratio: 5/3)`.

Use `@media print and ((width < 5in) or (height < 3in))` to select sheets narrower than 5 inches or shorter than 3 inches. Use `@media not (orientation: portrait)` to select landscape sheets.

Use `@media (prefers-color-scheme: light)` for the light theme. Galley has no user settings. In Galley, media queries match `no-preference` for contrast, reduced motion, reduced transparency and reduced data use. They match `none` for forced and inverted colors.

Use `@media (dynamic-range: standard) and (color-gamut: srgb)` to select PDF styles. Galley converts wide-gamut colors to eight-bit sRGB. The `video-dynamic-range` and `video-color-gamut` queries use the same values as `dynamic-range` and `color-gamut`.

Use `@media (overflow-block: paged)` to select styles for paginated output. In Galley, `(color: 8)` matches because each sRGB channel has eight bits. `(resolution: infinite)` matches because Galley writes vector graphics. Galley evaluates these queries against the PDF regardless of which printer or viewer you use.

Galley matches `(color: calc(15 / 2))` because 7.5 rounds to 8 bits per channel. Galley also matches `(resolution >= calc(2x - 96dpi))`. The limit is 96 dots per inch. Galley produces vector output.

Put fallback text inside `<noscript>` in the document body. Galley prints the text and applies the rules in `@media (scripting: none)`. In the head, `<noscript>` can provide styles and metadata. Galley continues to reject `<script>` elements.

Use `@media print { .screen-only { display: none } }` to hide a block, span or line break in the PDF. The hidden element and its contents take up no space. Galley still counts hidden siblings when matching selectors such as `p:nth-child(even)`.

With `html { display: none }`, Galley prints a blank page. The PDF retains its title and language. The sheet size and printer marks stay the same. Use `body { display: none }` to hide the content while keeping the page background, border, outline and running labels visible.

Use `<p hidden>Draft</p>` to hide a paragraph by default. Galley also hides elements with unrecognized `hidden` values, including `hidden="false"`. To print a hidden receipt, use `<p class="receipt" hidden>Total 42</p>` and add `@media print { .receipt { display: block } }` to your stylesheet.

A content block with `hidden="until-found"` hides its contents while preserving its borders, padding, and explicit sizes. Automatic heights use an empty box. Use `@media print { .receipt { content-visibility: visible } }` to print the contents of `<p class="receipt" hidden="until-found">Total 42</p>`. Hidden text omitted from the PDF cannot appear in search results.

With `section { content-visibility: auto }`, Galley prints the contents of each section, even if the section starts on a later page. Galley applies the same layout, style and paint containment as `contain: content`. It calculates the section's height from the printed contents. `contain-intrinsic-height` adds no extra space.

Set `section { contain-intrinsic-size: none 32px }` to reserve 32 pixels of content height for `<section hidden="until-found">Fees</section>`. The section keeps its usual width. The fallback applies only while the content is hidden and its height is automatic. To reserve the same space in a closed disclosure, use `details::details-content { contain-intrinsic-height: 32px }`.

A block with `display: flow-root` keeps its margins separate from its children's margins. With `display: flow-root list-item`, the item also keeps its marker and automatic numbering. Galley does not support floats.

Use `display: block` to put part of a heading on a separate line. For example, `h2 span { display: block }` places the span below the preceding text in the PDF. The heading remains one PDF tag and one bookmark. Use `display: inline` to restore the span's inline layout.

Use `display: inherit` to copy the computed display value of the immediate parent. In this example, each `span` inherits `display: block` from the `section`. Galley prints each label on its own line.

```html
<style>section > span { display: inherit }</style>
<section><span>Orders</span><span>Fees</span></section>
```

With `display: inherit`, `::before` and `::after` inherit the display value of their originating element. A child that inherits `list-item` from its parent has its own marker.

Use `span { display: var(--row, inline) }` and set `--row: block` to put each span on its own line. `display` uses its initial value, `inline`, when `--row` is missing and no fallback is provided. Galley rejects `inline` on paragraphs. Use `p { display: var(--row, block) }` for paragraphs.

Use `display: block` for blocks, `inline` for inline text and line breaks, and `list-item` for list items. If you set `display: block` on an `<li>`, Galley omits the marker and does not automatically increment the list counter. An element stays hidden if any ancestor is hidden.

Galley uses one PDF tag per heading or paragraph, even when the text spans several pages. To set the document language in the PDF, add the `lang` attribute to the root element, as in `<html lang="en-GB">`.

Set `lang` on `body` or a block to change the language for that part of the document. For example, use `<section lang="nl"><h2 style="text-transform: capitalize">ijs</h2></section>` for a Dutch heading in an English document. Galley prints `IJs` and sets the language of the heading tag to Dutch in the PDF. Use `lang=""` to indicate that a block's language is unknown.

Use the `lang` attribute on a `<span>` to set the language of a word or phrase.

```html
<p lang="en">Say <span lang="fr">bonjour</span>.</p>
```

In this example, only "bonjour" is tagged as French. Galley uses a single paragraph tag in the PDF. It also uses the span's language to match `:lang()` selectors and apply `text-transform`.

Use `lang=""` to clear the language inherited from the surrounding text.

Galley uses the text in `<title>` as the PDF title and asks PDF viewers to display it in place of the file name. To set the author, add `<meta name="author" content="Ada Reed">` to `<head>`. Galley uses `description` for Subject, `keywords` for Keywords and `generator` for Creator. These details appear in your PDF viewer's document properties and take up no space on the page.

Document properties, named destinations and accessible link names can contain Unicode characters without PHP's `mbstring` extension. Built-in fonts limit which characters can appear on the page.

In `<head>`, add `<title>Stock report</title>` and `<meta name="author" content="North Shop">`.

Use these CSS rules to print the title in each header and the author in each footer.

```css
head > title { string-set: report content() }
head > meta[name="author"] { string-set: author attr(content) }
@page {
  @top-center { content: string(report) }
  @bottom-left { content: string(author) }
}
```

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

Pass `compress: true` to `Pdf::html()` to reduce PDF size for documents with repeated text or drawings. Enable PHP's optional `ext-zlib` extension and ensure `gzcompress()` is available. A stream remains uncompressed when compression would make it larger. Compression is off by default.

## Checks

| Command | Runs |
| --- | --- |
| `composer test` | PHPUnit |
| `composer analyse` | PHPStan |
| `composer proof` | Visual tests |
| `composer check` | All three checks |

For the visual tests, install Poppler and make sure `pdftoppm` is on your `PATH`.

Proof compares images of the letter `W` in all twelve built-in fonts. If two images are identical, Proof prints a warning. A change in font weight or style may go undetected in the visual comparisons.

To rerun the tests with Ghostscript, install the `gs` command and run `php proof/run.php --ghostscript`. Galley uses Poppler and Ghostscript only for tests.

Run `php proof/run.php --compress` to compare each test PDF with a copy generated using `compress: true`. Proof checks every page before applying the fixture's page selection. Proof also compares the original PDF with the HTML reference. The `--compress` option requires PHP's zlib extension and `gzcompress()`. Add `--ghostscript` to run the compression check with Ghostscript.

In CI, Proof runs the same fixtures with Poppler and Ghostscript. The two programs can render the same PDF differently, so Proof uses the same program to render both the test PDF and the reference PDF for each comparison.

Proof compares the number of selected pages, their dimensions and their pixels at 96 dpi. By default, Proof compares all pages and uses 5-by-3-inch sheets with half-inch margins. Use `@page` to change the sheet size or margins. To compare only the second page of a file, add `<meta name="reftest-pages" content="2">` to that file.

Save local tests in `proof/fixtures/` with filenames that end in `-print.html`. Link each test to exactly one local HTML reference file. Use `<link rel="match" href="...">` if the output must match the reference or `<link rel="mismatch" href="...">` if it must differ.

Galley's Proof suite has 696 visual comparisons, each with a test file and a reference file. In 372 pairs, both files are unmodified copies from Web Platform Tests (WPT).

| WPT group | Tests |
| --- | ---: |
| [CSS Page](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page) | 61 |
| CSS Color | 181 |
| CSS Custom Properties | 64 |
| CSS Conditional Rules | 37 |
| CSS Values and Units | 1 |
| CSS Text | 1 |
| CSS Text Decoration | 3 |
| CSS Logical Properties | 1 |
| CSS Generated Content | 1 |
| CSS Lists and Counters | 7 |
| CSS Selectors | 9 |
| CSS Media Queries | 1 |
| HTML | 5 |

Proof uses its default print settings for the CSS Page tests.

- 17 tests cover named pages, including a block with a page name whose only child is hidden.
- 5 cover pagination.
- For four tentative [CSS Page tests](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page), the default sheet is 5 inches wide and 3 inches tall. In `page-size-015` through `page-size-017`, the page dimensions, margins and sheet size are in viewport units. In `margin-boxes/dimensions-015`, the cyan header must match a rectangle in the body that is 1 inch wide and 1.5 inches tall. In all four references, the lengths are in inches.
- The suite includes 11 tests that check page sizes. In [case 006](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-size-006-print.html), the top margin of `body` shifts the first label down eight pixels. The next two labels start at the top of the printable area.
- 3 check which page rules apply after the first page.
- 4 check how the root font size affects page margins.
- Two tests check where the page margins end. One has [a different margin on each edge](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-margin-001-print.html). In the other, [the page inherits a half-inch margin from the root](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-margin-006-print.html). The yellow root background starts at the inner edge of the page margin. On the first sheet, the cyan body background starts another half inch in.
- In one test, [the page inherits a custom property from the root](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-context-inherits-from-root-custom-property-print.html). Its value sets the margins on both sheets.
- The [page visibility test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-visibility-hidden-001-print.html) compares a hidden page border in the test PDF with a transparent border in the reference PDF. The sentence must appear in the same position in both PDFs.
- Five cover page rotation. In three, Proof compares the second sheet with a reference that has borders on different edges. In the other two, only the rotated sheet should differ from the reference. A black border is cyan on that sheet.
- 1 covers print media queries.
- The [facing pages test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-left-right-001-print.html) uses different margins on its left and right pages. Its WPT reference clips four yellow squares with `overflow: clip` and positions them with block margins.
- In [another background test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-box-001-print.html), the sheet stays yellow across the 100-pixel margins of `body`. The test sets the background on `@page`. The reference sets it on `body`.
- In the [page background test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-box-006-print.html), the `body` background is yellow on both sheets. The margins are white on the first sheet and blue on the second. In the WPT reference, a blue `flow-root` block keeps the yellow block's top and bottom margins inside the blue background.
- In the [background clipping test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-background-004-print.html), each of three named pages has a different `background-clip` value. The yellow background should extend to the edge of each sheet. In the WPT reference, the three black borders have 50-pixel margins on each block.
- 1 comparison checks [page padding](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-box-007-print.html). The test uses percentage padding to position a yellow rectangle. The reference uses four different border widths to place it in the same spot.
- In 1 test for [page outlines](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-box-010-print.html), the page has a green outline at the edge of the sheet. In the reference, a block has a green border and enough padding to put the text in the same position.
- In one test for [page borders](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-box-011-print.html), the sheet remains visible even with `display: none` in `@page`. In the reference, `body` has the same black border.

In the CSS Media Queries test, the upstream input would hide its message if `(scripting)` matched. Galley does not match `(scripting)`. The unchanged reference uses `<noscript>`. Both pages show `Script is disabled`.

The 64 CSS Custom Properties tests include declarations and references. In 62 cases, the reference is a green paragraph. One test generates a prefix from two strings. Another test reverses two border shorthands to check which style takes precedence.

The CSS Conditional Rules tests check declaration and selector queries, nested groups, and how parsing resumes after an invalid query. Each test must print green boxes without any red. PHPUnit also runs 52 queries from three WPT files. Six results differ from browser expectations because Galley lacks `@import`, `@swash`, `@starting-style`, flex layout and OpenType support.

PHPUnit checks 176 width and height queries and 39 aspect ratio queries from the [WPT media query suite](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/mediaqueries/test_media_queries.html). These totals include the legacy `device-` forms. PHPUnit also checks ten [aspect ratio examples](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/mediaqueries) with the media type changed from `screen` to `print`.

PHPUnit checks 26 [viewport unit queries](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-values/viewport-units-media-queries.html) and eight [container unit queries](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-conditional/container-queries/container-units-media-queries.html) from Web Platform Tests (WPT). To match the WPT test frame, PHPUnit uses paper 200 pixels wide and 100 pixels high with no margins for all 34 cases.

PHPUnit also checks 18 examples of valid and invalid media query syntax. In 12 other cases, it checks whether grouped conditions match. In the browser tests, `(height)` is false because the iframe has zero height. A sheet of paper must have a positive height. Galley tests `(height = 0)` on paper to get the same result.

PHPUnit checks 123 more examples from the WPT media query suite. They cover color, resolution, page overflow, display updates and input devices. Galley accepts negative resolution limits as valid under [Media Queries Level 4](https://www.w3.org/TR/mediaqueries-4/#mq-range-context). In the WPT version in this repository, those limits are invalid.

Cases for `rebeccapurple`, the four hex formats, RGB, HSL, HWB, Lab, Oklab, LCH, OKLCH, `light-dark()`, `currentColor`, system colors and all ten predefined `color()` names appear in the 181 [CSS Color tests](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-color). Three pairs contain `rgb()` and `rgba()` backgrounds with the same alpha values written in different ways. Most references use six-digit hex values. Three HSL cases outside the sRGB gamut use `color(srgb …)` references, and five HWB cases use hex or RGB references. The two `light-dark()` tests use a 100-pixel green square as their reference, while the two `currentColor` tests use a separate 192-pixel green square as their reference. In each of the 23 alias cases, a deprecated system color is compared with its replacement. The tests use five `color-mix()` pairs for inherited backgrounds, inherited text, nested mixes, and LCH percentages.

The [CSS Text test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-text/text-align/text-align-006.html) checks that `text-align: start` places "Filler Text" at the left edge of a blue box.

PHPUnit checks 45 [CSS Text parsing examples](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-text/parsing) for `text-align`, `text-align-all`, `text-align-last` and `text-justify`. Proof compares the positions of the letters in `A B C` and `ABC` with those of three page labels. In `A B C`, the extra space is between words. In `ABC`, it is between characters. The labels are at the left edge, center and right edge of the top margin.

PHPUnit checks the same 101 [WPT parsing examples](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-text-decor/parsing) for `text-decoration` and `text-decoration-line` on ordinary text and in page margin boxes. In both contexts, Galley accepts all 84 valid examples and rejects all 17 invalid examples.

Proof compares a two-page sample with a reference that uses block borders at the same positions as the underline and overline.

For `text-indent`, PHPUnit runs all 14 valid and seven invalid [CSS Text parsing examples](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-text/parsing) in paragraphs, page rules, and margin boxes. It also uses Courier to test all eight combinations of line breaks and indentation in the [WPT indentation test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-text/text-indent/text-indent-each-line-hanging.html).

PHPUnit checks how Galley parses `letter-spacing` and `word-spacing` using 25 [WPT parsing examples](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-text/parsing). In Galley, all 18 valid examples are accepted, and all seven invalid examples are rejected.

Each of the six WPT parsing examples for `hyphens` has a PHPUnit check. Galley accepts `manual` and `none`. The valid `auto` value is rejected because Galley has no hyphenation dictionaries. Galley rejects the three invalid examples.

The PHPUnit tests cover 12 WPT parsing examples for `hyphenate-character`. Four of the five valid values parse successfully, and all seven invalid values are rejected. The Canadian syllabics example is the one unsupported valid case and appears fourth in the WPT file. The built-in fonts lack a glyph for it.

PHPUnit checks how Galley parses `line-break` in ten [WPT parsing examples](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-text/parsing). Galley supports `auto` and `anywhere` on blocks. Its parser rejects `loose`, `normal`, `strict` and the values in all five invalid examples. PHPUnit also checks the text and line breaks in nine [WPT wrapping examples](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-text/line-break).

The PHPUnit suite covers 27 cases from Web Platform Tests (WPT) for `white-space` and `white-space-collapse`. Galley accepts all 15 valid cases, including all six `white-space` values. It rejects all 12 invalid cases. PHPUnit also checks how Galley lays out the [two spans in the WPT pre-line test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-text/white-space/pre-line-051.html). After the newline at the end of the first span, Galley starts the second span on a new line and discards its leading space.

PHPUnit checks all nine WPT parsing examples for `tab-size`. All nine tests pass. Galley accepts the five valid declarations and rejects the four invalid declarations. Three more examples cover tab stops set with a number, a length and a CSS rule on a span.

PHPUnit checks all 38 WPT parsing examples for `text-transform`. Galley supports four of the 19 valid values and rejects all 19 invalid values. PHPUnit also checks the [six WPT capitalization examples](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-text/text-transform/text-transform-capitalize-036.html), including one where a span starts in the middle of a word.

In the [CSS Logical Properties test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-logical/cascading-001.html), one rule sets `inline-size` and the other sets `width`. Proof checks that Galley uses the value from the rule with the ID selector, which has higher specificity than the class selector.

Eight [CSS Selectors tests](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/selectors/selectors-4) check how `:lang()` matches the document language and the language of individual `<span>` elements.

- In one test, `:lang()` matches the document language and turns all the text green.
- In five tests, `:lang()` matches individual spans and turns their text from red to green.
- In two tests, `:lang()` doesn't match, so the text stays green.

The ninth CSS Selectors test covers whitespace around the argument to `:dir()`. All three squares must turn green. PHPUnit runs 29 selector queries and 22 automatic direction cases from two additional WPT files without JavaScript. PHPUnit also checks 26 WPT `:dir()` assertions for `<bdi>` with changes to its text and `dir` attribute.

PHPUnit runs all three assertions from the WPT [specificity test for `:is()`](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/selectors/is-specificity.html). It checks that the target element is 30 pixels wide and 20 pixels high and has a font size of 10 pixels.

PHPUnit compares the border coordinates of all 16 margin boxes with the expected positions in four [CSS Page tests](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/margin-boxes). The original reference layouts use Grid and Flexbox.

Proof rejects comparisons between two blank documents, so PHPUnit checks the [hidden root test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/root-element-display-none-print.html) and its reference separately. Each must produce exactly one blank page.

The five [HTML tests](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/html/editing/the-hidden-attribute) check which paragraphs Galley hides by default and when CSS can override `hidden`.

PHPUnit checks that the default `<hr>` styles match the WPT reference for `display: block`, gray color, 1-pixel border widths and automatic horizontal margins. Galley uses solid borders and zero vertical margins.

The PHPUnit tests check how Galley parses heading selectors in all 28 [WPT examples](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/selectors/parsing/parse-heading.html). They use two more WPT files to check which elements each selector matches.

The PHPUnit tests include 29 parsing examples and 25 computed values from the [WPT overflow tests](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-overflow/parsing). Galley accepts all 48 valid examples, including 14 calculations, and rejects all six invalid declarations.

Another 17 pairs have a WPT test file and a local reference file. Both files are local in the remaining 307 pairs. The WPT files and their [upstream license](proof/wpt/LICENSE.md) are in `proof/wpt/`.

PHPUnit uses the unmodified inputs from [case 001](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/margin-boxes/dimensions-001-print.html) and [case 002](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/margin-boxes/dimensions-002-print.html) to check that the borders and text are in the expected positions along each page edge. Both reference files use Flexbox.

PHPUnit checks all six labels in [CSS Page test 011](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/margin-boxes/dimensions-011-print.html). It adjusts the spacing in Courier to match the width of each label in Ahem. It then compares the dimensions of each background with those in the Grid and Flexbox reference.

The PHPUnit test covers the boxes along the top and right edges in the [WPT margin box test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/margin-boxes/dimensions-012-print.html). It uses Courier with glyph spacing adjusted to match Ahem. On the right edge, it combines two lines into one with twice the line height. The test skips the corner box because its size depends on `fit-content`.

PHPUnit checks the position of each of the 16 letters in the WPT [margin box alignment test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/margin-boxes/alignment-001-print.html). In an in-memory copy of the test, PHPUnit sets the root font size to `20px`. At that size, the computed value of the original `font-size: 0.7em` in `@page` is exactly `14px`. Galley prints the letters in Courier.

PHPUnit checks how Galley parses `display` in 163 cases from the [Web Platform Tests](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-display/parsing). These cases and the margin box alignment check run separately from Proof.

The [empty margin box test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/margin-boxes/dimensions-010-print.html) checks how much space each box occupies when it contains only an empty string or a nonbreaking space. In the local reference, block backgrounds and borders reproduce the colored areas of the WPT reference's Grid and Flexbox layout.

In [margin box test 001](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/margin-boxes/content-001-print.html), `content: ""` should generate the yellow `@bottom-left` box. The top-left corner has no `content` declaration. The two bottom corners have `content: none` and `content: normal`. Each corner box would have a red background if generated. Galley should omit all three, so no red should appear on the page.

The upstream reference uses floats. To keep the comparison independent of float layout, the local reference uses a tab to position the two `PASS` labels 100px apart and a hot pink border to color the left half of the header.

The [margin box quotation test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/margin-boxes/content-002-print.html) generates straight double and single quotation marks in the header and square brackets and braces in the footer. The local reference uses literal text for both lines.

In the [page background test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-box-002-print.html), Galley paints translucent red over a blue sheet. The local reference uses a full-height translucent red block over a blue body. In the [page selector test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-box-005-print.html), `:first` takes precedence over `:right` on the first sheet. The local reference uses a fixed-size block on each sheet. The background and dotted border colors vary across the three sheets. The text stays black throughout.

The WPT cases for automatic page margins cover [a fixed printable area](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-margin-auto-print.html) and [a mix of automatic and fixed margins](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/page-margin-auto-and-non-zero-print.html). Each input has six named pages. The WPT references position the yellow blocks with Flexbox. Proof compares the original inputs with local references that position the blocks with fixed pixel margins.

Proof compares nine unmodified [page counter tests from WPT](https://github.com/web-platform-tests/wpt/tree/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-page/margin-boxes) against local references. Galley does not support the CSS Grid layout in the WPT references. The local references use fixed-height blocks and literal page numbers. In tests 010 to 012, a counter starts at 10 on the root element. A reset can mask that counter for one page or a single margin box. Test 013 includes declarations for `pages` on the document element, the page and the margin boxes. The header and footer still show `4` on each of the four sheets.

The upstream reference for the [`text-align: end` test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-text/text-align/text-align-007.html) uses `direction: rtl`. Galley doesn't support right-to-left text, so Proof uses a local reference. In that reference, 314 pixels of left padding place "Filler Text" at the box's right edge.

In the [viewport units test](https://github.com/web-platform-tests/wpt/blob/d581171fe9abf74946bfce26e7ca9320bbd99040/css/css-values/viewport-units-001-print.html), a box with a one-pixel border fills the printable area of one page. The WPT reference puts a one-pixel border on `html` and sets its width and height to `100%`. Both boxes should fill the printable area on one sheet.

| Tests | Initial font in Proof |
| --- | --- |
| Web Platform Tests | Times-Roman |
| Files directly in `proof/fixtures/` | Courier |
| Files in `proof/fixtures/a4/` | Courier |
| Files in `proof/fixtures/helvetica/` | Helvetica |

You can override the initial font by setting `font-family` on the root element.

In the print media query test, a sentence must fit on one line in a block four inches wide. In Courier, the last word wraps onto a second line.

## Documentation

[Build the documentation site locally](docs/README.md). You can generate PDFs with Galley without installing Node.js.
