#!/bin/bash
set -euo pipefail

# Separate targets measure a cold build and a cold test without disturbing the
# executable used by the running prototype.
measure=/cache/measure-target
export RUSTC_WRAPPER=
trap 'rm -rf -- "$measure"' EXIT
rm -rf -- "$measure"
cargo fetch --locked
export CARGO_TARGET_DIR="$measure/build"
/usr/bin/time -v cargo build --locked "$@"
/usr/bin/time -v cargo build --locked "$@"
export CARGO_TARGET_DIR="$measure/test"
/usr/bin/time -v cargo test --locked "$@"
/usr/bin/time -v cargo test --locked "$@"
