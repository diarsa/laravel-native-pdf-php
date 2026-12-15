//! Paper size, orientation and margins shared by both modes.

use crate::error::{usage, Result};

pub const MM_TO_PT: f32 = 72.0 / 25.4;

#[derive(Debug, Clone, Copy, PartialEq)]
pub struct PageGeometry {
    pub width: f32,
    pub height: f32,
    /// top, right, bottom, left — in points.
    pub margin: [f32; 4],
}

impl PageGeometry {
    pub fn parse(paper: &str, landscape: bool, margin_mm: &str) -> Result<Self> {
        let (w_mm, h_mm) = paper_mm(paper)?;
        let (mut width, mut height) = (w_mm * MM_TO_PT, h_mm * MM_TO_PT);
        if landscape {
            std::mem::swap(&mut width, &mut height);
        }
        let margin = parse_margin(margin_mm)?;
        let g = Self {
            width,
            height,
            margin,
        };
        if g.content_width() < 36.0 || g.content_height() < 36.0 {
            return Err(usage("margins leave less than 0.5in of content area"));
        }
        Ok(g)
    }

    pub fn content_width(&self) -> f32 {
        self.width - self.margin[1] - self.margin[3]
    }
    pub fn content_height(&self) -> f32 {
        self.height - self.margin[0] - self.margin[2]
    }
}

/// Named sizes (ISO 216 / North American) or a custom `WIDTHxHEIGHT` in mm.
fn paper_mm(paper: &str) -> Result<(f32, f32)> {
    let p = paper.trim().to_ascii_lowercase();
    let named = match p.as_str() {
        "a3" => Some((297.0, 420.0)),
        "a4" => Some((210.0, 297.0)),
        "a5" => Some((148.0, 210.0)),
        "a6" => Some((105.0, 148.0)),
        "b4" => Some((250.0, 353.0)),
        "b5" => Some((176.0, 250.0)),
        "letter" => Some((215.9, 279.4)),
        "legal" => Some((215.9, 355.6)),
        "tabloid" | "ledger" => Some((279.4, 431.8)),
        "executive" => Some((184.15, 266.7)),
        _ => None,
    };
    if let Some(s) = named {
        return Ok(s);
    }
    let parts: Vec<&str> = p.split('x').collect();
    if parts.len() == 2 {
        if let (Ok(w), Ok(h)) = (parts[0].parse::<f32>(), parts[1].parse::<f32>()) {
            if (20.0..=5000.0).contains(&w) && (20.0..=5000.0).contains(&h) {
                return Ok((w, h));
            }
        }
    }
    Err(usage(format!(
        "unknown paper '{paper}': use a3, a4, a5, a6, b4, b5, letter, legal, tabloid, executive or WIDTHxHEIGHT in mm"
    )))
}

/// CSS-style shorthand in mm: "10", "10 20", "10 20 30", "10 20 30 40".
fn parse_margin(s: &str) -> Result<[f32; 4]> {
    let v: Vec<f32> = s
        .split_whitespace()
        .map(|x| x.parse::<f32>())
        .collect::<std::result::Result<_, _>>()
        .map_err(|_| usage(format!("invalid margin '{s}'")))?;
    if v.iter().any(|x| !x.is_finite() || *x < 0.0 || *x > 200.0) {
        return Err(usage(format!(
            "margin values must be between 0 and 200 mm: '{s}'"
        )));
    }
    let mm = match v.as_slice() {
        [a] => [*a, *a, *a, *a],
        [a, b] => [*a, *b, *a, *b],
        [a, b, c] => [*a, *b, *c, *b],
        [a, b, c, d] => [*a, *b, *c, *d],
        _ => return Err(usage(format!("invalid margin '{s}'"))),
    };
    Ok(mm.map(|x| x * MM_TO_PT))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a4_landscape_swaps_dimensions() {
        let g = PageGeometry::parse("A4", true, "10").unwrap();
        assert!(g.width > g.height);
        assert!((g.height - 210.0 * MM_TO_PT).abs() < 0.01);
    }

    #[test]
    fn margin_shorthand() {
        assert_eq!(
            parse_margin("1 2").unwrap(),
            [1.0, 2.0, 1.0, 2.0].map(|x| x * MM_TO_PT)
        );
        assert!(parse_margin("1 2 3 4 5").is_err());
        assert!(parse_margin("-1").is_err());
    }

    #[test]
    fn custom_and_invalid_paper() {
        assert_eq!(paper_mm("100x200").unwrap(), (100.0, 200.0));
        assert!(paper_mm("huge").is_err());
        assert!(paper_mm("1x1").is_err());
    }
}
