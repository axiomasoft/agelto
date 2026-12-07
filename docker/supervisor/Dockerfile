# syntax=docker/dockerfile:1

FROM rust:1-bookworm AS builder

WORKDIR /build
COPY tools/agelto-supervisor/Cargo.toml tools/agelto-supervisor/Cargo.lock* ./
COPY tools/agelto-supervisor/src ./src
RUN cargo build --release --locked 2>/dev/null || cargo build --release

FROM debian:bookworm-slim AS runtime

RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates \
    && rm -rf /var/lib/apt/lists/*

COPY --from=builder /build/target/release/agelto-supervisor /usr/local/bin/agelto-supervisor
COPY tools/agelto-supervisor/supervisor.example.toml /etc/agelto/supervisor.toml

ENTRYPOINT ["/usr/local/bin/agelto-supervisor"]
CMD ["run", "--config", "/etc/agelto/supervisor.toml"]
