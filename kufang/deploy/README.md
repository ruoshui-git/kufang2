# Kufang staging runbook

**Verified.** Root owns the staging deployment. The staging profile uses the Laravel production image for FPM and Nginx, the worker, the scheduler and one-shot tools. PostgreSQL 18.7 is digest-pinned. Only web joins the dedicated external `kufang-v2-edge` network. The database and tools use the project's internal backend. The profile publishes zero host ports. The six service caps total 1,280 MiB and 2 vCPUs. [D-055](../../docs/project/DECISIONS.md#d-055-stagingsample-server-authority-v2-runs-in-parallel-with-erpnext-2026-12-04) · [D-073](../../docs/project/contracts/M6.md#f--hardening-and-app-regression-acceptance) · [Staging Compose](compose.staging.yml)

## Prepare the release

**Recommendation.** Use the same integrated commit for the production image and the checkout containing the Compose and PostgreSQL support files on the staging host. Choose a unique tag for each image. Keep the current and preceding images on the host for rollback. Build and transfer the release with the following commands from the build checkout. Supply the authorized SSH target in `STAGING_SSH_TARGET`. [Production build target](../docker/Dockerfile), [release image check](deploy.sh)

```bash
export KUFANG_STACK=kufang2-m6-release
image_tag=$(git rev-parse --short=12 HEAD)
P3B_PROFILE=production kufang/run build
docker tag "$KUFANG_STACK-app:production" "kufang-v2:$image_tag"
docker save "kufang-v2:$image_tag" | ssh "$STAGING_SSH_TARGET" docker load
printf 'Release tag %s\n' "$image_tag"
```

## Initialize the host once

**Recommendation.** Root supplies the current shared Traefik container name and an unused RFC 1918 subnet. Run the commands below on the staging host. They add one internal bridge and one attachment to the existing Traefik. The ERPNext router, service, labels, containers and existing network attachments continue on their current configuration, and the dedicated bridge has lower gateway priority. Keep the public `websecure` entrypoint and `le` resolver in service with insecure forwarded-header trust disabled. Configure exact trusted forwarding sources if an authorized upstream proxy is present. Keep the added external network in Traefik's persistent container definition with gateway priority `-1` so it survives recreation, or reattach the replacement before activating Kufang. [Staging Compose](compose.staging.yml) · [Docker network create](https://docs.docker.com/reference/cli/docker/network/create/) · [Docker network connect](https://docs.docker.com/reference/cli/docker/network/connect/)

```bash
export KUFANG_PROJECT=kufang-v2 KUFANG_EDGE_NETWORK=kufang-v2-edge
read -r -p 'Shared Traefik container name: ' KUFANG_EDGE_TRAEFIK
read -r -p 'Unused edge IPv4 CIDR: ' KUFANG_EDGE_CIDR
read -r -p 'Public DNS name: ' KUFANG_PUBLIC_HOST
read -r -p 'Unused or existing Kufang backend IPv4 CIDR: ' KUFANG_DB_SUBNET
export KUFANG_PUBLIC_HOST KUFANG_EDGE_TRAEFIK KUFANG_EDGE_CIDR KUFANG_DB_SUBNET
docker network create --driver bridge --internal --ipv6=false \
  --subnet "$KUFANG_EDGE_CIDR" --label "net.kufang.edge-project=$KUFANG_PROJECT" "$KUFANG_EDGE_NETWORK"
docker network connect --gw-priority=-1 "$KUFANG_EDGE_NETWORK" "$KUFANG_EDGE_TRAEFIK"
# Fresh deployment only. For an existing state directory, edit its private settings as below.
kufang/deploy/deploy.sh init
```

**Verified.** Initialization writes an owner-only mode-600 `.env` to `${KUFANG_DEPLOY_DIR:-$HOME/.config/kufang/staging}` and refuses to overwrite it. The project, image repository, router and service default to `kufang-v2`. The dedicated bridge defaults to `kufang-v2-edge`. Upgrading existing staging uses the current project, repository, router, DB subnet, state directory and credentials. Set `KUFANG_EDGE_NETWORK`, `KUFANG_EDGE_CIDR` and `KUFANG_EDGE_TRAEFIK` in that private file and remove the obsolete `KUFANG_EDGE_PEER` assignment. Verify the existing ERPNext URL and the Kufang HTTPS login from authorized clients after activation. [Initialization](deploy.sh) · [Network checks](validate-edge.py)

**Verified.** Activation requires the named internal bridge, the matching owner label and the exact configured subnet. It checks other Docker networks for overlap and requires the authorized running Traefik as the only peer alongside any existing Kufang web container. Nginx uses the original TCP peer to decide whether to accept forwarded address and scheme. It passes the resolved values to PHP. [Network checks](validate-edge.py) · [Nginx peer check](../docker/web) · [FastCGI parameters](../docker/fastcgi.conf)

## Deploy and create the first administrator

**Recommendation.** Run the following on the staging host. Enter the tag printed by the release build. Before an existing deployment is upgraded, verify its matched DB and private-media recovery set. `up` stops web, worker and scheduler before starting or reconfiguring PostgreSQL. It reapplies the per-login logging policy through privileged role provisioning before running forward migrations and reopening the application. Run one-shot app commands through the same deployment lock so their DB sessions also drain. The M6 image must pass `GET /ready` before workers or the scheduler start. Keep Traefik's default Docker health filtering enabled. After activation, verify the actual HTTPS URL from an authorized client. [Release and migration flow](deploy.sh) · [Health checks](compose.staging.yml) · [Traefik Docker provider](https://doc.traefik.io/traefik/reference/install-configuration/providers/docker/)

```bash
read -r -p 'Loaded release tag: ' image_tag
kufang/deploy/deploy.sh up "$image_tag"
kufang/deploy/deploy.sh status
kufang/deploy/deploy.sh logs web db worker scheduler
```

## M6 physical backup and health

**Recommendation.** The local POSIX repository is the staging default. Build the backup image from the same integrated release as the app, and load it on the staging host before activation. The commands below run at the staging checkout once that backup image is loaded. Configure these paths and image references in the private staging `.env`. The existing `backup` and `restore` commands use logical PostgreSQL dumps. [Backup configuration](compose.backup.yml) · [M6 backup contract](../../docs/project/contracts/M6.md#a--backup-watermark-and-recovery)

```bash
# Build checkout, with the release tag selected above
docker build -f kufang/ops/backup/Dockerfile -t "kufang-v2-db:$image_tag" kufang
# Staging checkout, after loading that image
read -r -p 'Absolute owner-only writer settings path: ' KUFANG_BACKUP_WRITER_FILE
export KUFANG_BACKUP_IMAGE="kufang-v2-db:$image_tag"
scripts/m6/recovery/backup provision --file "$KUFANG_BACKUP_WRITER_FILE" --image "$KUFANG_BACKUP_IMAGE"
docker volume create kufang-v2_backup-repository
# Private deployment settings to add:
# KUFANG_BACKUP_WRITER_FILE=<chosen absolute path>
# KUFANG_BACKUP_IMAGE=kufang-v2-db:<loaded release tag>
# KUFANG_BACKUP_VOLUME=kufang-v2_backup-repository
# KUFANG_BACKUP_ARCHIVE_TIMEOUT=300
kufang/deploy/deploy.sh up "$image_tag"
kufang/deploy/deploy.sh backup-pitr bootstrap
kufang/deploy/deploy.sh backup-pitr status
kufang/deploy/deploy.sh operator ops-status
```

**Verified.** With a POSIX writer, the backup repository process has no network. PostgreSQL and the repository communicate over restricted local sockets. The backup status and restore marker volume is writable by the DB side and mounted read-only into web and the operator CLI. The repository volume is external to the application Compose lifecycle. An authorized S3 writer file selects an egress bridge confined to the repository process. The writer settings never enter the web, worker or scheduler. [POSIX and shared status wiring](compose.backup.yml) · [S3 network](compose.backup-s3.yml)

**Recommendation.** Set `KUFANG_BACKUP_ARCHIVE_TIMEOUT=300` in the private staging `.env` and activate it with the backup-enabled release. Under D-090 the default is 60, and the DB entrypoint accepts whole seconds from 60 to 300 before starting PostgreSQL. Each five-minute checkpoint forces a WAL switch. Monitor the combined watermark against the 15-minute RPO. Set `"retentionFullDays": 14` in each private writer, retention and reader JSON file. The default is 35 days and the accepted range is 1–365 whole days. The POSIX recovery launcher requires matching effective values across the supplied roles, and expiry uses the retention role's value. The 35-day media orphan protection still applies. [DB entrypoint](../ops/backup/db-start) · [Role settings](../ops/backup/settings.py) · [Backup and recovery](../../docs/ops/backup-recovery.md#roles-and-retention)

**Verified (implementation).** POSIX media checkpoints batch transfers and keep a private SQLite index keyed by opaque encrypted names, scoped to the repository identity and crypt configuration. After verifying plaintext length and SHA-256, they reuse proofs while device, inode, size and change time match. Each checkpoint scrubs up to 64 MiB and 256 cached inventory objects, oldest verification first. An oldest object larger than 64 MiB gets the whole scrub by itself, up to the 128 MiB media limit. Scrubs share the checkpoint deadline. Detection invalidates the proof before repair. Repair requires matching live bytes and a successful repository readback, or the checkpoint fails. SQLite corruption quarantines the index and rebuilds from verified readbacks. Restore independently verifies every required object. [Checkpoint publisher](../ops/backup/media.py) · [Scratch restore](../ops/backup/restore.py)

**Verified (implementation).** S3 checkpoints read back every unique inventory object in batches. The rclone 1.60.1 current-object listing lacks a guaranteed per-write identity. The publication lock stays held by rclone children when the publisher dies. On POSIX each attempt stages in its own pending directory and removes previous staging only after acquiring the lock. On S3 the shared local lock serializes the manifest existence check and upload across local publishers, including surviving `rcat` children. Manifest uploads send `If-None-Match: *` through the rclone HTTP transport using a single PUT. A target that honours conditional PUT prevents overwrites even across independent writers. [Checkpoint publisher](../ops/backup/media.py) · [rclone 1.60.1 S3 listing](https://github.com/rclone/rclone/blob/v1.60.1/backend/s3/s3.go#L3384) · [rclone 1.60.1 HTTP transport](https://github.com/rclone/rclone/blob/v1.60.1/fs/fshttp/http.go#L247-L260) · [Amazon S3 conditional writes](https://docs.aws.amazon.com/AmazonS3/latest/userguide/conditional-writes.html)

**Recommendation.** Verify conditional PUT behaviour on the chosen off-host target, enforce server-side immutability and measure S3 checkpoint performance before production use. A target that ignores the condition leaves independent writers and remotely completing requests able to race the local existence check. [D-076](../../docs/project/DECISIONS.md#d-076-m6-review-dispositions--steady-run-coverage-and-backup-isolation--root-decision-under-d-046-2026-12-07)

**Recommendation.** Run the same `backup-pitr bootstrap` command to seed an existing deployment. If the proof shows a verified full backup and WAL with a failed media step, retry with `backup-pitr checkpoint` and check the proof. Completed POSIX batches retain their readback proofs after a media timeout, and the retry reuses the existing full backup. Each attempt retains the 240-second repository deadline. Enable the timers after the combined checkpoint verifies. The index needs no provisioning or new setting. [Checkpoint proof and deadline](../ops/backup/backup.py) · [Batch evidence](../ops/backup/media.py)

**Verified (implementation).** `operator ops-status` runs the storage probe as the web user in the web container and passes the result to the separate operator service. The CLI honours it only with the operator database role, which has no private-media mount. Both HTTP status endpoints run the live storage probe. [Operator launcher](deploy.sh) · [Staging Compose](compose.staging.yml) · [CLI guard](../app/Console/Commands/OpsStatusCommand.php) · [HTTP endpoints](../app/Http/Controllers/OpsController.php)

**Recommendation.** Run `python3 scripts/m6/recovery/media-scale.py` from the repository root to measure bootstrap, two incremental checkpoints and scratch restore with 5,000 synthetic 512 KiB files. The disposable project uses loopback ports 8350–8359 and the staging repository caps. The script removes its project, scratch volumes and tagged images. [Scale drill](../../scripts/m6/recovery/media-scale.py)

**Recommendation.** After bootstrap, configure these staging host systemd timers with the deployment user, the absolute path to `deploy.sh` in the deployed checkout and the existing `KUFANG_DEPLOY_DIR` in each oneshot service. Set `Persistent=false` for the physical backup and expiry timers. Enable weekly expiry after reviewing a successful manual expiry. Allow enough disk space for the oldest surviving point's scratch restore and run expiry after the Sunday full verifies. The example allows 30 minutes for the full. These commands share the deployment lock. [Launcher](deploy.sh) · [D-077](../../docs/project/DECISIONS.md#d-077-m6-media-checkpoint-fix-staging-backup-schedule-and-production-sizing--root-decision-under-d-046-2026-12-07) · [Expiry procedure](../../docs/ops/backup-recovery.md#staging-posix-scratch-verification-and-expiry)

| Timer `OnCalendar` | Arguments to `deploy.sh` |
| --- | --- |
| `*-*-* *:00/5:00 UTC` | `backup-pitr checkpoint` |
| `Mon..Sat *-*-* 07:02:00 UTC` | `backup-pitr run --type diff` |
| `Sun *-*-* 07:02:00 UTC` | `backup-pitr run --type full` |
| `Sun *-*-* 07:32:00 UTC` | `backup-pitr expire --retention-file /absolute/private/retention.json --reader-file /absolute/private/reader.json` |

**Recommendation.** Check the combined recovery watermark and drill the selected destination before enabling media reclamation. For S3, use the S1 file schema with private writer credentials, separate retention and recovery credentials, and the authorized TLS endpoint. Provision the same dedicated repository volume for local staging state. Hardware-loss coverage depends on the owner's off-host target. [S1 writer settings](../ops/backup/settings.py) · [REQ-OPS-03](../../docs/project/REQUIREMENTS.md#operations-and-release-gates)

**Recommendation.** For the local POSIX repository, use `backup-pitr restore` to check a pinned checkpoint in fresh, network-isolated volumes and `backup-pitr expire` for controlled retention with separate reader and retention settings. Use `backup-pitr holds` to review durable holds. [Staging POSIX recovery commands](../../docs/ops/backup-recovery.md#staging-posix-scratch-verification-and-expiry)

**Verified.** The status CLI is the primary interface. To enable the internal HTTP endpoint, set `KUFANG_OPS_STATUS_TOKEN_HOST_FILE` to a private file that the app's container UID or group can read. It contains at least 32 printable non-space ASCII bytes and may end with a newline. The launcher mounts it read-only into web. The status listener is loopback-only inside web on port 8321. Traefik routes to 8320, and staging publishes no host ports for either listener. [Ops bearer mount](compose.ops-token.yml) · [Web service](compose.staging.yml)

**Verified.** An image without the M6 export-generation migration is refused if any committed export uses generated storage. The launcher checks before stopping live writers and again after quiescing them. Use a compatible forward repair or matched image, database and private-media restore in that case. The D-070 media guard also applies when the target predates M4. [Release guards](deploy.sh) · [Export layout query](m6-rollback.sql)

**Verified.** Migration `000018` replaces the per-point recovery-root table with presence spans. Deploy the matching app and backup DB images together. Rollback across this migration requires the matched pre-upgrade images, database and private media. [Span migration](../database/migrations/sql/000018_m6_recovery_root_spans.sql) · [Exact schema readiness check](../app/Domain/Ops/OpsStatus.php)

**Verified.** On an empty account table, D-059's operator command creates one account, grants it all frozen capabilities and writes one operator audit entry. Read the password with terminal echo disabled and supply one line on stdin. Sign in at the public HTTPS hostname, create ordinary accounts through `operator account-create` with their passwords on stdin and grant access from the administrator account. Use `operator password-reset --account UUID --reason REASON` from a terminal. `account-disable` and `account-enable` take the same account and reason arguments. [D-059](../../docs/project/DECISIONS.md#d-059-first-administrator-bootstrap-contract-issue-m2-06--root-decision-under-d-046-2026-12-04), [operator entry](../docker/operator)

```bash
read -r -p 'Initial administrator login: ' admin_login
set +x
IFS= read -r -s -p 'Initial administrator password: ' first_password
printf '\n' >&2
printf '%s\n' "$first_password" |
  kufang/deploy/deploy.sh operator account-create \
    --login "$admin_login" --reason 'Initial staging administrator' --first-admin
unset first_password
```

## Back up, upgrade and roll back

**Recommendation.** Run `backup` before each release and retain its returned path and the previous image tag. `backup` uses the read-only PostgreSQL role and writes a private timestamped custom-format archive to the deployment state's `archives/` directory. Back up the private media volume separately when attachment or report files must be recovered alongside the database. [Backup implementation](deploy.sh), [M1 backup role](../../docs/project/contracts/M1.md#postgresql-roles-and-migrations)

```bash
kufang/deploy/deploy.sh backup
kufang/deploy/deploy.sh up "$image_tag"
kufang/deploy/deploy.sh status
```

**Verified.** `migrate` reruns the forward deployment flow on the last successfully activated image. If a new `up` fails, inspect `status` and `logs`, fix the issue and retry `up` with that tag. For compatible releases, `rollback` starts the selected image with the existing database and media volumes. Use the matched recovery procedure below for an M4 downgrade with M4-only data. [Activation and rollback](deploy.sh)

```bash
read -r -p 'Previously loaded release tag: ' previous_tag
kufang/deploy/deploy.sh rollback "$previous_tag"
kufang/deploy/deploy.sh status
```

## Capture the matched pre-M4 release

**Recommendation.** Reserve a maintenance window and keep a mode-0700 backup directory outside the checkout. Record the running M3 image tag and ID and keep that exact local image available. Stop web, worker and scheduler before taking either backup. Keep these writers stopped through the upgrade so the database and media archives describe the same state. Keep the private deployment settings and keys with the recovery material. [D-070](../../docs/project/DECISIONS.md#L596), [Staging services and volumes](compose.staging.yml)

```bash
(
  set -euo pipefail
  umask 077
  state_dir=${KUFANG_DEPLOY_DIR:-$HOME/.config/kufang/staging}
  read -r -p 'New private backup directory: ' backup_set
  mkdir -m 700 -- "$backup_set"
  read -r KUFANG_IMAGE_TAG < "$state_dir/image-tag"
  export KUFANG_IMAGE_TAG
  source "$state_dir/.env"
  compose=(docker compose --env-file "$state_dir/.env" --project-name "$KUFANG_PROJECT"
    -f kufang/deploy/compose.staging.yml)
  image=$KUFANG_IMAGE_REPOSITORY:$KUFANG_IMAGE_TAG
  printf '%s\n' "$KUFANG_IMAGE_TAG" > "$backup_set/image-tag"
  docker image inspect --format '{{.Id}}' "$image" > "$backup_set/image-id"
  cp -- "$state_dir/.env" "$backup_set/deployment.env"
  "${compose[@]}" stop web worker scheduler
  archive=$(kufang/deploy/deploy.sh backup)
  cp -- "$archive" "$backup_set/database.dump"
  "${compose[@]}" run --rm --no-deps -T --user 0:0 --cap-add DAC_OVERRIDE --entrypoint tar web \
    --numeric-owner -cpf - -C /var/lib/kufang/private . > "$backup_set/private-media.tar"
  tar -tf "$backup_set/private-media.tar" >/dev/null
  cd -- "$backup_set"
  sha256sum image-tag image-id deployment.env database.dump private-media.tar > SHA256SUMS
)
```

## Restore the matched pre-M4 release

**Verified.** The deployment launcher checks the target image and refuses to activate a pre-M4 image over M4-only data. The check includes gallery metadata seeded by migration, preview and cleanup work created by the scheduler, and digest intents. It runs again after the writers stop. If the second check refuses, the writers remain stopped. Use the matched restore or reactivate the current M4 image to resume service. [D-070 and D-071](../../docs/project/DECISIONS.md#L596), [Rollback check](deploy.sh), [M4 data checks](m4-rollback.sql)

**Recommendation.** Verify the pre-M4 set and confirm that its image ID is loaded under the recorded tag. Recover into a fresh deployment state directory, Compose project and private subnet. Keep the original M4 state and volumes for investigation or forward recovery. Stop the old project before switching traffic so it releases the Traefik route. Restore the database, then restore all private media from the same set with its recorded numeric ownership and permissions before starting any app processes. Confirm HTTPS sign-in, inventory visibility and access to a retained original after startup. [D-070](../../docs/project/DECISIONS.md#L596), [Database restore](deploy.sh), [Private media mount](compose.staging.yml)

```bash
(
  set -euo pipefail
  umask 077
  read -r -p 'Matched pre-M4 backup directory: ' backup_set
  read -r -p 'Fresh recovery state directory: ' recovery_dir
  read -r -p 'Unused recovery project name: ' recovery_project
  read -r -p 'Unused private recovery subnet in CIDR notation: ' recovery_subnet
  (cd -- "$backup_set" && sha256sum -c SHA256SUMS)
  read -r restore_tag < "$backup_set/image-tag"
  source "$backup_set/deployment.env"
  [[ $(docker image inspect --format '{{.Id}}' "$KUFANG_IMAGE_REPOSITORY:$restore_tag") == \
    "$(cat "$backup_set/image-id")" ]]
  mkdir -m 700 -- "$recovery_dir"
  sed -e "s|^KUFANG_PROJECT=.*|KUFANG_PROJECT=$recovery_project|" \
      -e "s|^KUFANG_DB_SUBNET=.*|KUFANG_DB_SUBNET=$recovery_subnet|" \
      "$backup_set/deployment.env" > "$recovery_dir/.env"
  kufang/deploy/deploy.sh down
  unset KUFANG_PROJECT KUFANG_DB_SUBNET
  export KUFANG_DEPLOY_DIR=$recovery_dir KUFANG_IMAGE_TAG=$restore_tag
  kufang/deploy/deploy.sh restore "$backup_set/database.dump"
  docker compose --env-file "$recovery_dir/.env" --project-name "$recovery_project" \
    -f kufang/deploy/compose.staging.yml run --rm --no-deps -T --user 0:0 \
    --cap-add DAC_OVERRIDE --cap-add CHOWN --cap-add FOWNER --entrypoint /bin/sh web -ec '
      cd /var/lib/kufang/private
      test -z "$(find . -mindepth 1 ! -path ./.decode-lock -print -quit)"
      exec tar --numeric-owner --same-owner --same-permissions -xpf -
    ' < "$backup_set/private-media.tar"
  kufang/deploy/deploy.sh up "$restore_tag"
  kufang/deploy/deploy.sh status
)
```

## Restore a database into a fresh project

**Recommendation.** Before switching traffic, stop the original project with `down` to release its Traefik route. Preserve the original volumes and state. Choose a fresh project name, state directory and unused private subnet. Reuse the saved deployment settings and keys in the new private state file. When needed, restore the corresponding private media archive into the new project's media volume before making the recovered app available. The database restore uses the bootstrap role, restores the archived owners and permissions, and refuses an active deployment or nonempty Kufang schema. [Restore and removal commands](deploy.sh), [Persistent volumes](compose.staging.yml)

```bash
state_dir=${KUFANG_DEPLOY_DIR:-$HOME/.config/kufang/staging}
read -r -p 'Fresh, nonexisting recovery state directory: ' recovery_dir
read -r -p 'Unused recovery project name: ' recovery_project
read -r -p 'Unused private recovery subnet in CIDR notation: ' recovery_subnet
read -r -p 'Database archive path: ' archive
read -r -p 'Loaded image tag matching the archive: ' restore_tag
(
  set -e
  umask 077
  mkdir -m 700 -- "$recovery_dir"
  sed -e "s|^KUFANG_PROJECT=.*|KUFANG_PROJECT=$recovery_project|" \
      -e "s|^KUFANG_DB_SUBNET=.*|KUFANG_DB_SUBNET=$recovery_subnet|" \
      "$state_dir/.env" > "$recovery_dir/.env"
  kufang/deploy/deploy.sh down
  export KUFANG_DEPLOY_DIR=$recovery_dir
  kufang/deploy/deploy.sh restore "$archive"
  kufang/deploy/deploy.sh up "$restore_tag"
  kufang/deploy/deploy.sh status
)
```

## Remove the stack

**Verified.** `down` removes the project's containers and internal network and retains PostgreSQL and media. After verifying an independent copy of the data and state you intend to keep, use `down --volumes` to delete both named volumes. The dedicated external edge, Traefik, and the external backup repository volume have separate lifecycles. Archive the private state directory separately or remove it when decommissioning. [Removal command](deploy.sh), [Network and volume definitions](compose.staging.yml)

```bash
kufang/deploy/deploy.sh down
# Permanently delete this project's database and media volumes.
kufang/deploy/deploy.sh down --volumes
```

## Reproduce S4 locally

**Recommendation.** Use a local Docker context with Compose, Bash, OpenSSL, curl and Python 3. Run the following from the repository root. Set a separate M6 fixture namespace and bind TLS on a free loopback port in the assigned block, 8330–8339 for S4 or 8340–8349 for integration. It uses a disposable Traefik v3.7 bridge, a self-signed certificate and synthetic accounts. It translates the checked Compose labels to Traefik's file provider for the local TLS test. This leaves Docker-provider discovery and ACME issuance to root's staging check. The default rollback test derives a distinct image with identical code and schema. Pass an optional compatible previous production image as the second image argument for release-to-release verification. [Fixture](verify-local.sh), [Route checks](verify-compose.py)

```bash
env KUFANG_STACK=kufang2-m6-stage-build P3B_PROFILE=production kufang/run build
env KUFANG_STACK=kufang2-m6-stage-fixture KUFANG_VERIFY_PORT=8340 \
  scripts/m-gate.sh staging kufang2-m6-stage-build-app:production
docker image rm kufang2-m6-stage-build-app:production kufang2-m6-stage-build-frontend:local
```

**Recommendation.** The existing quality gate uses the named volume `$KUFANG_STACK-quality` for Pint and PHPStan. It persists across disposable tool containers and stack resets. To remove that cache for a particular stack, run `docker volume rm "$KUFANG_STACK-quality"` after all quality tool containers for that stack exit. [Launcher](../run), [D-056](../../docs/project/DECISIONS.md#d-056-php-toolchain-stays-composer--pint--larastan--pest-mago-on-watch--root-decision-under-d-046-2026-12-04)

## M4 upgrade and Web Push

**Recommendation.** Capture the matched pre-M4 release above, then use the standard staging upgrade entry point with the verified M4 image. The additive migrations create private export, saved-view, gallery and delivery records. The scheduler enqueues previews for current item images and checks opted-in expiry digests. The dedicated worker claims and runs all outbox jobs and has access to private media and the optional VAPID key. Existing stock and uploaded evidence need no replay. Leave `KUFANG_MEDIA_RETENTION_SECONDS` empty until M6 approves the backup/media horizon. When changing that setting, recreate both the worker and the scheduler through `up` so both use the current value. [M4 contract](../../docs/project/contracts/M4.md), [D-069](../../docs/project/DECISIONS.md#L588), [Worker and scheduler settings](compose.staging.yml)

**Recommendation.** Activate inbox alone with the default profile. To enable Web Push, generate a persistent VAPID pair after the M4 image is active. Use an operator-owned directory outside the repository with mode 0700. The generator writes a new mode-0600 JSON file and refuses to replace it.

```sh
kufang/deploy/deploy.sh operator push-keys-generate --output /absolute/private-directory/vapid.json
```

**Recommendation.** Set `KUFANG_PUSH_VAPID_SUBJECT`, the pair's `publicKey` as `KUFANG_PUSH_VAPID_PUBLIC_KEY`, and a comma-separated exact HTTPS push-service host allowlist as `KUFANG_PUSH_ALLOWED_HOSTS` in the deployment settings. Put a separate copy of the VAPID JSON at an absolute path accessible for reading by the worker's container UID or GID, with mode 0600 or 0640. Set `KUFANG_PUSH_VAPID_PRIVATE_KEY_HOST_FILE` to that path. The push Compose override mounts only the worker's copy and provides worker egress. Activate the image with these settings to apply the override. Device enrollment and testing run through the inbox. Rotating the pair requires users to enroll their devices again. [Push override](compose.push.yml), [M4 push contract](../../docs/project/contracts/M4.md#f--inbox-device-push-and-daily-digest).
