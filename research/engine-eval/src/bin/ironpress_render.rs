// Usage: ironpress_render <in.html> <out.pdf>
fn main() {
    let a: Vec<String> = std::env::args().collect();
    let html = std::fs::read_to_string(&a[1]).expect("read html");
    let t = std::time::Instant::now();
    let pdf = ironpress::html_to_pdf(&html).expect("render");
    std::fs::write(&a[2], pdf).expect("write");
    eprintln!("ironpress_ms={}", t.elapsed().as_millis());
}
