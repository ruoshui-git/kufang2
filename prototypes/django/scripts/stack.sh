#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."

credentials=results/compose.env
generate() {
    if [[ ! -f "$credentials" ]]; then
        mkdir -p results
        (umask 077
         python3 - >"$credentials" <<'PY'
import secrets

for role in ("OWNER", "RUNTIME", "READ"):
    print(f"P3A_{role}_PASSWORD={secrets.token_hex(32)}")
print(f"KUFANG_CURSOR_KEY_HEX={'0' * 64}")
PY
        )
    fi
}

compose() {
    docker compose --env-file "$credentials" "$@"
}

load_credentials() {
    # The file contains local hex credentials generated above.
    # shellcheck source=/dev/null
    source "$credentials"
}

case "${1:?specify up, test, contract, probes, reconcile, versions, measure, or down}" in
    up)
        generate
        ./scripts/build.sh
        compose up --no-build --wait
        ;;
    test)
        load_credentials
        owner="postgresql://p3a_owner:$P3A_OWNER_PASSWORD@db:5432/kufang"
        compose exec -T -e "KUFANG_TEST_OWNER_DSN=$owner" app python -m unittest -v tests.test_http
        ;;
    probes)
        compose exec -T db psql -X -v ON_ERROR_STOP=1 -U p3a_owner -d kufang -f /contract/probes.sql
        ;;
    reconcile)
        load_credentials
        compose exec -T -e "PGPASSWORD=$P3A_READ_PASSWORD" db \
            psql -X -v ON_ERROR_STOP=1 -h 127.0.0.1 -U p3a_reader -d kufang -f /contract/reconcile.sql
        ;;
    contract)
        load_credentials
        shared=../../prototypes/shared
        if [[ ! -f "$shared/pyproject.toml" ]]; then
            echo 'The shared runner becomes available after the integration branch includes S0.' >&2
            exit 1
        fi
        cd ../..
        uv run --locked --project prototypes/shared python -m p3a contract \
            --base-url "http://127.0.0.1:${P3A_HTTP_PORT:-8330}" \
            --read-dsn "postgresql://p3a_reader:$P3A_READ_PASSWORD@127.0.0.1:${P3A_DB_PORT:-8331}/kufang" \
            --seed-dsn "postgresql://p3a_owner:$P3A_OWNER_PASSWORD@127.0.0.1:${P3A_DB_PORT:-8331}/kufang" "${@:2}"
        ;;
    versions)
        compose exec -T app python -c 'import sys, django, psycopg, gunicorn; print(sys.version); print(django.get_version(), psycopg.__version__, gunicorn.__version__)'
        compose exec -T db psql -X -At -U p3a_owner -d kufang -c 'SHOW server_version'
        ;;
    measure)
        if [[ -e "$credentials" ]]; then
            echo 'Run make down before measuring from a fresh disposable database.' >&2
            exit 1
        fi
        generate
        trap './scripts/stack.sh down' EXIT
        ./scripts/build.sh --measure
        compose up --no-build --wait
        ./scripts/stack.sh versions
        ./scripts/stack.sh probes
        for phase in cold warm; do
            python3 scripts/measure.py "results/test-$phase.json" kufang2-p3a-s3-app kufang2-p3a-s3-db -- ./scripts/stack.sh test
        done
        ./scripts/stack.sh reconcile
        ;;
    down)
        if [[ -f "$credentials" ]]; then
            compose down --volumes --remove-orphans
            rm "$credentials"
        fi
        ;;
    *)
        echo "Unknown stack command $1" >&2
        exit 2
        ;;
esac
