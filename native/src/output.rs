//! Input reading with hard size caps, and safe output writing.

use crate::error::{io, limit, Error, ErrorKind, Result};
use std::fs::OpenOptions;
use std::io::{Read, Write};
use std::path::Path;

/// Read the whole input (file path or `-` for stdin), refusing anything over `max` bytes.
pub fn read_capped(source: &str, max: u64) -> Result<Vec<u8>> {
    let mut buf = Vec::new();
    let n = if source == "-" {
        std::io::stdin().lock().take(max + 1).read_to_end(&mut buf)
    } else {
        std::fs::File::open(source)
            .map_err(|e| io(&format!("cannot open input {source}"), e))?
            .take(max + 1)
            .read_to_end(&mut buf)
    }
    .map_err(|e| io("cannot read input", e))?;
    if n as u64 > max {
        return Err(Error::new(
            ErrorKind::InputTooLarge,
            format!("input exceeds --max-input-bytes={max}"),
        ));
    }
    Ok(buf)
}

/// Write the finished PDF. The destination must not exist yet: `create_new`
/// (O_EXCL) refuses to follow a pre-planted file or symlink, so a predictable
/// temp path cannot be hijacked.
pub fn write_pdf(path: &Path, bytes: &[u8], max_bytes: Option<u64>) -> Result<()> {
    if let Some(max) = max_bytes {
        if bytes.len() as u64 > max {
            return Err(limit(format!(
                "PDF is {} bytes, over --max-output-bytes={max}",
                bytes.len()
            )));
        }
    }
    let write = || -> std::io::Result<()> {
        let mut f = OpenOptions::new().write(true).create_new(true).open(path)?;
        f.write_all(bytes)?;
        f.flush()
    };
    if let Err(e) = write() {
        let _ = std::fs::remove_file(path);
        return Err(io(&format!("cannot write {}", path.display()), e));
    }
    Ok(())
}

/// Count page objects in a PDF produced by krilla (pdf-writer emits page
/// dictionaries as plain, uncompressed objects).
pub fn count_pages(pdf: &[u8]) -> usize {
    let needle = b"/Type /Page";
    let mut count = 0;
    let mut i = 0;
    while let Some(pos) = find(&pdf[i..], needle) {
        let end = i + pos + needle.len();
        // Skip "/Type /Pages" (the page tree root).
        if pdf.get(end) != Some(&b's') {
            count += 1;
        }
        i = end;
    }
    count
}

fn find(hay: &[u8], needle: &[u8]) -> Option<usize> {
    hay.windows(needle.len()).position(|w| w == needle)
}
