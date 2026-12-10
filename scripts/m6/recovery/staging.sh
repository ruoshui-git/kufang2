# Sourced by the staging deploy launcher and the POSIX recovery wrappers.
recovery_uuid='^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$'

recovery_fail() {
    printf '%s\n' "$*" >&2
    exit 2
}

staging_settings() {
    local file
    for file in "$@"; do
        [[ $file == /* && $file != *','* && -f $file && ! -L $file && -O $file &&
           $(stat -c %a -- "$file") == 600 ]] ||
            recovery_fail 'Use separate absolute, owner-only mode-600 POSIX settings files'
    done
    python3 - "$@" <<'PY'
import json
import os
import re
import sys

try:
    files = sys.argv[1:]
    identities = set()
    settings = []
    fields = ("repositoryId", "dbCipherPass", "mediaCryptPass", "mediaCryptSalt")
    for file in files:
        stat = os.stat(file)
        identities.add((stat.st_dev, stat.st_ino))
        with open(file, "rb") as stream:
            raw = stream.read(4097)
        data = json.loads(raw)
        values = tuple(data[field] for field in fields)
        retention = data.get("retentionFullDays", 35)
        if (len(raw) > 4096 or data["type"] != "posix"
                or not all(isinstance(v, str) and v and not any(c in v for c in "\r\n\0") for v in values)
                or type(retention) is not int or not 1 <= retention <= 365
                or not re.fullmatch(r"[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}", values[0])):
            raise ValueError
        settings.append((*values, retention))
    if len(identities) != len(files) or any(values != settings[0] for values in settings):
        raise ValueError
    print(settings[0][0])
except (OSError, ValueError, KeyError, TypeError):
    sys.exit("POSIX role files must be distinct and contain matching repository, encryption and retentionFullDays settings")
PY
}

staging_service() {
    local ids
    ids=$(docker ps -q --no-trunc --filter "label=com.docker.compose.project=$1" \
        --filter "label=com.docker.compose.service=$2" --filter 'label=com.docker.compose.oneoff=False') || return
    [[ $ids =~ ^[a-f0-9]{64}$ ]] || recovery_fail "Expected one running $2 in the exact Compose project $1"
    printf '%s\n' "$ids"
}

staging_source() {
    local project=$1 volume=$2 writer=$3 broker driver users mount control
    [[ $project =~ ^[a-z0-9][a-z0-9_-]*$ && $volume =~ ^[a-zA-Z0-9][a-zA-Z0-9_.-]+$ ]] ||
        recovery_fail 'Set KUFANG_PROJECT and an explicit KUFANG_BACKUP_VOLUME in the deployment .env'
    db=$(staging_service "$project" db)
    broker=$(staging_service "$project" backup-repository)
    driver=$(docker volume inspect --format '{{.Name}}:{{.Driver}}:{{.Scope}}:{{len .Options}}' "$volume")
    [[ $driver == "$volume:local:local:0" ]] || recovery_fail 'Expected a dedicated local Docker repository volume'
    users=$(docker ps -aq --no-trunc --filter "volume=$volume")
    [[ $users == "$broker" ]] || recovery_fail 'The configured repository volume must be dedicated to the source repository service'
    mount=$(docker inspect --type container --format '{{.HostConfig.NetworkMode}}{{range .Mounts}}{{if eq .Destination "/var/lib/kufang-backup-repository"}}:{{.Type}}:{{.Name}}:{{.RW}}{{end}}{{if eq .Destination "/run/secrets/kufang-backup-writer.json"}}:{{.Type}}:{{.RW}}:{{.Source}}{{end}}{{end}}' "$broker")
    # Docker orders mounts independently of the Compose file.
    if [[ $mount != "none:volume:$volume:true:bind:false:$writer" &&
          $mount != "none:bind:false:$writer:volume:$volume:true" ]]; then
        recovery_fail 'The running POSIX repository does not match the configured volume and writer file'
    fi
    control='{{range .Mounts}}{{if eq .Destination "/run/kufang-backup-control"}}{{.Type}}:{{.Name}}:{{.RW}}{{end}}{{end}}'
    [[ $(docker inspect --type container --format "$control" "$db") == "volume:${project}_backup-control:false" &&
       $(docker inspect --type container --format "$control" "$broker") == "volume:${project}_backup-control:true" ]] ||
        recovery_fail 'The running DB and repository do not share the expected Compose control volume'
    image=$(docker inspect --type container --format '{{.Image}}' "$db")
    [[ $image =~ ^sha256:[a-f0-9]{64}$ ]] || recovery_fail 'Cannot identify the running backup DB image'
}

staging_backup() {
    docker exec --user postgres "$db" python3 /opt/kufang-backup/backup.py "$@"
}
