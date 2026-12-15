# HTML and CSS support (HTML mode)

HTML mode uses [Fulgur](https://github.com/fulgur-rs/fulgur) 0.41 with its
default Blitz backend: Mozilla Stylo for CSS, Taffy for layout, Parley for
text, Krilla for PDF. It is **not a browser**. This page lists what is
verified by this package's tests (✅ tested here), what Fulgur documents as
supported (📄 upstream docs), and what does not work.

Upstream reference: Fulgur `docs/css-support.md` at tag v0.41.0.

## Works

| Feature | Status | Notes |
|---|---|---|
| Blade views, any HTML5 (html5ever parser) | ✅ | Malformed HTML is repaired like a browser would |
| Inline `<style>`, `style=""`, `<link rel="stylesheet">`, `@import` | ✅ | Linked files only from inside the asset base path |
| Extra stylesheets via `->stylesheet($path)` | ✅ | Must be inside `assets.allowed_paths` |
| Block, inline, inline-block, flexbox, grid | 📄 | Flexbox is used by the benchmark fixtures (rendered, not asserted) |
| Tables, repeated `<thead>` on every page | ✅ | Only the first header group repeats |
| Automatic pagination, `break-before/after/inside`, `page-break-*` | ✅ | Orphans/widows 📄 |
| `@page` size and margins, margin boxes, `counter(page)`, `counter(pages)` | ✅ | Use for headers/footers and "Page X of Y" |
| Running elements `position: running()`, `string-set` | 📄 partial | Blitz also paints the running element in the body |
| Page selectors `:first`, `:left`, named pages | 📄 partial | `:right` margin boxes are misplaced upstream |
| Portrait / landscape, named and custom paper sizes | ✅ | `setPaper('a4', 'landscape')`, `[w, h]` in mm, DomPDF-style `[0,0,w,h]` points |
| Images: PNG, JPEG, GIF in `<img>` and CSS `url()` | ✅ | Relative, `/absolute`, `file://` inside the base path, `data:` URIs, and your `APP_URL`/`ASSET_URL` |
| Inline `<svg>` | ✅ | Vector output. External file references inside SVG are stripped |
| Fonts: bundled Noto Sans (Latin, Greek, Cyrillic); TTF/OTF/TTC/WOFF2 from `fonts.directories` | ✅ | Reference by the font's **internal family name** |
| Generic families (`sans-serif`, `serif`, `monospace`) and unknown names (`Arial`) | ✅ | Map to the bundled/registered fonts (vendored patch) |
| Unicode, font subsetting | ✅ | Glyphs outside the fonts you provide render as `.notdef` boxes |
| Colors, backgrounds, borders, `border-radius`, gradients, `opacity`, `transform` | 📄 | |
| `box-shadow` | 📄 partial | No `inset`, no `text-shadow` |
| Multi-column layout | 📄 | |
| Links (`<a href>`), bookmarks from headings | 📄 | |
| `overflow: hidden/clip` | 📄 | Clipping only; does not change pagination |

## Does not work

| Feature | What happens | Workaround |
|---|---|---|
| JavaScript | Never executed | Render data server-side in Blade |
| Remote `http(s)` resources (images, CSS, fonts) | Not fetched (by design); reported as a warning | Use local files, `asset()` with `APP_URL`, or `data:` URIs |
| `@font-face` | Ignored; reported as a warning | Put the font file in `storage/fonts` (or `fonts.directories`) and use its family name |
| `border-collapse: collapse` | Adjacent borders are drawn as with `separate`, so shared edges paint twice | Usually invisible for 1px borders. Otherwise put borders on one side of each cell |
| A single `<table>` with more than 32,000 rows | Refused with `LimitExceededException` (upstream silently overlaps rows past 32,766) | Split the table, or use `Pdf::table()` |
| Nested tables across a page break | The inner table does not split; content overflows | Avoid nesting tables that span pages |
| SVG files in `<img>`/`url()` | Skipped with a warning | Inline the `<svg>` markup |
| WebP / AVIF / BMP images | Skipped with a warning | Convert to PNG or JPEG |
| `text-shadow`, `clip-path`, CSS filters | Not painted | — |
| Vertical writing modes | Not supported in the Blitz backend | — |
| Bold text when the CSS names an unknown family with no generic fallback | Rendered in the regular face | Write `font-family: Arial, sans-serif` or register the named font |
| `<a>` to external URLs being fetched | Links are annotations only; nothing is fetched | — |
| Forms, `<iframe>`, `<video>`, `<canvas>` | Not rendered | — |

## DomPDF migration notes

- `Pdf::loadView()`, `loadHtml()`, `setPaper()`, `download()`, `stream()`,
  `output()` and `save()` behave like `barryvdh/laravel-dompdf`, but `save()`
  returns a `RenderResult` instead of `$this`.
- DomPDF's `isRemoteEnabled` has no equivalent: remote loading is never
  enabled.
- `DejaVu Sans` in DomPDF templates resolves to the bundled Noto Sans unless
  you register DejaVu yourself.
- DomPDF `<script type="text/php">` page scripts are not supported. Use `@page`
  margin boxes with `counter(page)` / `counter(pages)`.
