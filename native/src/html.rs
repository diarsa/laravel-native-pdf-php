//! HTML mode: HTML/CSS → PDF through Fulgur (Blitz layout + Krilla output).
//!
//! Security model:
//! * Fulgur performs no network access; only `file://` resources resolved
//!   inside `--base-dir` (canonicalised, symlink escapes rejected) are read.
//! * Scripts are never executed (Blitz has no JavaScript engine).
//! * Fonts and stylesheets given on the command line must live inside one of
//!   the `--allow-dir` roots when any are configured.
//! * System fonts are off by default so output does not depend on the host.

use crate::error::{invalid, limit, usage, Error, ErrorKind, Result};
use crate::{fonts, images, output, CommonArgs, Report};
use clap::Args;
use fulgur::asset::AssetBundle;
use fulgur::config::{Margin, PageSize};
use fulgur::engine::Engine;
use std::path::{Path, PathBuf};

/// Blitz lays tables out on a CSS grid whose line numbers are 16-bit: rows
/// past 32,766 in one table are silently stacked onto the last page. We refuse
/// such input instead of producing a PDF with missing rows.
pub const MAX_TABLE_ROWS: usize = 32_000;

#[derive(Args, Debug)]
pub struct HtmlArgs {
    #[command(flatten)]
    pub common: CommonArgs,
    /// HTML file to render, or "-" for stdin.
    #[arg(long, short = 'i', default_value = "-")]
    pub input: String,
    /// Directory relative URLs (<link href>, @import, <img src>) resolve against.
    /// Nothing outside it can be read by the document.
    #[arg(long)]
    pub base_dir: Option<PathBuf>,
    /// Directories that --font, --css and --base-dir must live in. Repeatable.
    #[arg(long = "allow-dir")]
    pub allow_dirs: Vec<PathBuf>,
    /// Extra stylesheet files appended after the document's own styles. Repeatable.
    #[arg(long = "css")]
    pub css: Vec<PathBuf>,
    /// Also use fonts installed on the host (off by default for reproducibility).
    #[arg(long)]
    pub system_fonts: bool,
    /// Do not bundle the default Noto Sans family.
    #[arg(long)]
    pub no_default_fonts: bool,
    /// URL prefix of the application itself (e.g. https://app.test). Image URLs
    /// starting with it are loaded from --base-dir instead of the network. Repeatable.
    #[arg(long = "local-url-prefix")]
    pub local_url_prefixes: Vec<String>,
    /// Largest accepted image file.
    #[arg(long, default_value_t = 32 * 1024 * 1024)]
    pub max_image_bytes: u64,
    /// Largest accepted image area (width x height), checked before decoding.
    #[arg(long, default_value_t = 50_000_000)]
    pub max_image_pixels: u64,
}

pub fn run(args: &HtmlArgs) -> Result<Report> {
    let common = &args.common;
    let geometry = common.geometry()?;
    let allow = canonical_roots(&args.allow_dirs)?;

    let raw = output::read_capped(&args.input, common.max_input_bytes)?;
    let html = String::from_utf8(raw).map_err(|_| invalid("HTML input is not valid UTF-8"))?;
    check_table_rows(&html)?;

    let mut assets = AssetBundle::new();
    if !args.no_default_fonts {
        for data in fonts::ALL {
            assets.add_font_bytes(data.to_vec()).map_err(render_err)?;
        }
    }
    for f in &common.fonts {
        let p = allowed(f, &allow, "font")?;
        assets.add_font_file(&p).map_err(render_err)?;
    }
    for c in &args.css {
        let p = allowed(c, &allow, "stylesheet")?;
        assets.add_css_file(&p).map_err(render_err)?;
    }

    let mut builder = Engine::builder()
        .page_size(PageSize {
            width: geometry.width,
            height: geometry.height,
        })
        .margin(Margin {
            top: geometry.margin[0],
            right: geometry.margin[1],
            bottom: geometry.margin[2],
            left: geometry.margin[3],
        })
        .system_fonts(args.system_fonts)
        .producer(format!("laravel-native-pdf-php {}", crate::VERSION));
    if let Some(t) = &common.title {
        builder = builder.title(t.clone());
    }
    if let Some(a) = &common.author {
        builder = builder.author(a.clone());
    }
    let base = args
        .base_dir
        .as_ref()
        .map(|d| allowed(d, &allow, "base directory"))
        .transpose()?;
    let resolver = images::Resolver {
        base: base.as_deref(),
        url_prefixes: &args.local_url_prefixes,
        limits: images::ImageLimits {
            max_bytes: args.max_image_bytes,
            max_pixels: args.max_image_pixels,
            max_total_bytes: 256 * 1024 * 1024,
        },
    };
    let (html, warnings) = resolver.apply(&html, &mut assets)?;
    let mut builder = builder.assets(assets);
    if let Some(dir) = &base {
        builder = builder.base_path(dir.clone());
    }

    let pdf = builder.build().render(&html).map_err(render_err)?;
    let pages = output::count_pages(&pdf);
    if let Some(max) = common.max_pages {
        if pages > max {
            return Err(limit(format!(
                "document has {pages} pages, over --max-pages={max}"
            )));
        }
    }
    output::write_pdf(&common.output, &pdf, common.max_output_bytes)?;
    Ok(Report {
        mode: "html",
        pages,
        bytes: pdf.len(),
        rows: None,
        warnings,
    })
}

fn render_err(e: fulgur::Error) -> Error {
    Error::new(ErrorKind::Render, e.to_string())
}

fn canonical_roots(dirs: &[PathBuf]) -> Result<Vec<PathBuf>> {
    dirs.iter()
        .map(|d| {
            d.canonicalize().map_err(|e| {
                usage(format!(
                    "--allow-dir {} is not accessible: {e}",
                    d.display()
                ))
            })
        })
        .collect()
}

/// Canonicalise `p` and require it to sit inside one of `roots` (when any are set).
fn allowed(p: &Path, roots: &[PathBuf], what: &str) -> Result<PathBuf> {
    let c = p.canonicalize().map_err(|e| {
        Error::new(
            ErrorKind::AssetDenied,
            format!("{what} {} is not accessible: {e}", p.display()),
        )
    })?;
    if roots.is_empty() || roots.iter().any(|r| c.starts_with(r)) {
        Ok(c)
    } else {
        Err(Error::new(
            ErrorKind::AssetDenied,
            format!("{what} {} is outside the allowed directories", p.display()),
        ))
    }
}

/// Count `<tr>` start tags per innermost `<table>` with a cheap tag scan.
/// Fails when any single table exceeds [`MAX_TABLE_ROWS`].
fn check_table_rows(html: &str) -> Result<()> {
    let b = html.as_bytes();
    let mut stack: Vec<usize> = Vec::new();
    let mut i = 0;
    while let Some(off) = memchr(b'<', &b[i..]) {
        i += off + 1;
        if b[i..].starts_with(b"!--") {
            match find(&b[i..], b"-->") {
                Some(end) => i += end + 3,
                None => break,
            }
            continue;
        }
        let closing = b.get(i) == Some(&b'/');
        let name_start = if closing { i + 1 } else { i };
        let name_end = b[name_start..]
            .iter()
            .position(|c| !c.is_ascii_alphanumeric())
            .map_or(b.len(), |p| name_start + p);
        let name = &b[name_start..name_end];
        if name.eq_ignore_ascii_case(b"table") {
            if closing {
                stack.pop();
            } else {
                stack.push(0);
            }
        } else if !closing && name.eq_ignore_ascii_case(b"tr") {
            if let Some(n) = stack.last_mut() {
                *n += 1;
                if *n > MAX_TABLE_ROWS {
                    return Err(limit(format!(
                        "a single <table> has more than {MAX_TABLE_ROWS} rows; the HTML engine \
                         cannot paginate it correctly. Split it into several tables or use \
                         Pdf::table() (large dataset mode)"
                    )));
                }
            }
        }
    }
    Ok(())
}

fn memchr(c: u8, hay: &[u8]) -> Option<usize> {
    hay.iter().position(|&x| x == c)
}
fn find(hay: &[u8], needle: &[u8]) -> Option<usize> {
    hay.windows(needle.len()).position(|w| w == needle)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn table(rows: usize) -> String {
        format!("<table>{}</table>", "<tr><td>x</td></tr>".repeat(rows))
    }

    #[test]
    fn accepts_tables_under_limit_even_when_total_exceeds() {
        let html = format!("{}{}", table(MAX_TABLE_ROWS), table(MAX_TABLE_ROWS));
        assert!(check_table_rows(&html).is_ok());
    }

    #[test]
    fn rejects_single_huge_table() {
        assert!(check_table_rows(&table(MAX_TABLE_ROWS + 1)).is_err());
    }

    #[test]
    fn ignores_commented_rows_and_trailing_text() {
        let html = format!(
            "<table><!-- {} --></table><trap>",
            "<tr>".repeat(MAX_TABLE_ROWS + 5)
        );
        assert!(check_table_rows(&html).is_ok());
    }

    #[test]
    fn nested_tables_counted_separately() {
        let inner = table(10);
        let html = format!("<table><tr><td>{inner}</td></tr></table>");
        assert!(check_table_rows(&html).is_ok());
    }
}
