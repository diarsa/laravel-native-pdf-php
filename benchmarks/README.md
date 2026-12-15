# Benchmarks

Reproducible comparison of `native-pdf` with DomPDF, wkhtmltopdf and
headless Chromium. No number in this repository is estimated. Each one comes
from a JSON file in `results/`, produced by `run.py` on the machine named in
that file's `meta`.

## Run

```bash
pip install -r benchmarks/requirements.txt          # PyMuPDF, used for validation
composer install -d benchmarks/engines               # DomPDF (comparison only)
(cd native && cargo build --release)
python3 benchmarks/fixtures/generate.py               # deterministic fixtures
python3 benchmarks/run.py --docs invoice,table_100,report_10 --repeat 3
python3 benchmarks/run.py --concurrency 1,2,4,8 --engines native-html --docs invoice
```

Linux with memory limits (all engines in one image):

```bash
docker build -f benchmarks/docker/Dockerfile -t npdf-bench .
docker run --rm --memory=512m --memory-swap=512m -v "$PWD/benchmarks/results:/src/benchmarks/results" npdf-bench --label docker-512m
```

## What is measured

| Metric | How |
|---|---|
| `warm_wall_s` | Median wall time of runs 2..n, including process start (and PHP bootstrap for PHP engines) |
| `cold_wall_s` | First run (OS file cache cold for this binary/fonts) |
| `cpu_s` | user + sys of the process tree waited on (`wait4` rusage) |
| `php_peak_mb` | `memory_get_peak_usage(true)` in the PHP process (native-pdf, DomPDF) |
| `native_rss_mb` | Peak RSS of the renderer: from the binary's own `getrusage` for native-pdf; from `wait4` for wkhtmltopdf and Chromium |
| `total_rss_mb` | PHP RSS + native RSS for native-pdf (both processes exist at the same time) |
| `pages`, `bytes` | Of the produced PDF |
| `rows_missing`, `rows_duplicated`, `rows_in_order` | Every fixture row has a unique id `INV-0000001`… The PDF's text is extracted with PyMuPDF and compared with the expected set |

The native-pdf adapter (`engines/native.php`) goes through the package's real
PHP path (`NativeBinaryRenderer`, `ProcessRunner`, row streaming), but skips
the Laravel bootstrap, which is the same for every engine in an app.

## Fixtures

| Document | Content |
|---|---|
| `invoice` | One-page invoice: flexbox header, logo PNG, 15-line table |
| `table_N` | One `<table>` with N×40 rows and a repeated `<thead>` (and the same rows as NDJSON for table mode) |
| `report_N` | N sections of: flexbox KPI cards, inline SVG chart, PNG logo, custom serif font, 25-row table, page break |

## Caveats (read before quoting numbers)

- **Pages differ between engines for the same HTML.** wkhtmltopdf uses
  "smart shrinking" (scales content down), so it produces about ⅔ of the
  pages. Compare `pages` before comparing time.
- **Chromium RSS is the browser main process only.** The renderer and GPU
  child processes are not included, so Chromium's real footprint is higher
  than reported.
- **Custom fonts.** native-pdf receives Noto Serif through `--font`
  (equivalent to the `fonts.directories` config). The other engines load it
  through `@font-face`.
- **DomPDF** runs with `memory_limit=-1` so it can finish. Under a default
  128M or 256M limit it fails on the larger documents.
- **macOS vs Linux.** `RLIMIT_AS` is not enforced on macOS. Run the Docker
  image to reproduce memory-limited behaviour.
- Visual fidelity is not scored automatically. Spot-check the PDFs.
