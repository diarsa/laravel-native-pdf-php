# Security model

Secure by default: nothing in this list needs configuration to be on.
Each row names the test that verifies it.

| Threat | Mitigation | Verified by |
|---|---|---|
| **SSRF / remote loading** | The native engine has no network code path for documents: `http(s)` URLs in `<img>`, `<link>`, `@import`, `url()` are never fetched. They are reported as warnings. | `SecurityTest::test_remote_resources_are_never_fetched` (listening socket gets no connection) |
| **Local file disclosure** | The document can read only inside `assets.base_path` (default `public/`). Paths are canonicalised in Rust; `..`, absolute paths and symlinks that leave the base are rejected. Extra fonts/stylesheets must be in `assets.allowed_paths` (checked in PHP *and* in Rust). | `test_path_traversal_in_link_href_is_not_loaded`, `test_absolute_file_urls_and_import_outside_base_are_ignored`, `test_symlink_escaping_base_path_is_rejected`, `SupportTest::test_asset_resolver_*`, Rust `images::tests::resolve_inside_rejects_traversal` |
| **Path traversal via API** | `basePath()`, `stylesheet()`, `font()` go through `AssetResolver` (realpath + prefix check with separator, so `/allowed-evil` does not match `/allowed`). | `test_stylesheet_and_font_outside_allowed_paths_are_refused`, `test_base_path_outside_allowed_paths_is_refused` |
| **Command injection** | `proc_open` with an argv array and `bypass_shell`; no shell is ever involved. Titles and paths are passed verbatim. | `test_page_breaks_landscape_and_metadata` (title `"; $(rm -rf /)` appears literally in the PDF) |
| **Secrets leaking to the child** | The native process gets a minimal environment (`PATH`, `LC_ALL`, `TMPDIR`, `RAYON_NUM_THREADS`), not `APP_KEY`, DB credentials, etc. | `ProcessRunner::environment()` |
| **Scripts** | Blitz has no JavaScript engine; `<script>` content never runs. | `test_scripts_are_not_executed` |
| **Malicious SVG** | Fulgur strips external `href`s from inline SVG before usvg parses it (usvg would otherwise read files relative to the CWD). SVG files in `<img>` are refused. | `test_svg_external_image_reference_does_not_read_files` |
| **Image decompression bombs** | Image size is checked from the header *before decoding*: default 50 megapixels and 32 MB per file, 256 MB total. Decoders have their own caps (png 64 MiB allocation, zune-jpeg 16384²). | `test_image_dimension_bomb_is_rejected_before_decoding` |
| **Unbounded input** | `limits.max_html_bytes` (20 MB), `limits.max_table_input_bytes`, a 1 MB per-NDJSON-line cap, and `limits.max_pages` (table mode stops *during* streaming). | `test_input_size_limit`, `test_page_limit`, `test_page_limit_stops_streaming_early` |
| **Silent data loss** | A single HTML table over 32,000 rows is refused (upstream would overlap rows). Table rows with the wrong cell count, invalid UTF-8 or non-scalar values raise `InvalidInputException` with the row number. | `test_huge_single_html_table_is_refused_instead_of_dropping_rows`, `test_column_count_mismatch_reports_row`, `test_invalid_utf8_reports_row` |
| **CPU / memory exhaustion** | Wall-clock timeout enforced twice (PHP kills the process; the binary exits on its own). `RLIMIT_AS` (Linux) via `max_memory_mb`, `RLIMIT_CPU` via `max_cpu_seconds`. Host-wide concurrency cap via `flock` slots. Rayon threads capped (`threads`). | `test_timeout_kills_a_stalled_render`, `tests/native-orphan.sh`, `SupportTest::test_concurrency_limiter_*` |
| **Orphaned processes** | Linux: `PR_SET_PDEATHSIG=SIGKILL`. All platforms: a watchdog thread exits when the parent PID changes. PHP kills running children on shutdown, timeout and cancellation. | `tests/native-orphan.sh` (parent SIGKILLed while stdin is held open → renderer exits) |
| **Temp file collisions / symlink attacks** | 128-bit random names in a `0700` directory. The binary creates output with `O_EXCL` (`create_new`), so a pre-planted file or symlink is never followed. Failed renders are removed; stale files are swept. | `SupportTest::test_temporary_files_are_unique_tracked_and_swept`, `test_failed_render_leaves_no_temp_files` |
| **Tampered binaries** | `native-pdf:install` downloads over HTTPS only and installs only if the SHA-256 matches `resources/binaries.json`, which ships inside the Composer package (a different trust channel from the download host). `native-pdf:doctor` re-verifies. | `BinaryManagerTest` |

## Not done (yet)

- **Signed release manifests.** Checksums are pinned in the package source,
  which is as trustworthy as the package itself. A detached Ed25519 signature
  over `binaries.json` (verified with ext-sodium) is planned so that a
  compromised repository *release* cannot swap checksums either.
- **Sandboxing beyond rlimits.** The renderer runs as the PHP user. For
  untrusted multi-tenant HTML, also run it in a container or under
  seccomp/AppArmor/sandbox-exec. The binary needs no network and writes only
  its output file.
- `RLIMIT_AS` is not enforced by macOS. Use container memory limits in
  production. PHP's `memory_limit` never applies to the native process.

## Reporting vulnerabilities

Please report privately via GitHub Security Advisories on the repository,
not in public issues.
