# Benchmark results

Full results behind the summary in the [README](../README.md). How to reproduce them: [benchmarks/README.md](../benchmarks/README.md).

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

## Linux, Docker container limited to 512 MB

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

