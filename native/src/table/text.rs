//! Text shaping and line wrapping for table mode.
//!
//! Each cell is split into runs by font coverage (primary font first, then
//! fallbacks such as a CJK font), shaped with rustybuzz, and wrapped at
//! Unicode line-break opportunities (UAX #14). Words wider than a column are
//! broken between grapheme-ish clusters.
//!
//! Limitations (documented): no bidi reordering of mixed-direction text; a
//! pure right-to-left cell is shaped and drawn correctly per line.

use crate::error::{invalid, Result};
use krilla::text::{Font, GlyphId, KrillaGlyph};
use std::collections::HashMap;
use std::ops::Range;
use std::sync::Arc;
use unicode_linebreak::{linebreaks, BreakOpportunity};

pub struct Face {
    pub font: Font,
    rb: rustybuzz::Face<'static>,
    upem: f32,
    /// Ascender as a fraction of the em.
    pub ascent: f32,
}

impl Face {
    /// Fonts live for the whole (short-lived) process, so the bytes are leaked
    /// once to give rustybuzz a `'static` borrow without self-references.
    pub fn load(data: Vec<u8>, what: &str) -> Result<Self> {
        let bytes: &'static [u8] = Box::leak(data.into_boxed_slice());
        let rb = rustybuzz::Face::from_slice(bytes, 0)
            .ok_or_else(|| invalid(format!("{what} is not a usable TrueType/OpenType font")))?;
        let font = Font::new(bytes.into(), 0)
            .ok_or_else(|| invalid(format!("{what} is not a usable TrueType/OpenType font")))?;
        let upem = rb.units_per_em() as f32;
        let ascent = rb.ascender() as f32 / upem;
        Ok(Self {
            font,
            rb,
            upem,
            ascent,
        })
    }

    fn covers(&self, c: char) -> bool {
        self.rb.glyph_index(c).is_some()
    }
}

/// A primary face plus fallbacks, tried in order per character.
pub struct FontSet {
    pub faces: Vec<Arc<Face>>,
}

/// A shaped piece of a line, all in one face.
pub struct Piece {
    pub face: usize,
    pub glyphs: Vec<KrillaGlyph>,
    /// Width in em units (multiply by font size).
    pub width_em: f32,
}

/// One laid-out line of a cell.
pub struct Line {
    pub pieces: Vec<Piece>,
    pub width_em: f32,
    /// The line's own text; glyph `text_range`s index into it.
    pub text: String,
}

/// Shaped glyph with its cluster (byte offset into the cell text).
struct G {
    face: usize,
    id: u32,
    cluster: usize,
    adv: f32,
    x_off: f32,
    y_off: f32,
}

impl FontSet {
    /// Wrap `text` to `max_width_em` (column width / font size).
    pub fn layout(&self, text: &str, max_width_em: f32) -> Vec<Line> {
        if text.is_empty() {
            return Vec::new();
        }
        let glyphs = self.shape(text);
        // Width contributed by each byte offset (cluster starts carry the advance).
        let mut width_at: HashMap<usize, f32> = HashMap::with_capacity(glyphs.len());
        for g in &glyphs {
            *width_at.entry(g.cluster).or_default() += g.adv;
        }
        let width_of = |r: Range<usize>| -> f32 {
            text[r.clone()]
                .char_indices()
                .map(|(i, _)| width_at.get(&(r.start + i)).copied().unwrap_or(0.0))
                .sum()
        };

        let mut ranges: Vec<Range<usize>> = Vec::new();
        let mut line_start = 0;
        let mut seg_start = 0;
        let mut line_w = 0.0f32;
        for (pos, kind) in linebreaks(text) {
            let seg = seg_start..pos;
            let visible_end = trim_end(text, seg.clone());
            let seg_w_visible = width_of(seg.start..visible_end);
            let seg_w = width_of(seg.clone());
            if line_w + seg_w_visible > max_width_em && line_start < seg.start {
                ranges.push(line_start..seg.start);
                line_start = seg.start;
                line_w = 0.0;
            }
            if seg_w_visible > max_width_em {
                // A single word wider than the column: break it by characters.
                let mut acc = 0.0;
                let mut cut = line_start;
                for (i, c) in text[seg.start..visible_end].char_indices() {
                    let at = seg.start + i;
                    let w = width_at.get(&at).copied().unwrap_or(0.0);
                    if acc + w > max_width_em && at > cut {
                        ranges.push(cut..at);
                        cut = at;
                        acc = 0.0;
                    }
                    acc += w;
                    let _ = c;
                }
                line_start = cut;
                line_w = acc + (seg_w - seg_w_visible);
            } else {
                line_w += seg_w;
            }
            seg_start = pos;
            if kind == BreakOpportunity::Mandatory && pos < text.len() {
                ranges.push(line_start..pos);
                line_start = pos;
                line_w = 0.0;
            }
        }
        if line_start < text.len() {
            ranges.push(line_start..text.len());
        }

        ranges
            .into_iter()
            .map(|r| {
                let end = trim_end(text, r.clone());
                self.build_line(text, &glyphs, r.start..end)
            })
            .collect()
    }

    fn build_line(&self, text: &str, glyphs: &[G], r: Range<usize>) -> Line {
        let mut clusters: Vec<usize> = glyphs
            .iter()
            .map(|g| g.cluster)
            .filter(|&c| c >= r.start && c < r.end)
            .collect();
        clusters.sort_unstable();
        clusters.dedup();
        let cluster_end = |start: usize| -> usize {
            let i = clusters.partition_point(|&c| c <= start);
            clusters.get(i).copied().unwrap_or(r.end)
        };
        let mut pieces: Vec<Piece> = Vec::new();
        for g in glyphs
            .iter()
            .filter(|g| g.cluster >= r.start && g.cluster < r.end)
        {
            if pieces.last().map(|p| p.face) != Some(g.face) {
                pieces.push(Piece {
                    face: g.face,
                    glyphs: Vec::new(),
                    width_em: 0.0,
                });
            }
            let p = pieces.last_mut().expect("piece pushed above");
            p.width_em += g.adv;
            p.glyphs.push(KrillaGlyph::new(
                GlyphId::new(g.id),
                g.adv,
                g.x_off,
                g.y_off,
                0.0,
                (g.cluster - r.start)..(cluster_end(g.cluster) - r.start),
                None,
            ));
        }
        let width_em = pieces.iter().map(|p| p.width_em).sum();
        Line {
            pieces,
            width_em,
            text: text[r].to_string(),
        }
    }

    /// Segment by font coverage and shape each run. Glyph order is visual
    /// within a run (rustybuzz output), runs are in logical order.
    fn shape(&self, text: &str) -> Vec<G> {
        let mut out = Vec::with_capacity(text.len());
        let mut run_start = 0;
        let mut run_face: Option<usize> = None;
        for (i, c) in text.char_indices() {
            let face = self.pick(c, run_face);
            if run_face.is_some() && Some(face) != run_face {
                self.shape_run(text, run_start..i, run_face.unwrap_or(0), &mut out);
                run_start = i;
            }
            run_face = Some(face);
        }
        if let Some(face) = run_face {
            self.shape_run(text, run_start..text.len(), face, &mut out);
        }
        out
    }

    fn pick(&self, c: char, current: Option<usize>) -> usize {
        // Whitespace and controls stay in the current run to avoid needless splits.
        if c.is_whitespace() || c.is_control() {
            return current.unwrap_or(0);
        }
        self.faces.iter().position(|f| f.covers(c)).unwrap_or(0)
    }

    fn shape_run(&self, text: &str, r: Range<usize>, face: usize, out: &mut Vec<G>) {
        let f = &self.faces[face];
        let mut buf = rustybuzz::UnicodeBuffer::new();
        buf.push_str(&text[r.clone()]);
        buf.guess_segment_properties();
        let shaped = rustybuzz::shape(&f.rb, &[], buf);
        for (info, pos) in shaped.glyph_infos().iter().zip(shaped.glyph_positions()) {
            out.push(G {
                face,
                id: info.glyph_id,
                cluster: r.start + info.cluster as usize,
                adv: pos.x_advance as f32 / f.upem,
                x_off: pos.x_offset as f32 / f.upem,
                y_off: pos.y_offset as f32 / f.upem,
            });
        }
    }
}

fn trim_end(text: &str, r: Range<usize>) -> usize {
    let s = &text[r.clone()];
    r.start + s.trim_end().len()
}

/// Bounded cache of laid-out cells keyed by (column, bold, text). Report
/// columns such as status or currency repeat heavily; when the cache is full
/// it is cleared, which keeps memory bounded regardless of row count.
pub struct LayoutCache {
    map: HashMap<(usize, bool, String), Arc<Vec<Line>>>,
    cap: usize,
}

impl LayoutCache {
    pub fn new(cap: usize) -> Self {
        Self {
            map: HashMap::new(),
            cap,
        }
    }

    pub fn get_or(
        &mut self,
        key: (usize, bool, &str),
        f: impl FnOnce() -> Vec<Line>,
    ) -> Arc<Vec<Line>> {
        // Only short strings are worth caching (long ones rarely repeat).
        if key.2.len() > 64 || self.cap == 0 {
            return Arc::new(f());
        }
        let k = (key.0, key.1, key.2.to_string());
        if let Some(v) = self.map.get(&k) {
            return v.clone();
        }
        if self.map.len() >= self.cap {
            self.map.clear();
        }
        let v = Arc::new(f());
        self.map.insert(k, v.clone());
        v
    }
}
