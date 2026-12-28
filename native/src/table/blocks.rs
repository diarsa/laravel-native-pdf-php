//! Blocks drawn before the table (page 1, above the title) or after it
//! (below the last row): a letterhead, a summary, signatures.
//!
//! A block is a PDF (its first page is embedded as a vector XObject, so text
//! stays sharp and selectable) or a PNG/JPEG image. The caller renders HTML
//! to PDF first (e.g. a Blade letterhead on a page as tall as the letterhead)
//! and passes the file; the PHP package checks the path before it gets here.

use crate::error::{invalid, io, limit, Result};
use krilla::geom::{Size, Transform};
use krilla::image::Image;
use krilla::pdf::{Pdf, PdfDocument};
use krilla::surface::Surface;
use serde::Deserialize;
use std::path::PathBuf;
use std::sync::Arc;

use super::Align;

/// Largest block file read into memory.
const MAX_BLOCK_BYTES: u64 = 32 * 1024 * 1024;
/// Largest decoded image area (decompression bomb protection).
const MAX_IMAGE_PIXELS: u64 = 50_000_000;
/// CSS px to PDF points: images are placed at 96 dpi like in a browser.
const PX_TO_PT: f32 = 0.75;
const MM_TO_PT: f32 = 72.0 / 25.4;

#[derive(Deserialize, Debug, Clone)]
#[serde(deny_unknown_fields)]
pub(super) struct BlockSpec {
    path: PathBuf,
    /// Width in mm. Default: natural size (a PDF page's size, an image at
    /// 96 dpi), scaled down to the content width when wider.
    #[serde(default)]
    width_mm: Option<f32>,
    #[serde(default = "center")]
    align: Align,
}

fn center() -> Align {
    Align::Center
}

enum Content {
    Pdf(PdfDocument),
    Image(Image),
}

pub(super) struct Block {
    content: Content,
    pub(super) width: f32,
    pub(super) height: f32,
    align: Align,
}

impl Block {
    pub(super) fn load(spec: &BlockSpec, content_width: f32) -> Result<Block> {
        let what = format!("block {}", spec.path.display());
        let meta = std::fs::metadata(&spec.path).map_err(|e| io(&what, e))?;
        if meta.len() > MAX_BLOCK_BYTES {
            return Err(limit(format!("{what} is larger than 32 MB")));
        }
        let bytes = std::fs::read(&spec.path).map_err(|e| io(&what, e))?;

        let (content, natural_w, natural_h) = if bytes.starts_with(b"%PDF-") {
            let pdf = Pdf::new(Arc::new(bytes))
                .map_err(|e| invalid(format!("{what} is not a readable PDF: {e:?}")))?;
            let (w, h) = pdf
                .pages()
                .first()
                .map(|p| p.render_dimensions())
                .ok_or_else(|| invalid(format!("{what} has no pages")))?;
            (Content::Pdf(PdfDocument::new(Arc::new(pdf))), w, h)
        } else {
            let image = if bytes.starts_with(b"\x89PNG\r\n\x1a\n") {
                check_pixels(&what, &bytes)?;
                Image::from_png(bytes.into(), true)
            } else if bytes.starts_with(b"\xff\xd8") {
                check_pixels(&what, &bytes)?;
                Image::from_jpeg(bytes.into(), true)
            } else {
                return Err(invalid(format!("{what} must be a PDF, PNG or JPEG file")));
            }
            .map_err(|e| invalid(format!("{what} cannot be decoded: {e}")))?;
            let (w, h) = image.size();
            (
                Content::Image(image),
                w as f32 * PX_TO_PT,
                h as f32 * PX_TO_PT,
            )
        };

        if !(natural_w > 0.0 && natural_h > 0.0) {
            return Err(invalid(format!("{what} has no size")));
        }
        let wanted = match spec.width_mm {
            Some(mm) if mm.is_finite() && mm > 0.0 => mm * MM_TO_PT,
            Some(_) => {
                return Err(invalid(format!(
                    "{what}: width_mm must be a positive number"
                )))
            }
            None => natural_w,
        };
        let width = wanted.min(content_width);

        Ok(Block {
            content,
            width,
            height: natural_h * width / natural_w,
            align: spec.align.clone(),
        })
    }

    /// Draw with the top-left corner at y, aligned within [left, left + content_width].
    pub(super) fn draw(&self, s: &mut Surface, left: f32, content_width: f32, y: f32) {
        let x = match self.align {
            Align::Left => left,
            Align::Center => left + (content_width - self.width) / 2.0,
            Align::Right => left + content_width - self.width,
        };
        let Some(size) = Size::from_wh(self.width, self.height) else {
            return;
        };
        s.push_transform(&Transform::from_translate(x, y));
        match &self.content {
            Content::Pdf(doc) => s.draw_pdf_page(doc, size, 0),
            Content::Image(image) => s.draw_image(image.clone(), size),
        }
        s.pop();
    }
}

fn check_pixels(what: &str, bytes: &[u8]) -> Result<()> {
    let size =
        imagesize::blob_size(bytes).map_err(|e| invalid(format!("{what} cannot be read: {e}")))?;
    if (size.width as u64) * (size.height as u64) > MAX_IMAGE_PIXELS {
        return Err(limit(format!(
            "{what} is {}x{} pixels; the limit is 50 megapixels",
            size.width, size.height
        )));
    }
    Ok(())
}
