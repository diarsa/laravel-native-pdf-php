# Benchmark image: native-pdf, DomPDF, wkhtmltopdf and Chromium in one Linux
# environment. It uses a prebuilt Linux binary from dist/, built the same way
# as the release (compiling Stylo needs more than 2 GB RAM, more than typical
# Docker Desktop VMs have):
#   cd native && cargo zigbuild --release --target aarch64-unknown-linux-gnu.2.28   # or x86_64-…
#   mkdir -p dist && cp native/target/aarch64-unknown-linux-gnu/release/native-pdf dist/native-pdf-linux-aarch64
#   docker build -f benchmarks/docker/Dockerfile -t npdf-bench .
# Run with memory limits to reproduce the constrained results:
#   docker run --rm --memory=512m --memory-swap=512m -v "$PWD/benchmarks/results:/src/benchmarks/results" npdf-bench --label docker-512m
#   docker run --rm --memory=1g   --memory-swap=1g   -v "$PWD/benchmarks/results:/src/benchmarks/results" npdf-bench --label docker-1g
FROM php:8.4-cli-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends \
      python3 python3-pip unzip git chromium wkhtmltopdf time \
 && rm -rf /var/lib/apt/lists/* \
 && pip3 install --break-system-packages "pymupdf>=1.24"
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /src
COPY . .
ARG TARGETARCH
RUN arch=$([ "$TARGETARCH" = "arm64" ] && echo aarch64 || echo x86_64) \
 && mkdir -p native/target/release \
 && cp "dist/native-pdf-linux-$arch" native/target/release/native-pdf \
 && chmod +x native/target/release/native-pdf \
 && native/target/release/native-pdf version
RUN composer install --no-interaction --no-progress \
 && composer install -d benchmarks/engines --no-interaction --no-progress \
 && python3 benchmarks/fixtures/generate.py benchmarks/fixtures/out
ENTRYPOINT ["python3", "benchmarks/run.py", "--engines", "native-html,native-table,dompdf,wkhtmltopdf,chromium", "--docs", "invoice,table_10,table_100,table_500,table_1000,table_5000,report_10,report_100", "--repeat", "2", "--timeout", "300"]
