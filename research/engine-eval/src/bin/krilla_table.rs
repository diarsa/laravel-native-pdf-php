// Usage: krilla_table <pages> <out.pdf> <font.ttf>  — measures krilla memory for a big simple table.
use krilla::geom::Point;
use krilla::page::PageSettings;
use krilla::text::{Font, TextDirection};
use krilla::Document;
use std::sync::Arc;
fn main() {
    let a: Vec<String> = std::env::args().collect();
    let pages: usize = a[1].parse().unwrap();
    let font = Font::new(Arc::new(std::fs::read(&a[3]).unwrap()).into(), 0).unwrap();
    let t = std::time::Instant::now();
    let mut doc = Document::new();
    let mut n = 1usize;
    for _ in 0..pages {
        let mut page = doc.start_page_with(PageSettings::from_wh(595.0, 842.0).unwrap());
        let mut s = page.surface();
        let mut y = 50.0;
        for (x, h) in [(40.0, "Invoice Number"), (160.0, "Customer"), (380.0, "Amount"), (480.0, "Status")] {
            s.draw_text(Point::from_xy(x, y), font.clone(), 10.0, h, false, TextDirection::Auto);
        }
        for _ in 0..40 {
            y += 18.0;
            let cells = [format!("INV-{n:07}"), format!("Customer {} Ltd. Ünïcødé", n % 9999), format!("{:.2}", n as f64 * 1.37), "paid".to_string()];
            for (x, c) in [40.0, 160.0, 380.0, 480.0].iter().zip(cells.iter()) {
                s.draw_text(Point::from_xy(*x, y), font.clone(), 9.0, c, false, TextDirection::Auto);
            }
            n += 1;
        }
        s.finish();
        page.finish();
    }
    let pdf = doc.finish().unwrap();
    std::fs::write(&a[2], &pdf).unwrap();
    eprintln!("krilla_ms={} bytes={}", t.elapsed().as_millis(), pdf.len());
}
