#!/bin/bash
set -euo pipefail

# A separate target directory gives an empty build cache without removing the
# executable used by the running prototype.
export CARGO_TARGET_DIR=/cache/measure-target
export RUSTC_WRAPPER=
trap 'rm -rf -- "$CARGO_TARGET_DIR"' EXIT
rm -rf -- "$CARGO_TARGET_DIR"
cargo fetch --locked
/usr/bin/time -v cargo build --locked "$@"
/usr/bin/time -v cargo build --locked "$@"
/usr/bin/time -v cargo test --locked "$@"
/usr/bin/time -v cargo test --locked "$@"
