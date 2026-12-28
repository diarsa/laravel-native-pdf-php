//! Table mode: large tabular reports rendered from an NDJSON stream.
//!
//! Protocol (UTF-8, one JSON value per line on stdin):
//! 1. The first line is the table spec (see [`Spec`]).
//! 2. Every further line is one of:
//!    * `["cell", "cell", 12.5, null]` — a data row;
//!    * `{"cells": [...], "bold": true, "background": "#eef"}` — a styled row
//!      (e.g. subtotals);
//!    * `{"section": "Region: EMEA"}` — a full-width group heading;
//!    * `{"page_break": true}` — start a new page.
//!
//! Memory: rows are read, laid out and drawn one at a time and each finished
//! page is serialised and compressed immediately. What stays in memory is the
//! compressed PDF built so far (krilla assembles the file at the end), plus the
//! fonts and a bounded layout cache — not the dataset or any page geometry.
//! Measured cost is a few KB per page; `--max-pages`/`--max-output-bytes`
//! bound it.

mod blocks;
mod text;

use crate::error::{invalid, io, limit, Error, ErrorKind, Result};
use crate::page::PageGeometry;
use crate::{fonts, output, CommonArgs, Report};
use blocks::{Block, BlockSpec};
use clap::Args;
use krilla::color::rgb;
use krilla::geom::{PathBuilder, Point, Rect};
use krilla::metadata::Metadata;
use krilla::page::PageSettings;
use krilla::paint::{Fill, Stroke};
use krilla::surface::Surface;
use krilla::Document;
use serde::Deserialize;
use serde_json::Value;
use std::io::{BufRead, BufReader, Read};
use std::path::PathBuf;
use std::sync::Arc;
use text::{Face, FontSet, LayoutCache, Line};

#[derive(Args, Debug)]
pub struct TableArgs {
    #[command(flatten)]
    pub common: CommonArgs,
    /// Bold font for headers/bold rows (defaults to bundled Noto Sans Bold, or --font).
    #[arg(long)]
    pub bold_font: Option<PathBuf>,
    /// Longest accepted NDJSON line in bytes.
    #[arg(long, default_value_t = 1024 * 1024)]
    pub max_line_bytes: u64,
    /// Number of laid-out cell texts kept for reuse (0 disables).
    #[arg(long, default_value_t = 4096)]
    pub layout_cache: usize,
}

#[derive(Deserialize, Debug, Clone)]
#[serde(rename_all = "lowercase")]
enum Align {
    Left,
    Center,
    Right,
}

#[derive(Deserialize, Debug, Clone)]
struct Column {
    label: String,
    /// Relative width weight.
    #[serde(default = "one")]
    width: f32,
    #[serde(default = "left")]
    align: Align,
}

#[derive(Deserialize, Debug, Default, Clone)]
struct Band {
    #[serde(default)]
    left: String,
    #[serde(default)]
    center: String,
    #[serde(default)]
    right: String,
}

#[derive(Deserialize, Debug, Clone, Copy, PartialEq)]
#[serde(rename_all = "lowercase")]
enum Borders {
    None,
    Rows,
    Grid,
}

/// First NDJSON line.
#[derive(Deserialize, Debug)]
#[serde(deny_unknown_fields)]
struct Spec {
    columns: Vec<Column>,
    #[serde(default)]
    title: Option<String>,
    #[serde(default)]
    subtitle: Option<String>,
    /// Text in the top margin of every page. `{page}` is replaced.
    #[serde(default)]
    header: Option<Band>,
    /// Text in the bottom margin of every page. `{page}` is replaced.
    #[serde(default)]
    footer: Option<Band>,
    #[serde(default = "yes")]
    repeat_header: bool,
    #[serde(default = "font_size")]
    font_size: f32,
    #[serde(default = "line_height")]
    line_height: f32,
    /// Vertical and horizontal cell padding in points.
    #[serde(default = "padding")]
    padding: [f32; 2],
    #[serde(default = "header_bg")]
    header_background: String,
    #[serde(default = "white")]
    header_color: String,
    #[serde(default = "text_color")]
    color: String,
    #[serde(default)]
    zebra: Option<String>,
    #[serde(default = "border_color")]
    border_color: String,
    #[serde(default = "rows")]
    borders: Borders,
    /// Blocks (PDF page or image) drawn on page 1 above the title, e.g. a
    /// letterhead.
    #[serde(default)]
    before: Vec<BlockSpec>,
    /// Blocks drawn below the last row, e.g. totals or signatures. They move
    /// to a new page when they do not fit.
    #[serde(default)]
    after: Vec<BlockSpec>,
}

fn one() -> f32 {
    1.0
}
fn left() -> Align {
    Align::Left
}
fn yes() -> bool {
    true
}
fn font_size() -> f32 {
    9.0
}
fn line_height() -> f32 {
    1.25
}
fn padding() -> [f32; 2] {
    [3.0, 4.0]
}
fn header_bg() -> String {
    "#1f3a5f".into()
}
fn white() -> String {
    "#ffffff".into()
}
fn text_color() -> String {
    "#222222".into()
}
fn border_color() -> String {
    "#d0d5dd".into()
}
fn rows() -> Borders {
    Borders::Rows
}

/// A parsed stream item.
enum Item {
    Row {
        cells: Vec<String>,
        bold: bool,
        background: Option<rgb::Color>,
    },
    Section(String),
    PageBreak,
}

/// A row laid out and ready to draw.
struct Laid {
    item_bold: bool,
    background: Option<rgb::Color>,
    cells: Vec<Arc<Vec<Line>>>,
    height: f32,
    section: bool,
}

struct Style {
    color: rgb::Color,
    header_bg: rgb::Color,
    header_fg: rgb::Color,
    zebra: Option<rgb::Color>,
    border: rgb::Color,
}

struct Renderer {
    spec: Spec,
    geo: PageGeometry,
    regular: FontSet,
    bold: FontSet,
    style: Style,
    /// x offset and width of each column, in points.
    cols: Vec<(f32, f32)>,
    cache: LayoutCache,
    header: Option<Laid>,
    /// y where the table starts on the current page (see draw_top_rule).
    table_top: f32,
    before: Vec<Block>,
    after: Vec<Block>,
}

pub fn run(args: &TableArgs) -> Result<Report> {
    let common = &args.common;
    let geo = common.geometry()?;
    let stdin = std::io::stdin();
    let mut reader = LineReader {
        inner: BufReader::with_capacity(256 * 1024, stdin.lock()),
        max_line: args.max_line_bytes,
        max_total: common.max_input_bytes,
        total: 0,
        line_no: 0,
        buf: Vec::with_capacity(4096),
    };

    let first = reader
        .next_line()?
        .ok_or_else(|| invalid("empty input: the first line must be the table spec"))?;
    let spec: Spec = serde_json::from_slice(&first)
        .map_err(|e| invalid(format!("invalid table spec on line 1: {e}")))?;
    validate_spec(&spec)?;

    let (regular, bold) = load_fonts(common, args)?;
    let style = Style {
        color: color(&spec.color)?,
        header_bg: color(&spec.header_background)?,
        header_fg: color(&spec.header_color)?,
        zebra: spec.zebra.as_deref().map(color).transpose()?,
        border: color(&spec.border_color)?,
    };
    let total_w: f32 = spec.columns.iter().map(|c| c.width).sum();
    let mut x = geo.margin[3];
    let cols = spec
        .columns
        .iter()
        .map(|c| {
            let w = geo.content_width() * c.width / total_w;
            let col = (x, w);
            x += w;
            col
        })
        .collect();

    let mut r = Renderer {
        spec,
        geo,
        regular,
        bold,
        style,
        cols,
        cache: LayoutCache::new(args.layout_cache),
        header: None,
        table_top: 0.0,
        before: Vec::new(),
        after: Vec::new(),
    };
    let load = |specs: &[BlockSpec]| -> Result<Vec<Block>> {
        specs
            .iter()
            .map(|b| Block::load(b, geo.content_width()))
            .collect()
    };
    r.before = load(&r.spec.before)?;
    r.after = load(&r.spec.after)?;
    let before_height: f32 = r.before.iter().map(|b| b.height + r.block_gap()).sum();
    if before_height > geo.height - geo.margin[0] - geo.margin[2] - r.min_row_height() * 2.0 {
        return Err(limit(format!(
            "the blocks before the table are {before_height:.0}pt tall and leave no room for the table on page 1"
        )));
    }
    let labels: Vec<String> = r.spec.columns.iter().map(|c| c.label.clone()).collect();
    let header = r.lay_out(
        Item::Row {
            cells: labels,
            bold: true,
            background: None,
        },
        reader.line_no,
    )?;
    if header.height > r.geo.content_height() / 2.0 {
        return Err(limit(
            "the table header uses more than half the page height",
        ));
    }
    r.header = Some(header);

    let mut doc = Document::new();
    let mut meta = Metadata::new().producer(format!("laravel-native-pdf-php {}", crate::VERSION));
    if let Some(t) = common.title.clone().or_else(|| r.spec.title.clone()) {
        meta = meta.title(t);
    }
    if let Some(a) = &common.author {
        meta = meta.authors(vec![a.clone()]);
    }
    doc.set_metadata(meta);

    let mut pending: Option<Laid> = None;
    let mut pages = 0usize;
    let mut rows = 0u64;
    let mut finished = false;
    let mut next_after = 0usize;
    while !finished {
        pages += 1;
        if let Some(max) = common.max_pages {
            if pages > max {
                return Err(limit(format!(
                    "report exceeds --max-pages={max} (stopped at row {rows})"
                )));
            }
        }
        let settings = PageSettings::from_wh(r.geo.width, r.geo.height)
            .ok_or_else(|| Error::new(ErrorKind::Usage, "invalid page size"))?;
        let mut page = doc.start_page_with(settings);
        let mut s = page.surface();
        let mut y = r.draw_chrome(&mut s, pages);
        let bottom = r.geo.height - r.geo.margin[2];
        let mut drawn_on_page = 0usize;
        let mut stripe = 0usize;
        loop {
            let laid = match pending.take() {
                Some(l) => l,
                None => match reader.next_line()? {
                    None => {
                        finished = true;
                        break;
                    }
                    Some(line) => {
                        let item = parse_item(&line, r.spec.columns.len(), reader.line_no)?;
                        if matches!(item, Item::PageBreak) {
                            if drawn_on_page > 0 {
                                break;
                            }
                            continue;
                        }
                        r.lay_out(item, reader.line_no)?
                    }
                },
            };
            // Keep a section heading together with at least one following row.
            let needed = if laid.section {
                laid.height + r.min_row_height()
            } else {
                laid.height
            };
            if y + needed > bottom {
                if drawn_on_page == 0 {
                    return Err(limit(format!(
                        "row on input line {} is {:.0}pt tall and cannot fit on one page; shorten the cell text",
                        reader.line_no, laid.height
                    )));
                }
                pending = Some(laid);
                break;
            }
            if !laid.section {
                rows += 1;
            }
            r.draw_row(&mut s, &laid, y, stripe);
            stripe = if laid.section { 0 } else { stripe + 1 };
            y += laid.height;
            drawn_on_page += 1;
        }
        r.draw_top_rule(&mut s, y);
        if finished {
            next_after = r.draw_after(&mut s, next_after, y + r.block_gap(), bottom);
        }
        s.finish();
        page.finish();
    }

    // Blocks after the table that did not fit below the last row.
    while next_after < r.after.len() {
        pages += 1;
        if let Some(max) = common.max_pages {
            if pages > max {
                return Err(limit(format!(
                    "report exceeds --max-pages={max} (stopped at the blocks after the table)"
                )));
            }
        }
        let settings = PageSettings::from_wh(r.geo.width, r.geo.height)
            .ok_or_else(|| Error::new(ErrorKind::Usage, "invalid page size"))?;
        let mut page = doc.start_page_with(settings);
        let mut s = page.surface();
        r.draw_bands(&mut s, pages);
        let bottom = r.geo.height - r.geo.margin[2];
        let drawn = r.draw_after(&mut s, next_after, r.geo.margin[0], bottom);
        if drawn == next_after {
            let b = &r.after[next_after];
            return Err(limit(format!(
                "block {} after the table is {:.0}pt tall and cannot fit on one page",
                next_after + 1,
                b.height
            )));
        }
        next_after = drawn;
        s.finish();
        page.finish();
    }

    let pdf = doc.finish().map_err(|e| {
        Error::new(
            ErrorKind::Render,
            format!("PDF serialisation failed: {e:?}"),
        )
    })?;
    output::write_pdf(&common.output, &pdf, common.max_output_bytes)?;
    Ok(Report {
        mode: "table",
        pages,
        bytes: pdf.len(),
        rows: Some(rows),
        warnings: Vec::new(),
    })
}

impl Renderer {
    /// Space between blocks, and between blocks and the table.
    fn block_gap(&self) -> f32 {
        self.spec.font_size
    }

    /// Header and footer bands of a page.
    fn draw_bands(&self, s: &mut Surface, page_no: usize) {
        let g = self.geo;
        let band_size = (self.spec.font_size - 1.0).max(6.0);
        let page = page_no.to_string();
        if let Some(h) = &self.spec.header {
            let baseline = g.margin[0] / 2.0 + band_size / 3.0;
            self.draw_band(s, h, baseline, band_size, &page);
        }
        if let Some(f) = &self.spec.footer {
            let baseline = g.height - g.margin[2] / 2.0 + band_size / 3.0;
            self.draw_band(s, f, baseline, band_size, &page);
        }
    }

    /// Draw the blocks after the table from index `from`, starting at `y`,
    /// while they fit above `bottom`. Returns the index of the first block
    /// not drawn.
    fn draw_after(&self, s: &mut Surface, from: usize, mut y: f32, bottom: f32) -> usize {
        let g = self.geo;
        let mut i = from;
        while let Some(b) = self.after.get(i) {
            if y + b.height > bottom {
                break;
            }
            b.draw(s, g.margin[3], g.content_width(), y);
            y += b.height + self.block_gap();
            i += 1;
        }
        i
    }

    /// Rows draw only their bottom rule, so close the table at the top of the
    /// page (above the header, or the first row when the header does not
    /// repeat); without it a light header background has no top edge. Drawn
    /// last so the header and row backgrounds do not cover it.
    fn draw_top_rule(&self, s: &mut Surface, table_bottom: f32) {
        if self.spec.borders == Borders::None || table_bottom <= self.table_top {
            return;
        }
        let g = self.geo;
        let y = self.table_top;
        stroke_line(
            s,
            self.style.border,
            g.margin[3],
            y,
            g.margin[3] + g.content_width(),
            y,
        );
    }

    fn line_px(&self) -> f32 {
        self.spec.font_size * self.spec.line_height
    }

    fn min_row_height(&self) -> f32 {
        self.line_px() + 2.0 * self.spec.padding[0]
    }

    fn lay_out(&mut self, item: Item, line_no: u64) -> Result<Laid> {
        let size = self.spec.font_size;
        let pad_x = self.spec.padding[1];
        match item {
            Item::Row {
                cells,
                bold,
                background,
            } => {
                let mut laid_cells = Vec::with_capacity(cells.len());
                let mut max_lines = 1usize;
                for (i, text) in cells.iter().enumerate() {
                    let max_em = ((self.cols[i].1 - 2.0 * pad_x) / size).max(0.5);
                    let fonts = if bold { &self.bold } else { &self.regular };
                    let lines = self
                        .cache
                        .get_or((i, bold, text), || fonts.layout(text, max_em));
                    max_lines = max_lines.max(lines.len());
                    laid_cells.push(lines);
                }
                let _ = line_no;
                Ok(Laid {
                    item_bold: bold,
                    background,
                    cells: laid_cells,
                    height: max_lines as f32 * self.line_px() + 2.0 * self.spec.padding[0],
                    section: false,
                })
            }
            Item::Section(text) => {
                let max_em = (self.geo.content_width() - 2.0 * pad_x) / size;
                let lines = Arc::new(self.bold.layout(&text, max_em));
                let n = lines.len().max(1);
                Ok(Laid {
                    item_bold: true,
                    background: None,
                    cells: vec![lines],
                    height: n as f32 * self.line_px() + 2.0 * self.spec.padding[0] + 4.0,
                    section: true,
                })
            }
            Item::PageBreak => unreachable!("page breaks are handled by the caller"),
        }
    }

    /// Draw header/footer bands, the title (page 1) and the column header.
    /// Returns the y position where rows start.
    fn draw_chrome(&mut self, s: &mut Surface, page_no: usize) -> f32 {
        let g = self.geo;
        self.draw_bands(s, page_no);
        let mut y = g.margin[0];
        if page_no == 1 && !self.before.is_empty() {
            for b in &self.before {
                b.draw(s, g.margin[3], g.content_width(), y);
                y += b.height + self.block_gap();
            }
        }
        if page_no == 1 {
            if let Some(t) = self.spec.title.clone() {
                let size = self.spec.font_size * 1.6;
                y = self.draw_paragraph(s, &t, true, size, y) + 2.0;
            }
            if let Some(st) = self.spec.subtitle.clone() {
                y = self.draw_paragraph(s, &st, false, self.spec.font_size, y);
            }
            if self.spec.title.is_some() || self.spec.subtitle.is_some() {
                y += self.spec.font_size;
            }
        }
        self.table_top = y;
        if page_no == 1 || self.spec.repeat_header {
            let header = self
                .header
                .take()
                .expect("header laid out before rendering");
            self.draw_row(s, &header, y, usize::MAX);
            y += header.height;
            self.header = Some(header);
        }
        y
    }

    fn draw_paragraph(
        &self,
        s: &mut Surface,
        text: &str,
        bold: bool,
        size: f32,
        mut y: f32,
    ) -> f32 {
        let fonts = if bold { &self.bold } else { &self.regular };
        let lines = fonts.layout(text, self.geo.content_width() / size);
        set_fill(s, self.style.color);
        for line in &lines {
            let baseline = y + size * fonts.faces[0].ascent;
            draw_line(s, fonts, line, self.geo.margin[3], baseline, size);
            y += size * self.spec.line_height;
        }
        y
    }

    fn draw_band(&self, s: &mut Surface, band: &Band, baseline: f32, size: f32, page: &str) {
        let g = self.geo;
        set_fill(s, self.style.color);
        for (text, align) in [
            (&band.left, Align::Left),
            (&band.center, Align::Center),
            (&band.right, Align::Right),
        ] {
            if text.is_empty() {
                continue;
            }
            let t = text.replace("{page}", page);
            let lines = self.regular.layout(&t, f32::INFINITY);
            if let Some(line) = lines.first() {
                let w = line.width_em * size;
                let x = match align {
                    Align::Left => g.margin[3],
                    Align::Center => (g.width - w) / 2.0,
                    Align::Right => g.width - g.margin[1] - w,
                };
                draw_line(s, &self.regular, line, x, baseline, size);
            }
        }
    }

    /// `stripe == usize::MAX` marks the column header row.
    fn draw_row(&self, s: &mut Surface, row: &Laid, y: f32, stripe: usize) {
        let g = self.geo;
        let size = self.spec.font_size;
        let [pad_y, pad_x] = self.spec.padding;
        let is_header = stripe == usize::MAX;
        let bg = if is_header {
            Some(self.style.header_bg)
        } else if row.background.is_some() {
            row.background
        } else if !row.section && stripe % 2 == 1 {
            self.style.zebra
        } else {
            None
        };
        if let Some(c) = bg {
            fill_rect(s, c, g.margin[3], y, g.content_width(), row.height);
        }
        let fonts = if row.item_bold {
            &self.bold
        } else {
            &self.regular
        };
        set_fill(
            s,
            if is_header {
                self.style.header_fg
            } else {
                self.style.color
            },
        );
        let ascent = fonts.faces[0].ascent * size;
        if row.section {
            let text_y = y + pad_y + 4.0;
            for (n, line) in row.cells[0].iter().enumerate() {
                draw_line(
                    s,
                    fonts,
                    line,
                    g.margin[3] + pad_x,
                    text_y + ascent + n as f32 * self.line_px(),
                    size,
                );
            }
        } else {
            for (i, lines) in row.cells.iter().enumerate() {
                let (cx, cw) = self.cols[i];
                for (n, line) in lines.iter().enumerate() {
                    let w = line.width_em * size;
                    let x = match self.spec.columns[i].align {
                        Align::Left => cx + pad_x,
                        Align::Center => cx + (cw - w) / 2.0,
                        Align::Right => cx + cw - pad_x - w,
                    };
                    draw_line(
                        s,
                        fonts,
                        line,
                        x,
                        y + pad_y + ascent + n as f32 * self.line_px(),
                        size,
                    );
                }
            }
        }
        // Rules
        if self.spec.borders != Borders::None {
            let bottom = y + row.height;
            stroke_line(
                s,
                self.style.border,
                g.margin[3],
                bottom,
                g.margin[3] + g.content_width(),
                bottom,
            );
            if self.spec.borders == Borders::Grid && !row.section {
                for (cx, _) in &self.cols {
                    stroke_line(s, self.style.border, *cx, y, *cx, bottom);
                }
                let right = g.margin[3] + g.content_width();
                stroke_line(s, self.style.border, right, y, right, bottom);
            }
        }
    }
}

fn draw_line(s: &mut Surface, fonts: &FontSet, line: &Line, x: f32, baseline: f32, size: f32) {
    let mut cx = x;
    for piece in &line.pieces {
        let face = &fonts.faces[piece.face];
        s.draw_glyphs(
            Point::from_xy(cx, baseline),
            &piece.glyphs,
            face.font.clone(),
            &line.text,
            size,
            false,
        );
        cx += piece.width_em * size;
    }
}

fn set_fill(s: &mut Surface, c: rgb::Color) {
    s.set_stroke(None);
    s.set_fill(Some(Fill {
        paint: c.into(),
        ..Default::default()
    }));
}

fn fill_rect(s: &mut Surface, c: rgb::Color, x: f32, y: f32, w: f32, h: f32) {
    if let Some(rect) = Rect::from_xywh(x, y, w, h) {
        let mut pb = PathBuilder::new();
        pb.push_rect(rect);
        if let Some(path) = pb.finish() {
            set_fill(s, c);
            s.draw_path(&path);
        }
    }
}

fn stroke_line(s: &mut Surface, c: rgb::Color, x1: f32, y1: f32, x2: f32, y2: f32) {
    let mut pb = PathBuilder::new();
    pb.move_to(x1, y1);
    pb.line_to(x2, y2);
    if let Some(path) = pb.finish() {
        s.set_fill(None);
        s.set_stroke(Some(Stroke {
            paint: c.into(),
            width: 0.5,
            ..Default::default()
        }));
        s.draw_path(&path);
        s.set_stroke(None);
    }
}

fn validate_spec(spec: &Spec) -> Result<()> {
    if spec.columns.is_empty() || spec.columns.len() > 64 {
        return Err(invalid("a table needs between 1 and 64 columns"));
    }
    if spec
        .columns
        .iter()
        .any(|c| !c.width.is_finite() || c.width <= 0.0)
    {
        return Err(invalid("column widths must be positive numbers"));
    }
    if !(4.0..=36.0).contains(&spec.font_size) {
        return Err(invalid("font_size must be between 4 and 36"));
    }
    if !(1.0..=3.0).contains(&spec.line_height) {
        return Err(invalid("line_height must be between 1.0 and 3.0"));
    }
    if spec.padding.iter().any(|p| !(0.0..=36.0).contains(p)) {
        return Err(invalid("padding values must be between 0 and 36pt"));
    }
    Ok(())
}

fn load_fonts(common: &CommonArgs, args: &TableArgs) -> Result<(FontSet, FontSet)> {
    let read = |p: &PathBuf| -> Result<Vec<u8>> {
        let meta = std::fs::metadata(p).map_err(|e| io(&format!("font {}", p.display()), e))?;
        if meta.len() > 64 * 1024 * 1024 {
            return Err(invalid(format!(
                "font {} is larger than 64 MB",
                p.display()
            )));
        }
        std::fs::read(p).map_err(|e| io(&format!("font {}", p.display()), e))
    };
    // First --font replaces the bundled regular face; later ones are fallbacks.
    let (primary, fallbacks) = match common.fonts.split_first() {
        Some((first, rest)) => (
            Face::load(read(first)?, &first.display().to_string())?,
            rest,
        ),
        None => (
            Face::load(fonts::REGULAR.to_vec(), "bundled Noto Sans")?,
            &[][..],
        ),
    };
    let bold_primary = match (&args.bold_font, common.fonts.is_empty()) {
        (Some(p), _) => Face::load(read(p)?, &p.display().to_string())?,
        (None, true) => Face::load(fonts::BOLD.to_vec(), "bundled Noto Sans Bold")?,
        // A custom regular font without a bold companion: reuse it for bold rows.
        (None, false) => Face::load(read(&common.fonts[0])?, "font")?,
    };
    let mut fb = Vec::new();
    for p in fallbacks {
        fb.push(Arc::new(Face::load(read(p)?, &p.display().to_string())?));
    }
    // The bundled family stays available as the last fallback for Latin text.
    if !common.fonts.is_empty() {
        fb.push(Arc::new(Face::load(
            fonts::REGULAR.to_vec(),
            "bundled Noto Sans",
        )?));
    }
    let mut regular = vec![Arc::new(primary)];
    regular.extend(fb.iter().cloned());
    let mut bold = vec![Arc::new(bold_primary)];
    bold.extend(fb);
    Ok((FontSet { faces: regular }, FontSet { faces: bold }))
}

fn parse_item(line: &[u8], ncols: usize, line_no: u64) -> Result<Item> {
    let v: Value = serde_json::from_slice(line)
        .map_err(|e| invalid(format!("line {line_no}: invalid JSON: {e}")))?;
    match v {
        Value::Array(a) => Ok(Item::Row {
            cells: cells(a, ncols, line_no)?,
            bold: false,
            background: None,
        }),
        Value::Object(mut o) => {
            if let Some(t) = o.get("section") {
                return Ok(Item::Section(scalar(t)));
            }
            if o.get("page_break").and_then(Value::as_bool) == Some(true) {
                return Ok(Item::PageBreak);
            }
            let Some(Value::Array(a)) = o.remove("cells") else {
                return Err(invalid(format!(
                    "line {line_no}: expected an array row, or an object with \"cells\", \"section\" or \"page_break\""
                )));
            };
            let bold = o.get("bold").and_then(Value::as_bool).unwrap_or(false);
            let background = match o.get("background").and_then(Value::as_str) {
                Some(c) => {
                    Some(color(c).map_err(|e| invalid(format!("line {line_no}: {}", e.message)))?)
                }
                None => None,
            };
            Ok(Item::Row {
                cells: cells(a, ncols, line_no)?,
                bold,
                background,
            })
        }
        _ => Err(invalid(format!(
            "line {line_no}: expected a JSON array or object"
        ))),
    }
}

fn cells(a: Vec<Value>, ncols: usize, line_no: u64) -> Result<Vec<String>> {
    if a.len() != ncols {
        return Err(invalid(format!(
            "line {line_no}: row has {} cells, the table has {ncols} columns",
            a.len()
        )));
    }
    Ok(a.iter().map(scalar).collect())
}

fn scalar(v: &Value) -> String {
    match v {
        Value::Null => String::new(),
        Value::String(s) => s.clone(),
        other => other.to_string(),
    }
}

fn color(s: &str) -> Result<rgb::Color> {
    let h = s.trim().trim_start_matches('#');
    let parse = |i: usize, len: usize| u8::from_str_radix(&h[i..i + len], 16);
    let (r, g, b) = match h.len() {
        6 => (parse(0, 2), parse(2, 2), parse(4, 2)),
        3 => (
            parse(0, 1).map(|v| v * 17),
            parse(1, 1).map(|v| v * 17),
            parse(2, 1).map(|v| v * 17),
        ),
        _ => return Err(invalid(format!("invalid color '{s}': use #rgb or #rrggbb"))),
    };
    match (r, g, b) {
        (Ok(r), Ok(g), Ok(b)) => Ok(rgb::Color::new(r, g, b)),
        _ => Err(invalid(format!("invalid color '{s}': use #rgb or #rrggbb"))),
    }
}

/// Reads NDJSON lines with per-line and total size caps.
struct LineReader<R: BufRead> {
    inner: R,
    max_line: u64,
    max_total: u64,
    total: u64,
    line_no: u64,
    buf: Vec<u8>,
}

impl<R: BufRead> LineReader<R> {
    /// Next non-blank line, or `None` at end of input.
    fn next_line(&mut self) -> Result<Option<Vec<u8>>> {
        loop {
            self.buf.clear();
            let n = (&mut self.inner)
                .take(self.max_line + 1)
                .read_until(b'\n', &mut self.buf)
                .map_err(|e| io("cannot read stdin", e))?;
            if n == 0 {
                return Ok(None);
            }
            self.line_no += 1;
            self.total += n as u64;
            if self.total > self.max_total {
                return Err(Error::new(
                    ErrorKind::InputTooLarge,
                    format!("input exceeds --max-input-bytes={}", self.max_total),
                ));
            }
            if n as u64 > self.max_line && self.buf.last() != Some(&b'\n') {
                return Err(Error::new(
                    ErrorKind::InputTooLarge,
                    format!(
                        "line {} exceeds --max-line-bytes={}",
                        self.line_no, self.max_line
                    ),
                ));
            }
            let trimmed = self.buf.trim_ascii();
            if !trimmed.is_empty() {
                return Ok(Some(trimmed.to_vec()));
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_colors() {
        assert!(color("#fff").is_ok());
        assert!(color("1f3a5f").is_ok());
        assert!(color("#12").is_err());
        assert!(color("#zzzzzz").is_err());
    }

    #[test]
    fn parses_items() {
        assert!(matches!(
            parse_item(br#"["a", 1, null]"#, 3, 1).unwrap(),
            Item::Row { .. }
        ));
        assert!(parse_item(br#"["a"]"#, 3, 1).is_err());
        assert!(matches!(
            parse_item(br#"{"section":"X"}"#, 3, 1).unwrap(),
            Item::Section(_)
        ));
        assert!(matches!(
            parse_item(br#"{"page_break":true}"#, 3, 1).unwrap(),
            Item::PageBreak
        ));
        assert!(matches!(
            parse_item(
                br##"{"cells":["a","b","c"],"bold":true,"background":"#eee"}"##,
                3,
                1
            )
            .unwrap(),
            Item::Row { bold: true, .. }
        ));
        assert!(parse_item(br#"{"foo":1}"#, 3, 1).is_err());
    }

    #[test]
    fn scalars_render_as_text() {
        assert_eq!(scalar(&serde_json::json!(12.5)), "12.5");
        assert_eq!(scalar(&serde_json::json!(null)), "");
        assert_eq!(scalar(&serde_json::json!(true)), "true");
    }
}
