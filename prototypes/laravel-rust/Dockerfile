FROM rust:1.100.1-bookworm AS toolchain
RUN apt-get update \
    && apt-get install -y --no-install-recommends sccache time \
    && rm -rf /var/lib/apt/lists/*
RUN rustup component add rustfmt clippy
WORKDIR /app
ENV CARGO_HOME=/cache/cargo \
    CARGO_TARGET_DIR=/cache/target \
    CARGO_BUILD_JOBS=2 \
    SCCACHE_DIR=/cache/sccache \
    SCCACHE_CACHE_SIZE=1G

FROM debian:bookworm-slim AS runtime
WORKDIR /app
EXPOSE 8320
ENTRYPOINT ["/cache/target/debug/kufang-p3a-laravel-rust"]

FROM python:3.13.11-slim-bookworm AS test-client
RUN pip install --no-cache-dir --no-deps \
    pg8000==1.31.5 python-dateutil==2.9.0.post0 scramp==1.4.6 asn1crypto==1.5.1 six==1.17.0
WORKDIR /tests
