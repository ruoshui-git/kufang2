#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."

builder=kufang2-p3a-s3-builder
mkdir -p results
# Cleanup only resources this invocation successfully created.
container_created=false
builder_created=false
cleanup() {
    if "$builder_created"; then docker buildx rm "$builder" >/dev/null; fi
    if "$container_created"; then docker rm -fv "$builder" >/dev/null; fi
}
trap cleanup EXIT
docker run --detach --name "$builder" --memory=768m --memory-swap=768m --cpus=1 \
    --privileged moby/buildkit:v0.27.1 >/dev/null
container_created=true
docker buildx create --name "$builder" --driver remote "docker-container://$builder" >/dev/null
builder_created=true

command=(docker buildx build --builder "$builder" --progress=plain --load --tag kufang2-p3a-s3-django:local .)
if [[ ${1:-} == --measure ]]; then
    python3 scripts/measure.py results/build-cold.json "$builder" -- "${command[@]}"
    python3 scripts/measure.py results/build-warm.json "$builder" -- "${command[@]}"
else
    "${command[@]}"
fi
