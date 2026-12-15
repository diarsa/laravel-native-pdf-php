// Usage: fulgur_render <in.html> <out.pdf> [font.ttf]
use fulgur::config::{Margin, PageSize};
use fulgur::engine::Engine;
fn main() {
    let a: Vec<String> = std::env::args().collect();
    let html = std::fs::read_to_string(&a[1]).expect("read html");
    let t = std::time::Instant::now();
    let mut b = Engine::builder().page_size(PageSize::A4).margin(Margin::uniform_mm(15.0));
    if let Some(f) = a.get(3) { let mut ab = fulgur::asset::AssetBundle::new(); ab.add_font_file(f).expect("font"); b = b.assets(ab); }
    let engine = b.build();
    engine.render_file(&html, &a[2]).expect("render");
    eprintln!("fulgur_ms={}", t.elapsed().as_millis());
}
