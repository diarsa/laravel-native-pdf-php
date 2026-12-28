# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project
uses [Semantic Versioning](https://semver.org/). The PHP package and the
native binary share one version number. Each package release pins the
checksums of exactly one binary release.

## [Unreleased]

### Added
- Table mode: `before()` and `after()` place blocks above the table on page 1
  (e.g. a letterhead) and below the last row (e.g. totals, signatures). A block
  is an `HtmlPdf` (embedded as vectors) or a PDF/PNG/JPEG file inside
  `assets.allowed_paths`. Uses krilla's `pdf` feature (hayro-write).

### Fixed
- Table mode drew no rule above the table, because rows draw only their
  bottom rule. With a light `headerStyle()` background, the column header had
  no top edge on any page. The top edge is now drawn on every page (above the
  header, or above the first row when the header does not repeat), unless
  `borders('none')`.

## [0.1.1] - 2026-12-15

### Fixed
- First release with prebuilt native binaries and pinned SHA-256 checksums, so
  `php artisan native-pdf:install` now works. Version 0.1.0 shipped without
  binaries or checksums and cannot be installed: use 0.1.1 or later.

### Changed
- Package renamed to `diarsa/laravel-native-pdf-php`; download URLs, docs and
  PDF producer metadata use the new name.
- README rewritten as a short beginner-friendly guide. The full reference moved
  to `docs/guide.md`, and the benchmark tables to `docs/benchmark-results.md`.

## [0.1.0] - 2026-12-14

### Added
- `native-pdf` Rust binary with two modes:
  - `html`: Fulgur 0.41 (Blitz/Stylo/Taffy/Krilla), offline by design, plus bundled Noto Sans fonts.
  - `table`: streaming NDJSON table renderer on Krilla, with header repetition, sections, page breaks, header and footer bands, and zebra rows.
- Laravel integration: `Pdf` facade, `loadView`, `loadHtml`, `loadFile`, `table()`, and the output methods `save`, `download`, `inline`, `stream`, `output` (plus `disk()` for any filesystem disk).
- Rows from any iterable, `LazyCollection`, generator, `cursor()`, or `rowsFromQuery()` (`lazyById`). PHP memory stays flat while rows stream.
- Security: no remote loading, assets confined to allow-listed directories, image size and pixel caps checked before decoding, input/output/page limits, timeouts enforced by both PHP and the binary, `RLIMIT_AS`/`RLIMIT_CPU`, host-wide concurrency slots, parent-death detection, `O_EXCL` output files, and a minimal child environment.
- `native-pdf:install` (SHA-256 verified against pinned checksums), `native-pdf:doctor`, and `native-pdf:benchmark`.
- Reproducible benchmark suite (`benchmarks/`) and engine evaluation (`research/`, ADR 0001).

### Fixed (in vendored dependencies)
- Fulgur 0.41 drew no text for generic or unknown `font-family` values when system fonts are disabled. Fixed by a vendored `fulgur-blitz` patch.
- Fulgur 0.41 did not load `<img>` from relative paths, `file://` or `data:` URIs. These are now resolved by `native-pdf`.

### Known limitations
- See `docs/html-support.md`. Notable items: no `@font-face` (register fonts through config instead), no `border-collapse: collapse`, and single HTML tables are limited to 32,000 rows (use table mode for more).
- Table mode keeps the compressed PDF in memory until it finishes (measured about 12 KB of renderer memory per page). It is not true streaming output.
- `max_memory_mb` (`RLIMIT_AS`) is enforced on Linux only.
