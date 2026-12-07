#!/usr/bin/env bash
set +x
set -euo pipefail
umask 077

deploy_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
recovery_dir=$deploy_dir/../../scripts/m6/recovery
state=${KUFANG_DEPLOY_DIR:-$HOME/.config/kufang/staging}
env_file=$state/.env
release_file=$state/image-tag
action=${1:-}
if (($#)); then shift; fi
local_recovery=false

fail() {
    printf '%s\n' "$*" >&2
    exit 2
}

usage() {
    fail "Usage: $0 {init|up IMAGE_TAG|migrate|status|logs [SERVICE...]|backup|backup-pitr COMMAND ...|restore FILE|rollback IMAGE_TAG|operator COMMAND ...|down [--volumes]}"
}

refuse_hooks() {
    if [[ -v KUFANG_P3A_TEST_HOOKS ]]; then
        fail 'production refuses KUFANG_P3A_TEST_HOOKS'
    fi
}

validate_edge() {
    python3 "$deploy_dir/validate-edge.py" "$1" "$KUFANG_PROJECT" "$KUFANG_EDGE_NETWORK" \
        "${KUFANG_EDGE_TRAEFIK:-}" "${KUFANG_EDGE_CIDR:-}" "${KUFANG_DB_SUBNET:-}"
}

validate_settings() {
    [[ ${KUFANG_PUBLIC_HOST:-} =~ ^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$ && $KUFANG_PUBLIC_HOST == *.* ]] ||
        fail 'Set KUFANG_PUBLIC_HOST to the public DNS name without a scheme or port'
    [[ $KUFANG_ROUTER_NAME =~ ^[a-z0-9][a-z0-9-]*$ ]] ||
        fail 'Set KUFANG_ROUTER_NAME to a lowercase Traefik router and service name'
    [[ $KUFANG_PROJECT =~ ^[a-z0-9][a-z0-9_-]*$ && $KUFANG_EDGE_NETWORK =~ ^[a-z0-9][a-z0-9_.-]*$ ]] ||
        fail 'Set valid Docker project and edge network names'
    [[ ${KUFANG_EDGE_TRAEFIK:-} =~ ^[A-Za-z0-9][A-Za-z0-9_.-]*$ ]] ||
        fail 'Set KUFANG_EDGE_TRAEFIK to the authorized Traefik container name'
    [[ $KUFANG_IMAGE_REPOSITORY =~ ^[a-z0-9]+([._/-][a-z0-9]+)*$ ]] ||
        fail 'Set KUFANG_IMAGE_REPOSITORY to a local image repository without a tag'
    validate_edge settings
}

case "$action" in
    init|migrate|status|backup) (($# == 0)) || usage ;;
    up|rollback|restore) (($# == 1)) || usage ;;
    logs) ;;
    operator) (($# >= 1)) || usage ;;
    backup-pitr)
        case "${1:-}" in
            bootstrap|checkpoint|status) (($# == 1)) || usage ;;
            run) [[ $# == 3 && $2 == --type && ( $3 == full || $3 == diff ) ]] || usage ;;
            restore|expire) local_recovery=true ;;
            hold)
                [[ ( $# == 2 || ( $# == 4 && $3 == --point ) ) && ( $2 == restore || $2 == release ) ]] || usage
                local_recovery=true
                ;;
            holds) (($# == 1)) || usage; local_recovery=true ;;
            release) (($# == 2)) || usage; local_recovery=true ;;
            *) fail 'Use backup-pitr {bootstrap|checkpoint|status|run|restore|expire|hold|holds|release}' ;;
        esac ;;
    down) [[ $# == 0 || ( $# == 1 && $1 == --volumes ) ]] || usage ;;
    *) usage ;;
esac
refuse_hooks
mkdir -p -- "$state"
# Serialize release, backup, restore, operator and removal commands for this state directory.
exec 9>"$state/.lock"
flock 9

db_passwords=(
    KUFANG_BOOTSTRAP_DB_PASSWORD KUFANG_RUNTIME_DB_PASSWORD KUFANG_MIGRATION_DB_PASSWORD
    KUFANG_OPERATOR_DB_PASSWORD KUFANG_BACKUP_DB_PASSWORD KUFANG_WORKER_DB_PASSWORD
    KUFANG_DRAFT_WORKER_DB_PASSWORD
)

if [[ $action == init ]]; then
    [[ ! -e $env_file && ! -L $env_file ]] || fail 'Deployment .env already exists'
    KUFANG_PROJECT=${KUFANG_PROJECT:-kufang-v2}
    KUFANG_EDGE_NETWORK=${KUFANG_EDGE_NETWORK:-kufang-v2-edge}
    KUFANG_IMAGE_REPOSITORY=${KUFANG_IMAGE_REPOSITORY:-kufang-v2}
    KUFANG_ROUTER_NAME=${KUFANG_ROUTER_NAME:-kufang-v2}
    validate_settings
    temp=$(mktemp -- "$state/.env.XXXXXXXX")
    trap 'rm -f -- "$temp"' EXIT
    {
        for name in KUFANG_PROJECT KUFANG_PUBLIC_HOST KUFANG_EDGE_NETWORK KUFANG_EDGE_TRAEFIK KUFANG_EDGE_CIDR \
            KUFANG_DB_SUBNET KUFANG_IMAGE_REPOSITORY KUFANG_ROUTER_NAME; do
            printf '%s=%s\n' "$name" "${!name}"
        done
        for name in "${db_passwords[@]}" KUFANG_CURSOR_KEY_HEX; do
            value=$(openssl rand -hex 32)
            printf '%s=%s\n' "$name" "$value"
        done
        value=$(openssl rand -base64 32)
        printf 'KUFANG_APP_KEY=base64:%s\n' "$value"
    } > "$temp"
    mv -- "$temp" "$env_file"
    printf 'Initialized %s\n' "$env_file"
    exit
fi

[[ -f $env_file && ! -L $env_file && -O $env_file && $(stat -c %a -- "$env_file") == 600 ]] ||
    fail 'Run deploy.sh init or supply an owner-only mode-600 deployment .env'
# The operator owns this assignment file. Source it so its settings win over ambient values.
if [[ $local_recovery == true ]]; then
    unset KUFANG_PROJECT KUFANG_BACKUP_VOLUME KUFANG_BACKUP_WRITER_FILE
fi
set -a
# shellcheck source=/dev/null
source "$env_file"
set +a
refuse_hooks
if [[ $local_recovery == true && -z ${KUFANG_PROJECT:-} ]]; then
    fail 'Set KUFANG_PROJECT in the deployment .env'
fi
validate_settings

export KUFANG_IMAGE_TAG=unselected
if [[ -s $release_file ]]; then
    read -r KUFANG_IMAGE_TAG < "$release_file"
fi
compose=(docker compose --env-file "$env_file" --project-name "$KUFANG_PROJECT" -f "$deploy_dir/compose.staging.yml")
if [[ -n ${KUFANG_BACKUP_WRITER_FILE:-} ]]; then
    file=$KUFANG_BACKUP_WRITER_FILE
    [[ $file == /* && -f $file && ! -L $file && -O $file && $(stat -c %a -- "$file") == 600 ]] ||
        fail 'Set KUFANG_BACKUP_WRITER_FILE to an owner-only mode-600 regular file'
    target=$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["type"])' "$file" 2>/dev/null) ||
        fail 'Invalid backup writer settings'
    if [[ $local_recovery == true && ( $1 == restore || $1 == expire ) ]]; then
        [[ $target == posix && -n ${KUFANG_BACKUP_VOLUME:-} ]] ||
            fail 'Local scratch restore and expiry require a POSIX writer and explicit KUFANG_BACKUP_VOLUME in the deployment .env'
    fi
    export KUFANG_BACKUP_IMAGE=${KUFANG_BACKUP_IMAGE:-$KUFANG_PROJECT-db:backup}
    export KUFANG_BACKUP_VOLUME=${KUFANG_BACKUP_VOLUME:-${KUFANG_PROJECT}_backup-repository}
    compose+=(-f "$deploy_dir/compose.backup.yml")
    case "$target" in
        posix) ;;
        s3) compose+=(-f "$deploy_dir/compose.backup-s3.yml") ;;
        *) fail 'Select a POSIX or S3 backup writer target' ;;
    esac
fi
if [[ -n ${KUFANG_OPS_STATUS_TOKEN_HOST_FILE:-} ]]; then
    token_file=$KUFANG_OPS_STATUS_TOKEN_HOST_FILE
    [[ $token_file == /* && -f $token_file && ! -L $token_file && $(stat -c %a -- "$token_file") =~ ^6[04]0$ ]] ||
        fail 'Set KUFANG_OPS_STATUS_TOKEN_HOST_FILE to a private mode-600 or mode-640 regular file'
    compose+=(-f "$deploy_dir/compose.ops-token.yml")
fi
if [[ -n ${KUFANG_PUSH_VAPID_PRIVATE_KEY_HOST_FILE:-} ]]; then
    push_key=$KUFANG_PUSH_VAPID_PRIVATE_KEY_HOST_FILE
    [[ $push_key == /* && -f $push_key && ! -L $push_key && $(stat -c %a -- "$push_key") =~ ^6[04]0$ ]] ||
        fail 'Set an absolute path to a regular mode-600 or mode-640 VAPID private key file'
    compose+=(-f "$deploy_dir/compose.push.yml")
fi

select_image() {
    [[ $1 =~ ^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$ && $1 != unselected ]] || fail 'Supply a valid local image tag'
    KUFANG_IMAGE_TAG=$1
    local image=$KUFANG_IMAGE_REPOSITORY:$KUFANG_IMAGE_TAG image_env
    image_env=$(docker image inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$image") ||
        fail "Load the production image $image before deploying"
    if ! grep -Fxq P3B_PROFILE=production <<< "$image_env" || grep -q '^KUFANG_P3A_TEST_HOOKS=' <<< "$image_env"; then
        fail 'Staging requires a production image with test hooks absent'
    fi
}

start_database() {
    "${compose[@]}" up -d --wait --wait-timeout 90 db
}

bootstrap_roles() {
    local name
    {
        for name in "${db_passwords[@]:1}"; do
            printf '%s\n' "${!name}"
        done
        # The shared bootstrap reads two unused fixture credentials as well.
        printf '\n\n'
    } | "${compose[@]}" exec -T db /kufang-db/bootstrap
}

db_admin() {
    # Keep the bootstrap password inside the database container.
    # shellcheck disable=SC2016
    "${compose[@]}" exec -T db sh -ec '
        export PGPASSWORD=$POSTGRES_PASSWORD
        command=$1
        shift
        exec "$command" --no-password -U "$POSTGRES_USER" -d "$POSTGRES_DB" "$@"
    ' db-admin "$@"
}

start_application() {
    if ! "${compose[@]}" up -d --no-deps --wait --wait-timeout 75 web; then
        "${compose[@]}" stop web
        fail 'Web failed readiness and application services remain stopped'
    fi
    "${compose[@]}" up -d --no-deps --wait --wait-timeout 45 worker scheduler
}

image_features() {
    docker run --rm --pull=never --name "$KUFANG_PROJECT-compatibility" --network none --read-only \
        --memory=64m --cpus=0.15 --entrypoint /bin/sh "$KUFANG_IMAGE_REPOSITORY:$KUFANG_IMAGE_TAG" -ec '
            media=0 generation=0 readiness=0
            if [ -f /app/database/migrations/0001_01_01_000010_m4_media.php ]; then media=1; fi
            if [ -f /app/database/migrations/0001_01_01_000015_export_generation.php ]; then generation=1; fi
            if [ -f /app/app/Http/Controllers/OpsController.php ]; then readiness=1; fi
            printf "%s %s %s\n" "$media" "$generation" "$readiness"
        ' || fail 'Cannot verify target image compatibility'
}

guard_pre_m4_image() {
    local has_m4_writes
    local restore='See "Restore the matched pre-M4 release" in kufang/deploy/README.md.'
    has_m4_writes=$(db_admin psql -XqAt -v ON_ERROR_STOP=1 < "$deploy_dir/m4-rollback.sql") ||
        fail "Cannot verify M4 rollback safety. $restore"
    case "$has_m4_writes" in
        f) ;;
        t) fail "M4-only data exists. Refusing to activate a pre-M4 image over this database. $restore" ;;
        *) fail "Cannot verify M4 rollback safety. $restore" ;;
    esac
}

guard_pre_m6_exports() {
    local has_m6_exports
    has_m6_exports=$(db_admin psql -XqAt -v ON_ERROR_STOP=1 < "$deploy_dir/m6-rollback.sql") ||
        fail 'Cannot verify export layout compatibility. Use a matched restore or forward repair.'
    case "$has_m6_exports" in
        f) ;;
        t) fail 'M6 export generations exist. Use a matched restore or forward repair.' ;;
        *) fail 'Cannot verify export layout compatibility. Use a matched restore or forward repair.' ;;
    esac
}

guard_target_image() {
    if (( ! supports_media )); then guard_pre_m4_image; fi
    if (( ! supports_generation )); then guard_pre_m6_exports; fi
}

activate() {
    local mode=$1 tag=$2
    local features supports_media supports_generation supports_ready
    validate_edge network
    select_image "$tag"
    features=$(image_features)
    [[ $features =~ ^[01]\ [01]\ [01]$ ]] || fail 'Cannot verify target image compatibility'
    read -r supports_media supports_generation supports_ready <<< "$features"
    export KUFANG_WEB_HEALTH_PATH=/ready
    if (( ! supports_ready )); then KUFANG_WEB_HEALTH_PATH=/up; fi
    if (( ! supports_media || ! supports_generation )) &&
        [[ -n $("${compose[@]}" ps -q --status running db) ]]; then
        guard_target_image
    fi

    # Drain application logins before PostgreSQL can start with the new logging policy.
    "${compose[@]}" stop web worker scheduler
    start_database
    # Writers can commit between the preflight and shutdown. Check the quiesced database.
    guard_target_image
    if [[ $mode != rollback ]]; then
        bootstrap_roles
        "${compose[@]}" run --rm --no-deps -T migrate
    fi
    if ((supports_media)); then
        # A recorded M4 migration cannot backfill writes made by an intervening M3 image.
        db_admin psql -Xq -v ON_ERROR_STOP=1 < "$deploy_dir/m4-media-reconcile.sql" ||
            fail 'Cannot reconcile M4 media metadata. The application services remain stopped.'
    fi
    validate_edge network
    start_application
    temp=$(mktemp -- "$state/image-tag.XXXXXXXX")
    printf '%s\n' "$KUFANG_IMAGE_TAG" > "$temp"
    mv -- "$temp" "$release_file"
}

case "$action" in
    up) activate up "$1" ;;
    rollback)
        [[ $KUFANG_IMAGE_TAG != unselected ]] || fail 'Rollback requires a previously activated deployment'
        activate rollback "$1"
        ;;
    migrate) activate migrate "$KUFANG_IMAGE_TAG" ;;
    status)
        printf 'Selected image %s:%s\n' "$KUFANG_IMAGE_REPOSITORY" "$KUFANG_IMAGE_TAG"
        "${compose[@]}" ps --all
        ;;
    logs) "${compose[@]}" logs --tail=100 -- "$@" ;;
    backup)
        archives=$state/archives
        mkdir -p -- "$archives"
        timestamp=$(date -u +%Y%m%dT%H%M%S.%NZ)
        archive=$archives/kufang-$timestamp.dump
        temp=$(mktemp -- "$archives/.backup.XXXXXXXX")
        trap 'rm -f -- "$temp"' EXIT
        printf '%s\n' "$KUFANG_BACKUP_DB_PASSWORD" | "${compose[@]}" exec -T db \
            /kufang-db/psql-as pg_dump --no-password --username=kufang_backup --dbname=kufang --format=custom > "$temp"
        "${compose[@]}" exec -T db pg_restore --list < "$temp" >/dev/null
        mv -- "$temp" "$archive"
        printf '%s\n' "$archive"
        ;;
    backup-pitr)
        [[ -n ${KUFANG_BACKUP_WRITER_FILE:-} ]] || fail 'Configure a backup writer before running physical backup commands'
        if [[ $local_recovery == true ]]; then
            # This process keeps the deployment state lock while the wrapper runs.
            case "$1" in
                restore|expire)
                    "$recovery_dir/$1" --staging "$KUFANG_PROJECT" "$KUFANG_BACKUP_VOLUME" \
                        "$KUFANG_BACKUP_WRITER_FILE" "${@:2}"
                    ;;
                hold|holds|release)
                    # shellcheck source=scripts/m6/recovery/staging.sh
                    source "$recovery_dir/staging.sh"
                    db=$(staging_service "$KUFANG_PROJECT" db)
                    if [[ $1 == holds ]]; then
                        docker exec --user postgres "$db" psql -Xw -v ON_ERROR_STOP=1 -U kufang_physical -d kufang \
                            -c 'SELECT id, kind, point_id, created_at FROM kufang.m6_recovery_hold ORDER BY created_at, id;'
                    else
                        staging_backup "$@"
                    fi
                    ;;
            esac
        else
            if [[ $1 == bootstrap ]]; then
                "${compose[@]}" exec -T db /opt/kufang-backup/provision-db
            fi
            "${compose[@]}" exec -T --user postgres db python3 /opt/kufang-backup/backup.py "$@"
        fi
        ;;
    restore)
        [[ -f $1 && -r $1 ]] || fail 'Provide a readable PostgreSQL custom-format backup'
        [[ $KUFANG_IMAGE_TAG == unselected ]] || fail 'Restore requires a fresh deployment state directory and project'
        start_database
        existing=$(db_admin psql -X -At -c \
            "SELECT to_regnamespace('kufang') IS NULL AND to_regclass('public.migrations') IS NULL")
        [[ $existing == t ]] || fail 'Restore requires an empty Kufang database'
        bootstrap_roles
        db_admin pg_restore --exit-on-error --single-transaction < "$1"
        ;;
    operator)
        select_image "$KUFANG_IMAGE_TAG"
        flags=(-T)
        if [[ $1 == password-reset ]]; then
            [[ -t 0 && -t 1 ]] || fail 'password-reset requires a terminal'
            flags=()
        fi
        if [[ $1 == ops-status ]]; then
            web_storage_ready=0
            if timeout -k 1s 2s "${compose[@]}" exec -T --user www-data web timeout -k 1s 0.5s \
                php /app/app/Domain/Ops/ready_storage.php /var/lib/kufang/private >/dev/null 2>&1; then
                web_storage_ready=1
            fi
            flags+=(-e "KUFANG_OPS_WEB_STORAGE_READY=$web_storage_ready")
        fi
        if [[ $1 == push-keys-generate ]]; then
            [[ $# == 3 && $2 == --output && $(id -u) != 0 ]] ||
                fail 'Run operator push-keys-generate --output PATH as the deployment user'
            push_dir=$(realpath -e -- "$(dirname -- "$3")")
            push_name=$(basename -- "$3")
            [[ -d $push_dir && -O $push_dir && -w $push_dir && $push_dir != *:* && $push_name =~ ^[a-zA-Z0-9._-]+$ ]] ||
                fail 'Use an operator-owned output directory and a simple file name'
            [[ ! -e $push_dir/$push_name && ! -L $push_dir/$push_name ]] ||
                fail 'The key output file already exists'
            flags+=(--user "$(id -u):$(id -g)" --volume "$push_dir:/run/kufang-operator")
            set -- "$1" --output "/run/kufang-operator/$push_name"
        fi
        "${compose[@]}" run --rm --no-deps "${flags[@]}" operator "$@"
        ;;
    down)
        "${compose[@]}" --profile '*' down "$@"
        ;;
esac
