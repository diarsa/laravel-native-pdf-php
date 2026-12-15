//! Image resolution for HTML mode.
//!
//! Fulgur draws `<img>` and CSS `url()` images only from its in-memory asset
//! bundle, keyed by the URL as written. This module finds those references in
//! the document, loads what is allowed, and registers it under the right keys:
//!
//! * `data:image/...` URIs are decoded and replaced by short internal names
//!   (Fulgur cannot key multi-kilobyte URLs).
//! * Relative paths, `/absolute` paths and `file://` URLs are resolved inside
//!   `--base-dir` only (canonicalised; `..` and symlink escapes rejected).
//! * URLs starting with a `--local-url-prefix` (the app's own URL, as produced
//!   by Laravel's `asset()`) are mapped to files under `--base-dir`.
//! * Any other `http(s)` URL is never fetched.
//!
//! Every image is size-checked and its pixel dimensions are read from the
//! header before decoding, which stops decompression bombs early. Problems
//! that a browser would show as a broken image become report warnings.

use crate::error::{limit, Result};
use fulgur::asset::AssetBundle;
use std::collections::{HashMap, HashSet};
use std::ops::Range;
use std::path::{Path, PathBuf};

pub struct ImageLimits {
    pub max_bytes: u64,
    pub max_pixels: u64,
    pub max_total_bytes: u64,
}

pub struct Resolver<'a> {
    pub base: Option<&'a Path>,
    pub url_prefixes: &'a [String],
    pub limits: ImageLimits,
}

impl Resolver<'_> {
    /// Register referenced images in `assets`. Returns the HTML (rewritten
    /// only where data URIs were replaced) and warnings.
    pub fn apply(&self, html: &str, assets: &mut AssetBundle) -> Result<(String, Vec<String>)> {
        let mut warnings = Vec::new();
        let refs = find_references(html);
        let mut replacements: Vec<(Range<usize>, String)> = Vec::new();
        let mut data_names: HashMap<String, String> = HashMap::new();
        let mut registered: HashSet<String> = HashSet::new();
        let mut total = 0u64;

        if let Some(base) = self.base {
            assets.set_base_url(&format!("file://{}/", base.display()));
        }

        for (range, value) in refs {
            let value = value.trim();
            if value.is_empty() || value.starts_with('#') {
                continue;
            }
            if value.len() >= 5 && value[..5].eq_ignore_ascii_case("data:") {
                if let Some(name) = data_names.get(value) {
                    replacements.push((range, name.clone()));
                    continue;
                }
                match decode_data_uri(value) {
                    Some(bytes) => {
                        let name = format!("npdf-inline-{}", data_names.len() + 1);
                        if self.check(&bytes, "inline data: image", &mut total, &mut warnings)? {
                            assets.add_image(name.clone(), bytes);
                        }
                        data_names.insert(value.to_string(), name.clone());
                        replacements.push((range, name));
                    }
                    None => warnings.push(
                        "skipped a data: URI that is not a base64/percent-encoded image".into(),
                    ),
                }
                continue;
            }
            if registered.contains(value) {
                continue;
            }
            registered.insert(value.to_string());
            if is_font_url(value) {
                warnings.push(format!(
                    "@font-face is not supported ({}); add the font file to native-pdf.fonts.directories and use its family name",
                    truncate(value)
                ));
                continue;
            }
            let Some(relative) = self.local_relative(value) else {
                if value.contains("://") {
                    warnings.push(format!(
                        "remote resource not loaded (network access is disabled): {}",
                        truncate(value)
                    ));
                }
                continue;
            };
            let Some(base) = self.base else {
                warnings.push(format!(
                    "local image {} not loaded: no asset base path configured",
                    truncate(value)
                ));
                continue;
            };
            match resolve_inside(base, &relative) {
                Some(path) => {
                    let meta = std::fs::metadata(&path).ok();
                    if meta.as_ref().map(|m| m.len()).unwrap_or(0) > self.limits.max_bytes {
                        return Err(limit(format!(
                            "image {} is larger than {} bytes",
                            truncate(value),
                            self.limits.max_bytes
                        )));
                    }
                    let Ok(bytes) = std::fs::read(&path) else {
                        warnings.push(format!("image {} could not be read", truncate(value)));
                        continue;
                    };
                    if !self.check(&bytes, value, &mut total, &mut warnings)? {
                        continue;
                    }
                    // Key as written (for <img src>) and base-relative (for
                    // CSS url(), which Fulgur resolves against the base).
                    let rel_key = relative.trim_start_matches('/').to_string();
                    if rel_key != value {
                        assets.add_image(rel_key, bytes.clone());
                    }
                    assets.add_image(value.to_string(), bytes);
                }
                None => warnings.push(format!(
                    "image {} not found inside the asset base path (or escapes it)",
                    truncate(value)
                )),
            }
        }

        if replacements.is_empty() {
            return Ok((html.to_string(), warnings));
        }
        replacements.sort_by_key(|(r, _)| r.start);
        let mut out = String::with_capacity(html.len());
        let mut last = 0;
        for (r, name) in replacements {
            out.push_str(&html[last..r.start]);
            out.push_str(&name);
            last = r.end;
        }
        out.push_str(&html[last..]);
        Ok((out, warnings))
    }

    /// Validate size and header dimensions. Ok(false) = skip with a warning.
    fn check(
        &self,
        bytes: &[u8],
        what: &str,
        total: &mut u64,
        warnings: &mut Vec<String>,
    ) -> Result<bool> {
        if bytes.len() as u64 > self.limits.max_bytes {
            return Err(limit(format!(
                "image {} is larger than {} bytes",
                truncate(what),
                self.limits.max_bytes
            )));
        }
        *total += bytes.len() as u64;
        if *total > self.limits.max_total_bytes {
            return Err(limit(format!(
                "images exceed {} bytes in total",
                self.limits.max_total_bytes
            )));
        }
        if bytes.starts_with(b"<svg") || bytes.starts_with(b"<?xml") {
            warnings.push(format!(
                "SVG files in <img>/url() are not supported, use inline <svg>: {}",
                truncate(what)
            ));
            return Ok(false);
        }
        match imagesize::blob_size(bytes) {
            Ok(size) => {
                let pixels = size.width as u64 * size.height as u64;
                if pixels > self.limits.max_pixels {
                    return Err(limit(format!(
                        "image {} is {}x{} px, above the {} pixel limit (decompression bomb protection)",
                        truncate(what),
                        size.width,
                        size.height,
                        self.limits.max_pixels
                    )));
                }
                Ok(true)
            }
            Err(_) => {
                warnings.push(format!(
                    "unsupported or corrupt image skipped: {}",
                    truncate(what)
                ));
                Ok(false)
            }
        }
    }

    /// Map a reference to a path relative to the base directory, or None if
    /// it is not local.
    fn local_relative(&self, value: &str) -> Option<String> {
        let no_frag = value.split(['?', '#']).next().unwrap_or(value);
        for prefix in self.url_prefixes {
            let p = prefix.trim_end_matches('/');
            if !p.is_empty()
                && no_frag.len() > p.len()
                && no_frag[..p.len()].eq_ignore_ascii_case(p)
            {
                let rest = &no_frag[p.len()..];
                if rest.starts_with('/') {
                    return Some(percent_decode(rest));
                }
            }
        }
        if let Some(rest) = no_frag.strip_prefix("file://") {
            // file:///abs/path → must still be inside the base.
            let base = self.base?;
            let abs = PathBuf::from(percent_decode(rest));
            return abs
                .strip_prefix(base)
                .ok()
                .map(|r| r.to_string_lossy().into_owned());
        }
        if no_frag.starts_with("//") || has_scheme(no_frag) {
            return None;
        }
        Some(percent_decode(no_frag))
    }
}

fn is_font_url(value: &str) -> bool {
    let path = value
        .split(['?', '#'])
        .next()
        .unwrap_or(value)
        .to_ascii_lowercase();
    [".ttf", ".otf", ".ttc", ".woff", ".woff2", ".eot"]
        .iter()
        .any(|ext| path.ends_with(ext))
}

fn has_scheme(s: &str) -> bool {
    match s.find(':') {
        Some(i) => {
            s[..i]
                .chars()
                .all(|c| c.is_ascii_alphanumeric() || c == '+' || c == '-' || c == '.')
                && i > 1
        }
        None => false,
    }
}

/// Join and canonicalise, requiring the result to stay inside `base`.
fn resolve_inside(base: &Path, relative: &str) -> Option<PathBuf> {
    let candidate = base.join(relative.trim_start_matches('/'));
    let canonical = candidate.canonicalize().ok()?;
    (canonical.starts_with(base) && canonical.is_file()).then_some(canonical)
}

fn decode_data_uri(uri: &str) -> Option<Vec<u8>> {
    let url = data_url::DataUrl::process(uri).ok()?;
    if url.mime_type().type_ != "image" {
        return None;
    }
    url.decode_to_vec().ok().map(|(bytes, _)| bytes)
}

fn percent_decode(s: &str) -> String {
    let b = s.as_bytes();
    let hex = |c: u8| (c as char).to_digit(16).map(|d| d as u8);
    let mut out = Vec::with_capacity(b.len());
    let mut i = 0;
    while i < b.len() {
        if b[i] == b'%' && i + 2 < b.len() {
            if let (Some(h), Some(l)) = (hex(b[i + 1]), hex(b[i + 2])) {
                out.push(h * 16 + l);
                i += 3;
                continue;
            }
        }
        out.push(b[i]);
        i += 1;
    }
    String::from_utf8_lossy(&out).into_owned()
}

fn truncate(s: &str) -> String {
    if s.len() <= 120 {
        return s.to_string();
    }
    let mut end = 117;
    while !s.is_char_boundary(end) {
        end -= 1;
    }
    format!("{}...", &s[..end])
}

/// Find `<img src=...>` values and CSS `url(...)` values. Returns the byte
/// range of each value in `html` and the value with `&amp;` decoded.
pub fn find_references(html: &str) -> Vec<(Range<usize>, String)> {
    let b = html.as_bytes();
    let lower: Vec<u8> = b.iter().map(|c| c.to_ascii_lowercase()).collect();
    let mut out = Vec::new();

    // <img ... src="...">
    let mut i = 0;
    while let Some(p) = find(&lower[i..], b"<img") {
        let start = i + p + 4;
        let end = tag_end(b, start);
        let mut j = start;
        while j + 3 <= end {
            if &lower[j..j + 3] == b"src" && j > 0 && lower[j - 1].is_ascii_whitespace() {
                let mut k = j + 3;
                while k < end && b[k].is_ascii_whitespace() {
                    k += 1;
                }
                if k < end && b[k] == b'=' {
                    k += 1;
                    while k < end && b[k].is_ascii_whitespace() {
                        k += 1;
                    }
                    if let Some(r) = attr_value(b, k, end) {
                        out.push((r.clone(), html[r].replace("&amp;", "&")));
                    }
                    break;
                }
            }
            j += 1;
        }
        i = end.max(start);
    }

    // url(...)
    let mut i = 0;
    while let Some(p) = find(&lower[i..], b"url(") {
        let mut s = i + p + 4;
        while s < b.len() && b[s].is_ascii_whitespace() {
            s += 1;
        }
        let r = if s < b.len() && (b[s] == b'"' || b[s] == b'\'') {
            let q = b[s];
            b[s + 1..]
                .iter()
                .position(|&c| c == q)
                .map(|e| s + 1..s + 1 + e)
        } else {
            b[s..].iter().position(|&c| c == b')').map(|e| {
                let mut end = s + e;
                while end > s && b[end - 1].is_ascii_whitespace() {
                    end -= 1;
                }
                s..end
            })
        };
        match r {
            Some(r) => {
                i = r.end;
                out.push((r.clone(), html[r].replace("&amp;", "&")));
            }
            None => break,
        }
    }
    out
}

fn tag_end(b: &[u8], from: usize) -> usize {
    let mut quote: Option<u8> = None;
    for (k, &c) in b.iter().enumerate().skip(from) {
        match quote {
            Some(q) if c == q => quote = None,
            Some(_) => {}
            None if c == b'"' || c == b'\'' => quote = Some(c),
            None if c == b'>' => return k,
            None => {}
        }
    }
    b.len()
}

fn attr_value(b: &[u8], k: usize, end: usize) -> Option<Range<usize>> {
    if k >= end {
        return None;
    }
    if b[k] == b'"' || b[k] == b'\'' {
        let q = b[k];
        let close = b[k + 1..end].iter().position(|&c| c == q)?;
        Some(k + 1..k + 1 + close)
    } else {
        let len = b[k..end]
            .iter()
            .position(|c| c.is_ascii_whitespace() || *c == b'/')
            .unwrap_or(end - k);
        Some(k..k + len)
    }
}

fn find(hay: &[u8], needle: &[u8]) -> Option<usize> {
    hay.windows(needle.len()).position(|w| w == needle)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn detects_font_urls() {
        assert!(is_font_url("fonts/Inter.woff2?v=3"));
        assert!(is_font_url("A.TTF#x"));
        assert!(!is_font_url("logo.png"));
        assert!(!is_font_url("fonts.css"));
    }

    #[test]
    fn finds_img_and_css_urls() {
        let html = r#"<IMG class=x SRC="a.png?x=1&amp;y=2"><img src=b.jpg/><p style="background: url( 'c.gif' )"></p><style>.d{background:url(d.png)}</style>"#;
        let v: Vec<String> = find_references(html).into_iter().map(|(_, s)| s).collect();
        assert_eq!(v, ["a.png?x=1&y=2", "b.jpg", "c.gif", "d.png"]);
    }

    #[test]
    fn ignores_data_src_attribute_and_quoted_gt() {
        let html = r#"<img alt="a>b" data-src="no.png" src="yes.png">"#;
        let v: Vec<String> = find_references(html).into_iter().map(|(_, s)| s).collect();
        assert_eq!(v, ["yes.png"]);
    }

    #[test]
    fn classifies_local_and_remote() {
        let base = std::env::temp_dir();
        let prefixes = vec!["https://app.test".to_string()];
        let r = Resolver {
            base: Some(&base),
            url_prefixes: &prefixes,
            limits: ImageLimits {
                max_bytes: 1,
                max_pixels: 1,
                max_total_bytes: 1,
            },
        };
        assert_eq!(r.local_relative("img/a.png").as_deref(), Some("img/a.png"));
        assert_eq!(
            r.local_relative("/img/a%20b.png?v=3").as_deref(),
            Some("/img/a b.png")
        );
        assert_eq!(
            r.local_relative("https://app.test/img/a.png").as_deref(),
            Some("/img/a.png")
        );
        assert_eq!(r.local_relative("https://app.test.evil/img/a.png"), None);
        assert_eq!(r.local_relative("https://cdn.example/a.png"), None);
        assert_eq!(r.local_relative("//cdn.example/a.png"), None);
    }

    #[test]
    fn resolve_inside_rejects_traversal() {
        let dir = std::env::temp_dir().join(format!("npdf-img-{}", std::process::id()));
        std::fs::create_dir_all(dir.join("in")).unwrap();
        std::fs::write(dir.join("secret.png"), b"x").unwrap();
        std::fs::write(dir.join("in/ok.png"), b"x").unwrap();
        let base = dir.join("in").canonicalize().unwrap();
        assert!(resolve_inside(&base, "ok.png").is_some());
        assert!(resolve_inside(&base, "../secret.png").is_none());
        assert!(resolve_inside(&base, "/../secret.png").is_none());
        std::fs::remove_dir_all(&dir).unwrap();
    }
}
