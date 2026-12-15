# Vendored crates

## fulgur-blitz 0.41.0 (MIT OR Apache-2.0)

Unmodified copy of the crates.io release except for
[`fulgur-blitz-generic-families.patch`](fulgur-blitz-generic-families.patch),
a ~30 line change in `src/blitz_adapter.rs::parse_inner`.

**Problem.** With host fonts disabled (our default, for reproducible output and
because minimal containers ship no fonts), Fulgur registers bundled fonts only
under their own family names. CSS generic families (`sans-serif`, `serif`,
`monospace`, ...), documents with no `font-family`, and unknown names such as
`Arial` then resolve to no font at all and **text is silently not drawn**.
Reproduced with `font-family: sans-serif` → empty text layer.

**Fix.** After registering bundled fonts, append their family ids to every
generic family and to the per-script fallback lists. When host fonts are on,
host mappings stay first.

**Upgrading Fulgur:** re-copy the new `fulgur-blitz` release, re-apply the patch
(`patch -p1 < ../fulgur-blitz-generic-families.patch`), run
`cargo test` and `tests/native/fonts.sh`. Drop the vendored copy once upstream
offers a way to map generic families.

**Known residual:** for unknown named families the fallback path ignores font
weight, so `<b>` text in `font-family: Arial` renders in the regular face.
Use a generic family (`Arial, sans-serif`) or register the font you name.
