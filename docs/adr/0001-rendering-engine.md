# ADR 0001 — Rendering engine selection

- Status: accepted
- Date: 2026-12-14
- Deciders: package maintainers

## Context

`laravel-native-pdf-php` must render (a) existing Blade/HTML templates and (b) very
large tabular reports, faster and with less memory than DomPDF, without
Chromium, Node.js or wkhtmltopdf, from precompiled binaries for Linux and macOS
(x86_64 and ARM64).

## Candidates and evidence

All numbers below were **measured** on one machine (Apple M-series, 8 cores,
8 GB RAM, macOS 26, arm64) with the scripts in `research/` (prototypes in
`research/engine-eval`, `research/gpdf-eval`, `research/dompdf`). These are
single-run Phase 1 numbers; the package's reproducible suite (`benchmarks/`)
supersedes them for performance claims. Time is wall-clock including process
start. RSS is the process's peak resident set (`/usr/bin/time -l`).
"rows ok" means every row id appeared exactly once (checked with pypdf and
PyMuPDF text extraction).

Document: one HTML `<table>` with a repeated `<thead>`, 40 rows per target page.

| Engine (version) | Lang | HTML/CSS | 100 pages (4,000 rows) | 500 pages (20,000 rows) | 1,000 pages (40,000 rows) |
|---|---|---|---|---|---|
| **Fulgur 0.41** (Blitz + Taffy + Parley + Krilla) | Rust | yes, browser-grade CSS engine (Stylo) | 0.39 s, 174 MB, rows ok | 4.2 s, 726 MB, rows ok | 26.3 s, 1,045 MB, **7,234 rows missing** (see below) |
| IronPress 1.7 | Rust | yes, own layout engine | 17.8 s, 421 MB, rows ok | not run | not run |
| wkhtmltopdf 0.12.6 (reference) | C++/QtWebKit | yes (old WebKit) | 1.7 s, 61 MB, rows ok | 14.2 s, 162 MB, rows ok | 40.4 s, 271 MB, rows ok |
| DomPDF 3.1.6 (baseline) | PHP | yes, CSS 2.1 subset | 55.5 s, 831 MB, rows ok | not run (too slow) | not run |

Invoice (1 page): Fulgur 24.7 MB / ~0.05 s warm; IronPress 310 MB / 2.7 s;
wkhtmltopdf 38 MB / 0.7 s warm; DomPDF 39 MB / 0.26 s.

Table-only writers (no HTML), 5,000 pages / 200,000 rows:

| Library (version) | Lang | Time | Peak RSS | Output |
|---|---|---|---|---|
| **Krilla 0.8** (prototype: shaped text, per-page drawing) | Rust | 9.0 s | 33 MB | 9.0 MB, 5,000 pages, rows ok |
| gpdf 1.0.20 | Go | 7.4 s | 1,451 MB | 86.6 MB |

Evaluated without benchmarking:

- **printpdf 0.13** (Rust, MIT): HTML support goes through an XHTML parser
  (`xmlparser`) and is labelled experimental by its author. Blade output is
  rarely well-formed XML, so it would need an HTML→XHTML pass. Not prototyped.
- **GoMPDF** (Go, Apache-2.0): MVP HTML subset, no flexbox or grid, and only
  the core PDF fonts (no custom Unicode fonts). Disqualified for Unicode.
- **gpdf**: programmatic builder only (no HTML). It needs every row in memory
  before `Generate()`, which is where its measured 1.45 GB peak comes from.

### Findings that shaped the decision

1. **Fulgur is the only native candidate whose HTML/CSS fidelity and speed beat
   both DomPDF and wkhtmltopdf.** It uses Mozilla's Stylo for CSS, Taffy for
   flex/grid/table layout and Krilla for PDF output. It supports `@page`, margin
   boxes, `counter(page)` and `counter(pages)`, `break-*`, repeated `<thead>`,
   SVG, font subsetting, and an offline-by-design resource model.
2. **Fulgur silently loses table rows past 32,766 in a single table.** All rows
   after id 32,766 were drawn on top of each other on the last page (text still
   present in the stream, but visually lost). This is consistent with 16-bit
   grid line numbers in the layout stack. `native-pdf` therefore refuses any
   single HTML table over 32,000 rows with an actionable error that points to
   the table mode.
3. **Fulgur's memory grows ~1.3–1.5 MB per page** (it lays out the whole
   document before writing). That is fine for invoices and reports of tens to
   a few hundred pages, but not for 5,000-page exports.
4. **Fulgur 0.41 draws no text at all** when host fonts are disabled and the CSS
   uses a generic family (`sans-serif`), an unknown family (`Arial`), or no
   `font-family`. Measured: empty text layer. Fixed with a ~40-line vendored
   patch (see `native/vendor/README.md`).
5. **Fulgur 0.41 loads `<img>` images only from an in-memory bundle.**
   Relative paths, `file://` and `data:` URIs render nothing. `native-pdf`
   adds a resolver that registers those images, confined to the asset base
   path, with size and pixel caps.
6. **Krilla (the same PDF backend Fulgur uses) is excellent for streaming
   tables.** A prototype drew 200,000 rows in 33 MB because each page is
   serialised and compressed as soon as it is finished. Krilla still assembles
   the final file in memory, so memory grows with the *compressed output*
   (the shipped renderer: about 12 KB of RSS per page, of which about 2.7 KB is
   compressed output; 70 MB at 4,762 pages), not with the data.
7. Rust was not assumed faster: gpdf (Go) was faster than the Krilla prototype
   on the table workload (7.4 s vs 9.0 s) but used 44× more memory. Memory was
   the primary objective.

## Decision

One Rust CLI binary, `native-pdf`, with two subcommands:

- `html`: **Fulgur 0.41** (pinned exactly; 0.x minors are breaking), plus
  the vendored generic-font patch, bundled Noto Sans fonts, an image resolver,
  a guard against single tables over 32,000 rows, and process-level resource
  limits.
- `table`: a purpose-built streaming table renderer on **Krilla 0.7** (the
  version Fulgur links, so only one copy is shipped). It reads NDJSON rows from
  stdin, shapes text with rustybuzz, wraps lines per UAX #14, repeats the
  header on every page and writes each page as soon as it fills.

Integration is a CLI process driven from PHP with `proc_open` (array argv, no
shell). Writes to stdin use backpressure, so PHP memory stays flat while it
streams rows from generators or Eloquent cursors.

### Rejected options

- **Build an HTML/CSS engine from scratch**: unnecessary. Fulgur exists, is
  MIT/Apache-2.0, and is active (41 minor releases since 2026-03; last push
  2026-12-14 at evaluation time).
- **IronPress**: 45× slower than Fulgur on the 100-page table and 300+ MB even
  for one page.
- **PHP FFI / persistent worker**: deferred. Measured median: 3.6 ms to run
  `native-pdf version`, 5.6 ms for a complete tiny HTML render (Apple
  Silicon). The process boundary is not the bottleneck. Revisit only with
  benchmark evidence (see "Roadmap" in README).
- **Go (gpdf) for tables**: lower memory efficiency, and it would add a
  second toolchain and binary.

## Consequences

- One ~13 MB static binary per platform. No runtime dependencies and no
  system fonts needed.
- HTML fidelity is bounded by Fulgur/Blitz. Unsupported features are listed in
  `docs/html-support.md`. We do not claim browser parity.
- We maintain a small vendored patch to `fulgur-blitz` until upstream exposes
  generic-family configuration. Each Fulgur upgrade requires re-applying it and
  re-running `tests/` (font, image, row-count tests catch regressions).
- Table mode has its own (deliberately small) styling model, not CSS.
- Krilla buffers the compressed PDF. Table mode is **not** described as true
  streaming output. `limits.max_output_bytes` and `limits.max_pages` bound it.

## Upstream follow-ups (to file)

1. Fulgur: rows beyond 32,766 in one table overlap on the last page.
2. Fulgur: generic font families are unresolvable with `system_fonts(false)`.
3. Fulgur: `<img src>` relative paths / `data:` URIs are not loaded.
