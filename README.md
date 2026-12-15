# laravel-native-pdf

Fast, memory-efficient PDF generation for Laravel, rendered by a native Rust
binary. No Chromium, no Node.js, no wkhtmltopdf, no system fonts.

- **HTML / Blade mode**: your existing views, rendered by
  [Fulgur](https://github.com/fulgur-rs/fulgur) (Mozilla's Stylo CSS engine,
  Taffy layout). It handles flexbox, grid, `@page`, repeated table headers,
  page counters, SVG and Unicode fonts.
- **Large-dataset table mode**: hundreds of thousands of rows streamed from a
  generator, `LazyCollection` or Eloquent `lazyById()`. PHP memory stays flat,
  and the renderer uses tens of MB even for thousands of pages.
- **Secure by default**: nothing is ever fetched over the network. Assets are
  confined to allow-listed directories, every resource has a limit, and
  binaries are verified with SHA-256 checksums pinned in this package.

> **Status: 0.1.x, early release.** Everything below is implemented and
> tested unless marked *planned*. Expect API changes before 1.0.

## Benchmarks

Every number below is measured and reproducible (`benchmarks/`). Every
output was text-extracted to check that no row was lost, duplicated or
reordered. Rows marked "p" give pages produced: wkhtmltopdf shrinks content,
so it makes fewer pages from the same HTML.

Measured 2026-12-14 on macOS-26.5.1-arm64-arm-64bit-Mach-O (8 CPUs) · PHP 8.5.12 · native-pdf 0.1.0 (fulgur 0.41.0, krilla 0.7) · 2 renderer threads.

Cell = median warm wall time · peak memory (PHP + renderer process) · pages produced.

| Engine | invoice | table_10 | table_100 | table_500 | table_1000 | table_5000 |
|---|---|---|---|---|---|---|
| native-pdf table mode | — | 0.12 s · 47 MB · 10 p | 0.21 s · 53 MB · 96 p | 0.68 s · 56 MB · 477 p | 1.29 s · 63 MB · 953 p | 6.14 s · 105 MB · 4762 p |
| native-pdf HTML mode | 0.10 s · 59 MB · 1 p | 0.13 s · 72 MB · 10 p | 0.47 s · 206 MB · 96 p | 4.09 s · 753 MB · 477 p | refused (>32k rows in one `<table>`) | refused (>32k rows in one `<table>`) |
| DomPDF 3.1 | 0.12 s · 40 MB · 1 p | 0.92 s · 86 MB · 10 p | 38.83 s · 1304 MB · 96 p | timeout (>300s) | — | — |
| wkhtmltopdf 0.12.6 | 0.56 s · 42 MB · 1 p | 0.82 s · 44 MB · 7 p | 1.58 s · 67 MB · 64 p | 12.78 s · 171 MB · 317 p | 42.65 s · 288 MB · 634 p | timeout (>300s) |
| Chromium (headless) | 0.91 s · 211 MB · 1 p | 0.80 s · 223 MB · 10 p | 1.76 s · 521 MB · 91 p | 12.91 s · 1074 MB · 455 p | 37.78 s · 1191 MB · 910 p | failed (no PDF written) |

| Engine | report_1 | report_10 | report_100 | report_500 | report_1000 |
|---|---|---|---|---|---|
| native-pdf HTML mode | 0.15 s · 62 MB · 1 p | 0.13 s · 70 MB · 10 p | 0.28 s · 147 MB · 100 p | 1.13 s · 474 MB · 500 p | 2.47 s · 836 MB · 1000 p |
| DomPDF 3.1 | 0.13 s · 41 MB · 1 p | 0.48 s · 58 MB · 10 p | 6.18 s · 204 MB · 100 p | 83.45 s · 757 MB · 500 p | timeout (>300s) |
| wkhtmltopdf 0.12.6 | 1.71 s · 51 MB · 1 p | 1.53 s · 55 MB · 8 p | 2.16 s · 71 MB · 80 p | 14.47 s · 131 MB · 400 p | 10.61 s · 217 MB · 800 p |
| Chromium (headless) | 0.83 s · 208 MB · 1 p | 0.70 s · 216 MB · 10 p | 1.24 s · 350 MB · 100 p | 6.97 s · 1165 MB · 500 p | 12.57 s · 1024 MB · 1000 p |

Throughput, one-page invoice (documents per second):

| Engine | 1 parallel | 2 parallel | 4 parallel | 8 parallel |
|---|---|---|---|---|
| native-pdf HTML mode | 7.62 | 15.01 | 29.74 | 38.76 |
| DomPDF 3.1 | 7.58 | 13.78 | 26.28 | 38.53 |
| wkhtmltopdf 0.12.6 | 1.45 | 3.33 | 5.67 | 9.57 |

What this shows (and what it does not):

- **Large tables: table mode is the clear winner.** 4,762 pages
  (200,000 rows) take 6.1 s and about 105 MB in total. No other engine
  finished that document: wkhtmltopdf and DomPDF timed out after 300 s, and
  Chromium exited without writing a PDF.
- **HTML mode is the fastest HTML engine at every size tested from 10 pages
  up**: 4–80× faster than DomPDF, and 3–13× faster than wkhtmltopdf and
  Chromium.
- **HTML mode memory grows with the document** (about 0.8–1.6 MB per page).
  For long documents wkhtmltopdf uses less memory (171 MB against 753 MB at
  ~500 table pages), while Chromium and DomPDF use more. Use table mode for
  big tabular exports.
- **One-page documents: no meaningful win over DomPDF.** For the invoice,
  DomPDF is as fast (0.12 s vs 0.10 s) and throughput is equal (~38 docs/s at
  8 parallel). native-pdf's total is ~20 MB higher because the renderer is a
  second process. Switch for templates DomPDF renders wrongly or slowly, for
  long documents, or for large datasets, not for speed on one-page PDFs.
- The tables above come from one machine (Apple Silicon laptop, macOS).

### Linux, Docker container limited to 512 MB

`docker run --memory=512m --memory-swap=512m --cpus=2`, Docker Desktop
Linux VM (arm64), image `benchmarks/docker/Dockerfile`, 2 runs per cell.

Measured 2026-12-14 on Linux-7.0.12-linuxkit-aarch64-with-glibc2.36 (3 CPUs) · PHP 8.4.28 · native-pdf 0.1.0 (fulgur 0.41.0, krilla 0.7) · 2 renderer threads.

Cell = median warm wall time · peak memory (PHP + renderer process) · pages produced.

| Engine | invoice | table_10 | table_100 | table_500 | table_1000 | table_5000 |
|---|---|---|---|---|---|---|
| native-pdf table mode | — | 0.07 s · 59 MB · 10 p | 0.23 s · 60 MB · 96 p | 2.03 s · 67 MB · 477 p | 2.42 s · 69 MB · 953 p | 5.71 s · 104 MB · 4762 p |
| native-pdf HTML mode | 0.06 s · 60 MB · 1 p | 0.11 s · 68 MB · 10 p | 0.93 s · 190 MB · 96 p | killed (container memory limit) | killed (container memory limit) | killed (container memory limit) |
| DomPDF 3.1 | 0.06 s · 33 MB · 1 p | 2.80 s · 80 MB · 10 p | out of memory (killed) | out of memory (killed) | out of memory (killed) | out of memory (killed) |
| wkhtmltopdf 0.12.6 | 0.28 s · 70 MB · 1 p | 0.78 s · 73 MB · 7 p | 0.95 s · 107 MB · 69 p | 7.30 s · 217 MB · 342 p | 6.23 s · 358 MB · 683 p ⚠ 1 rows duplicated | out of memory (killed) |
| Chromium (headless) | 1.29 s · 219 MB · 1 p | 7.25 s · 234 MB · 10 p | failed (no PDF written) | failed (no PDF written) | timeout (>180s) | not run (smaller doc timed out) |

| Engine | report_1 | report_10 | report_100 | report_500 | report_1000 |
|---|---|---|---|---|---|
| native-pdf HTML mode | — | 0.05 s · 79 MB · 10 p | 0.22 s · 152 MB · 100 p | — | — |
| DomPDF 3.1 | — | 0.26 s · 52 MB · 10 p | 3.82 s · 205 MB · 100 p | — | — |
| wkhtmltopdf 0.12.6 | — | 0.40 s · 94 MB · 11 p | 1.25 s · 110 MB · 101 p | — | — |
| Chromium (headless) | — | 1.07 s · 230 MB · 10 p | 2.76 s · 235 MB · 100 p | — | — |

- Only table mode completed every table document inside 512 MB. DomPDF
  was OOM-killed from 100 pages up. Chromium wrote no PDF from 100 pages up.
- HTML mode was killed by the container from table_500 up, because
  `max_memory_mb` defaults to 1024 MB, which is above the container limit.
  Set `NATIVE_PDF_MAX_MEMORY_MB` below the container limit (e.g. 400). The
  renderer then fails cleanly with `LimitExceededException` instead of being
  OOM-killed. Use `Pdf::table()` for big tables.
- wkhtmltopdf duplicated one row at a page break in table_1000.
- A 1 GB run is not included yet.

## Requirements

- PHP 8.2+ (tested on 8.2–8.5) and Laravel 11, 12 or 13
- `proc_open` enabled
- Linux x86_64 / ARM64 (glibc 2.28+: Debian 10+, Ubuntu 20.04+, RHEL 8+,
  Amazon Linux 2023) or macOS 11+ (Intel / Apple Silicon)
- Alpine/musl is not supported yet (*planned*)

## Installation

```bash
composer require diarsa/laravel-native-pdf
php artisan native-pdf:install     # downloads + verifies the binary for this platform
php artisan native-pdf:doctor      # checks binary, checksum, directories, test renders
php artisan vendor:publish --tag=native-pdf-config   # optional
```

`native-pdf:install` downloads only over HTTPS and refuses any binary whose
SHA-256 differs from `resources/binaries.json`. That checksum list ships
inside the Composer package, so a compromised download host cannot swap the
binary. Run it during your image build or deploy, not at request time. See
`docker/Dockerfile.example`.

Building from source (needs Rust 1.89+):

```bash
(cd vendor/diarsa/laravel-native-pdf-php/native && cargo build --release)
php artisan native-pdf:install --from-file=vendor/diarsa/laravel-native-pdf-php/native/target/release/native-pdf --allow-unverified
```

## HTML and Blade

```php
use NativePdf\Facades\Pdf;

// Download
return Pdf::loadView('invoices.show', ['invoice' => $invoice])
    ->setPaper('a4')                 // a3, a4, a5, letter, legal, [210, 297] mm, or DomPDF-style [0, 0, w, h] points
    ->download('invoice.pdf');

// Or: ->inline(), ->stream(), ->save($path), ->disk('s3')->save('invoices/1.pdf'), ->output()
Pdf::loadHtml('<h1>Hello</h1>')->setPaper('letter', 'landscape')->save(storage_path('app/hello.pdf'));

// Responsable: return the builder from a controller to display it inline
return Pdf::loadView('report');
```

Options: `margins(top, right, bottom, left)` in mm, `title()`, `author()`,
`basePath()` (for relative asset paths; defaults to `public/`),
`stylesheet($path)`, `font($path)`, `cancelWhen(fn () => ...)`.

### Headers, footers and page numbers

Use CSS paged media. It works in HTML mode with no PHP API:

```html
<style>
  @page {
    size: A4;
    margin: 20mm 15mm;
    @top-right    { content: "ACME Ltd. — Confidential"; font-size: 8pt; }
    @bottom-center { content: "Page " counter(page) " of " counter(pages); font-size: 8pt; }
  }
  thead { display: table-header-group; }   /* repeated on every page (the default) */
  .page-break { break-after: page; }
  tr { break-inside: avoid; }
</style>
```

### Images, CSS, fonts

- `<img src="images/logo.png">`, `src="/images/logo.png"`, `{{ asset('images/logo.png') }}`
  (your `APP_URL` is mapped to `public/`) and `data:` URIs all work. PNG,
  JPEG and GIF are supported. Inline `<svg>` is drawn as vectors.
- `<link rel="stylesheet" href="css/pdf.css">` works for files inside the
  base path.
- Fonts: put `.ttf`/`.otf` files in `storage/fonts` (configurable through
  `fonts.directories`) and refer to them by their **family name**. Noto Sans
  (Latin, Greek, Cyrillic) is built in, and `sans-serif`, `serif` and unknown
  families map to it. For CJK, Arabic, Thai and other scripts, add a Noto
  font that covers the script.
- **Not supported**: JavaScript, remote URLs (never fetched), `@font-face`
  (use the fonts directory instead), `border-collapse: collapse`. See
  [docs/html-support.md](docs/html-support.md) for the full list.
  This is not a browser: test your templates.

## Large datasets: table mode

```php
use NativePdf\Facades\Pdf;
use NativePdf\Table\TableRow;

Pdf::table()
    ->columns([
        'Invoice Number',
        ['label' => 'Customer', 'width' => 2],             // relative width
        ['label' => 'Amount', 'align' => 'right'],
        ['label' => 'Status', 'key' => 'status'],          // pick from associative rows
    ])
    ->rowsFromQuery(Invoice::query(), fn (Invoice $i) => [$i->number, $i->customer->name, $i->amount, $i->status])
    ->title('Invoices 2026')
    ->footer(left: 'ACME Ltd.', right: 'Page {page}')
    ->setPaper('a4', 'landscape')
    ->repeatTableHeader()
    ->disk('s3')
    ->save('reports/invoices-2026.pdf');
```

`rows()` accepts any iterable: arrays, generators, `LazyCollection`,
`Model::cursor()`, `->lazyById()`. Rows are encoded and written to the
renderer one by one, with backpressure, so PHP never holds the dataset in
memory. Use `TableRow::section('Q1')`, `TableRow::styled([...], bold: true, background: '#fffbe6')`
and `TableRow::pageBreak()` for structure. Styling options: `fontSize()`,
`lineHeight()`, `padding()`, `zebra()`, `borders('rows'|'grid'|'none')`,
`headerStyle()`, `textColor()`, `fonts([$regular, ...$fallbacks], bold: $boldFont)`.

Cell text wraps (Unicode line breaking), and rows never split across pages.
A row taller than a page raises an error instead of being clipped. If a row
has the wrong number of cells, or contains invalid UTF-8, an
`InvalidInputException` names the row number. Rows are never silently padded
or dropped.

**Memory, honestly:** the renderer compresses each page as soon as it is
full, but Krilla keeps the compressed PDF and per-page bookkeeping in memory
until it writes the file. Measured: about 12 KB of renderer memory per page
(about 2.7 KB of it is the compressed output). Memory grows with the number
of pages, not with the input. This is not true streaming output. A
200,000-row, 4,762-page table peaked at 70 MB in the renderer, plus about
35 MB in PHP.

### HTML or table mode?

| | HTML mode | Table mode |
|---|---|---|
| Input | Blade/HTML + CSS | Columns + rows (iterable) |
| Layout | Full CSS (flex, grid, paged media) | Fixed table styling options |
| Memory | Grows with the document (~0.8–1.6 MB per page measured) | Flat input; ~12 KB per output page |
| Practical size | Up to a few hundred pages; one `<table>` at most 32,000 rows | Hundreds of thousands of rows |
| Header repetition | `<thead>` | `repeatTableHeader()` |

## Output methods and their memory cost

| Method | What happens | PHP memory |
|---|---|---|
| `save($path)` | Renders to a temp file, then moves it into place (same filesystem) or copies it | O(1) |
| `disk('s3')->save($path)` | Renders to a temp file, then `writeStream()` to the disk | O(1) (streamed upload) |
| `download($name)` / `inline($name)` | `BinaryFileResponse` from the temp file, deleted after sending | O(1) |
| `stream($name)` | `StreamedResponse` that reads the temp file in 64 KB chunks | O(1) |
| `output()` | Returns the PDF bytes as a string | **O(PDF size)**: avoid for large documents |
| `render()` | Returns a `RenderResult` (path, pages, bytes, rows, elapsed, native peak RSS, warnings) | O(1) |

The PDF is always written to disk first, never piped back through PHP. Native
memory is reported in `RenderResult::$nativePeakRssBytes`.

## Queues and Octane

- Long renders belong in queued jobs. Set `native-pdf.timeout` below your
  job's `$timeout`.
- Each render is a short-lived child process, so no state leaks between
  requests in Octane, Horizon or queue workers. Running children are killed
  if the worker stops. The binary also exits by itself if its parent dies
  (`PR_SET_PDEATHSIG` on Linux, parent-PID watchdog everywhere).
- `concurrency.max_processes` caps simultaneous renders **per host**, across
  all FPM, Octane and queue processes (`flock` slots). Extra renders wait
  up to `concurrency.wait_timeout`, then throw `ConcurrencyLimitException`.
- PHP's `memory_limit` does not apply to the renderer. Bound it with
  container memory limits, plus `max_memory_mb` (`RLIMIT_AS`, Linux only)
  and `max_cpu_seconds`.
- For cancellable jobs use `->cancelWhen(fn () => Cache::get("cancel:$id"))`.

## Configuration

All keys are documented in [config/native-pdf.php](config/native-pdf.php).
The most important ones:

| Key | Default | Purpose |
|---|---|---|
| `timeout` | 120 s | Wall-clock limit, enforced by PHP and by the binary |
| `max_memory_mb` | 1024 | `RLIMIT_AS` for the renderer (Linux; virtual memory). `null` disables it |
| `threads` | 2 | Rayon worker threads per render |
| `concurrency.max_processes` | 4 | Host-wide simultaneous renders (0 = unlimited) |
| `limits.max_html_bytes` | 20 MB | Rendered HTML size |
| `limits.max_pages` | 20,000 | Pages per document (table mode stops while streaming) |
| `limits.max_output_bytes` | 512 MB | PDF size |
| `limits.max_image_pixels` / `max_image_bytes` | 50 MP / 32 MB | Per image, checked before decoding |
| `assets.base_path` | `public_path()` | Where relative URLs resolve; the document cannot read outside it |
| `assets.allowed_paths` | public, resources, storage/fonts | Where `stylesheet()`, `font()` and `basePath()` may point |
| `fonts.directories` | `storage/fonts` | Fonts loaded for every HTML render |

## Errors

Every exception extends `NativePdf\Exceptions\NativePdfException`:
`BinaryNotFoundException`, `IntegrityException`, `InputTooLargeException`,
`InvalidInputException`, `LimitExceededException`, `AssetDeniedException`,
`RenderTimeoutException`, `RenderCancelledException`,
`ConcurrencyLimitException`, `RenderException`. Messages say what to change,
for example: *"table has 40000 rows; a single HTML table is limited to 32000
rows... Split the table or use Pdf::table() for large datasets."*

If the renderer hits `max_memory_mb` (Linux), you get a
`LimitExceededException` with `errorCode` `memory_limit`. If it is killed
by the OOM killer or a container limit (SIGKILL), you get a
`RenderException` with `exitCode` 137. A failed render never leaves a
partial file behind.

## Artisan commands

| Command | Purpose |
|---|---|
| `native-pdf:install [--from-file=] [--force] [--allow-unverified]` | Install and verify the binary |
| `native-pdf:doctor [--skip-render]` | Platform, binary, checksum, directories, limits, test HTML and table renders |
| `native-pdf:benchmark [--pages=1,10,100] [--modes=html,table] [--dompdf] [--json]` | Measure on your hardware |

## Security

Summary: no network access, no JavaScript, assets confined to allow-listed
directories, image bombs refused before decoding, size/page/time/memory
limits, no shell, a minimal child environment, `O_EXCL` output files, and
binary checksums pinned in the package. Each control and the test that
verifies it is listed in [docs/security.md](docs/security.md).

## Development

```bash
composer install
(cd native && cargo build --release && cargo test --release && cargo clippy --all-targets -- -D warnings)
vendor/bin/phpunit                 # unit + feature tests (needs the binary)
vendor/bin/phpunit --group stress  # 200k rows, parallel workers
tests/native-orphan.sh             # parent-death + native timeout
vendor/bin/phpstan analyse && vendor/bin/pint --test
```

Architecture: [ADR 0001](docs/adr/0001-rendering-engine.md). Benchmarks:
[benchmarks/README.md](benchmarks/README.md).

## Roadmap (not implemented)

- Persistent worker or PHP FFI mode, only if benchmarks show process startup
  matters (measured: 5.6 ms for a complete tiny HTML render)
- Signed release manifest (Ed25519) on top of the pinned checksums
- `{pages}` (total page count) in table-mode header and footer bands
- Image downsampling and JPEG quality settings; WebP
- Alpine/musl and Windows binaries
- Bidirectional (RTL) text in table mode

## License

MIT. The bundled Noto Sans fonts are under the SIL Open Font License 1.1.
Third-party components: [THIRD_PARTY.md](THIRD_PARTY.md).
