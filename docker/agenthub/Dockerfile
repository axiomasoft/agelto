# agelto/docker/agenthub/Dockerfile — расширение официального образа AgentHub
ARG AGENTHUB_IMAGE=agenthub:runtime-document-analysis
FROM rust:1.100.1-bookworm AS kit
WORKDIR /src
COPY tools/estimates-kit .
RUN cargo build --locked --release

FROM ${AGENTHUB_IMAGE}
USER root
COPY --from=kit /src/target/release/agelto-estimates-kit /opt/capability-packs/agelto-estimates-kit/bin/agelto-estimates-kit
COPY resources/estimates/ai/skills /etc/agenthub/tenant-skills/agelto
COPY docker/agenthub/agenthub.agelto.toml /etc/agenthub/agenthub.toml
RUN chown -R root:root /opt/capability-packs/agelto-estimates-kit /etc/agenthub/tenant-skills \
    && chmod -R a+rX,go-w /opt/capability-packs/agelto-estimates-kit /etc/agenthub/tenant-skills
USER agenthub
