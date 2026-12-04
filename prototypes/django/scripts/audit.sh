#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."

requirements=$(mktemp)
trap 'rm -f "$requirements"' EXIT
uv export --locked --no-dev --no-emit-project --format requirements.txt -o "$requirements" >/dev/null
uv run --locked pip-audit --require-hashes -r "$requirements"
