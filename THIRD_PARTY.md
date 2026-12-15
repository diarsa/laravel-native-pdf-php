# Third-party components

The native binary statically links these components (full list: `cargo tree` in `native/`):

| Component | License | Notes |
|---|---|---|
| Fulgur 0.41 (fulgur, fulgur-blitz) | MIT OR Apache-2.0 | `fulgur-blitz` is vendored with a patch, see `native/vendor/README.md` |
| Blitz (blitz-dom, blitz-html), Stylo, Taffy, Parley | MIT OR Apache-2.0 / MPL-2.0 (Stylo) | Stylo is MPL-2.0: its source is available from crates.io; we do not modify it |
| Krilla | MIT OR Apache-2.0 | PDF writer |
| rustybuzz, unicode-linebreak | MIT / Apache-2.0 | Text shaping and line breaking in table mode |
| Noto Sans (Regular, Bold, Italic, Bold Italic) | SIL Open Font License 1.1 | Embedded in the binary; license in `native/assets/fonts/OFL.txt` |

Benchmark fixtures include Noto Serif (OFL 1.1, `benchmarks/fixtures/fonts/OFL.txt`).

Every GitHub release attaches `THIRD_PARTY_LICENSES.txt` (generated with
`cargo about` from `native/about.toml`), which holds the full license text of
every crate compiled into the binary. A dependency scan on 2026-12-14 found
only permissive licenses (MIT, Apache-2.0, BSD-2/3, ISC, Zlib, Unicode-3.0,
0BSD, Unlicense, BSL-1.0) and MPL-2.0 (Servo/Stylo crates, used unmodified).
No GPL-only or LGPL-only dependency.
