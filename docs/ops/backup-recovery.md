# Backup and recovery

**Verified.** M6 requires one recoverable database and media checkpoint with a 15-minute RPO and a two-hour RTO. The local POSIX repository covers logical loss while the host and repository volumes survive. The off-host target remains an owner decision. [M6 §§A–B](../project/contracts/M6.md#a--backup-watermark-and-recovery) · [D-072](../project/DECISIONS.md#d-072-m6-scope-and-plan--root-decision-under-d-046-2026-12-06)

## Provision and bootstrap

**Verified.** The optional local Compose overlay adds the backup DB image, `backup-repository` service and `backup-control`, `backup-status` and `backup-repository` volumes. It reuses the live PostgreSQL and private media volumes. The app and operator mount only the backup status volume, read-only. They receive no repository credentials or PostgreSQL filesystem access. [Local Compose overlay](../../kufang/ops/backup/compose.yml)

**Recommendation.** Build and record the DB and app image IDs with the release. Set `KUFANG_BACKUP_BUILD` to the immutable application build identity. Provision writer, expiry and reader configuration in private files outside the checkout. Synthetic POSIX setup uses this command. [Pinned Dockerfile](../../kufang/ops/backup/Dockerfile) · [Provisioning tool](../../scripts/m6/recovery/provision.py)

```bash
export KUFANG_STACK=kufang2-m6-example
export KUFANG_BACKUP_WRITER_FILE=/absolute/private/writer.json
export KUFANG_BACKUP_BUILD="$(git rev-parse HEAD)"
docker compose -p "$KUFANG_STACK" -f kufang/compose.yml -f kufang/ops/backup/compose.yml build db
scripts/m6/recovery/backup provision --file "$KUFANG_BACKUP_WRITER_FILE" --image "$KUFANG_STACK-db:backup"
```

**Recommendation.** Start the backup-enabled Compose project with the same DB and app credentials used for normal local startup. Run the existing role bootstrap and migrations before the first combined backup. The backup bootstrap creates and checks the stanza, takes a full backup and verifies the first combined checkpoint. Leave media reclamation unset until the verified catalog is reviewed. [Backup wrapper](../../scripts/m6/recovery/backup) · [Physical control SQL](../../kufang/ops/backup/control.sql)

```bash
scripts/m6/recovery/backup --project "$KUFANG_STACK" bootstrap
scripts/m6/recovery/backup --project "$KUFANG_STACK" status
```

**Recommendation.** In an exact, verified Compose project use these service commands. Staging lifecycle and configuration are owned by deployment automation. [Backup wrapper](../../scripts/m6/recovery/backup)

```bash
compose exec -T db /opt/kufang-backup/provision-db
compose exec -T --user postgres db python3 /opt/kufang-backup/backup.py bootstrap
```

## Roles and retention

**Verified.** PostgreSQL's archive command waits for pgBackRest to acknowledge each WAL segment. The backup DB reads `KUFANG_BACKUP_ARCHIVE_TIMEOUT`, with a default of `60` seconds. Only the local PostgreSQL OS identity reaches the writer broker through its Unix sockets. The physical SQL login uses local peer authentication and explicitly granted backup controls. The existing SQL backup user remains read-only and can take logical dumps. Normal backup runs disable automatic expiry. [PostgreSQL entrypoint](../../kufang/ops/backup/db-start) · [Writer boundary](../../kufang/ops/backup/repository.py) · [Backup controls](../../kufang/ops/backup/control.sql) · [PostgreSQL 18 WAL configuration](https://www.postgresql.org/docs/18/runtime-config-wal.html)

**Recommendation.** Set `KUFANG_BACKUP_ARCHIVE_TIMEOUT=300` in the private staging `.env` and recreate the backup DB container through deployment. Under D-090, the per-installation setting defaults to 60 and accepts integer seconds from 60 to 300. The DB entrypoint rejects invalid settings before PostgreSQL starts. Each five-minute checkpoint forces a WAL switch. Check the combined watermark against the 15-minute RPO. Set `"retentionFullDays": 14` in each private writer, retention and reader JSON file. The setting accepts whole days from 1 through 365 and defaults to 35. The POSIX recovery launcher requires matching effective values across the supplied roles. The retention role passes its value to pgBackRest on `expire`. Budget disk for the retained full and differential chains, their WAL and an isolated scratch restore. Media keeps its 35-day orphan horizon. [Deployment overlay](../../kufang/deploy/compose.backup.yml) · [Role settings](../../kufang/ops/backup/settings.py) · [Expiry runner](../../kufang/ops/backup/retention.py)

**Verified in source.** The pgBackRest repository server reachable from the DB container can return any repository option, including the cipher pass and, with an S3 target, the S3 access key and secret, and permits repository writes and removals. The optional ops status bearer is readable by the web process, and code running inside the web container can reach its internal listener. [Repository broker](../../kufang/ops/backup/repository.py) · [pgBackRest 2.60.1 option protocol](https://github.com/pgbackrest/pgbackrest/blob/release/2.60.1/src/config/protocol.c) · [Ops bearer mount](../../kufang/deploy/compose.ops-token.yml) · [Internal listener](../../kufang/docker/nginx.conf)

**Verified.** The repository starts with Docker CPU shares 2 and runs its children at nice 19 and idle I/O class 3. Inside the DB container the checkpoint controller, pgBackRest and the WAL archive command also run at nice 19 and idle I/O class 3. PostgreSQL itself retains its application quota and priority. [Repository Compose](../../kufang/ops/backup/compose.yml) · [Repository entrypoint](../../kufang/ops/backup/repository-start) · [Checkpoint controller](../../kufang/ops/backup/backup.py) · [WAL archive command](../../kufang/ops/backup/db-start)

**Verified in source.** Staging's systemd timers launch physical backups at 07:02 UTC, with a full on Sunday and a differential on other days. To change the staging schedule, edit `OnCalendar` for the weekly full and nightly differential timers, reload systemd and restart those timers. The local supervised `backup.py schedule` loop admits one successful physical backup per UTC day from 02:00 until 04:00 UTC and retries a failed backup on its next five-minute tick within that window. To change that window, edit the UTC hour bounds in `scheduled_backup()`, update its schedule test and rebuild the backup image. [Staging timer schedule](../../kufang/deploy/README.md#m6-physical-backup-and-health) · [Backup controller](../../kufang/ops/backup/backup.py) · [Schedule test](../../kufang/ops/backup/test_recovery.py)

**Recommendation.** Use one scheduler per installation and keep the independent media checkpoint timer at five minutes. Each explicit backup or checkpoint command returns a JSON proof with database, archive, media and checkpoint results. [Backup controller](../../kufang/ops/backup/backup.py)

**Recommendation.** Independently provision retention and recovery configuration with the matching `repositoryId`, pgBackRest cipher pass and rclone crypt material. Escrow recovery material separately. POSIX recovery mounts the raw repository read-only in the isolated runner. POSIX expiry executes with its separate filesystem identity under operator authorization. For S3 use `type: s3`, dedicated installation `prefix`, `bucket`, HTTPS `endpoint` host and optional port, `region`, and separate `accessKey` and `secretKey` per role. Scope the keys to that installation's `db` and `media` prefixes. Give archive/backup and copy writers the list, read and put operations they use, reserve expiry permissions for retention, and give the recovery reader list and get. Do not put key files in an image, environment or log. The S3 backend configuration is implemented and awaits a local endpoint exercise. [Role file parsing](../../kufang/ops/backup/settings.py) · [Expiry runner](../../kufang/ops/backup/retention.py) · [rclone crypt](https://rclone.org/crypt/)

**Verified.** The catalog protects the union of registered checkpoint roots via digest presence spans. Expiry drops closed spans whose end strictly precedes the oldest surviving point. With no surviving point it preserves the spans, and the expiry wrapper stops before media pruning. Restore, release and checkpoint holds persist in PostgreSQL. The live worker rechecks the catalog, age of all applicable orphan markers and the source/digest guards before unlink. Missing, stale or contradictory catalog data and any unmatched hold defer deletion. The 35-day minimum applies even if only the old scheduler or old worker setting is shorter. [Reclamation guard](../../kufang/app/Domain/Media/MediaRetention.php) · [Catalog SQL](../../kufang/database/migrations/sql/000018_m6_recovery_root_spans.sql) · [Expiry wrapper](../../scripts/m6/recovery/expire)

**Recommendation.** Run controlled repository expiry with the independent retention settings file after reviewing active restore and release pins. The process invalidates the current cleanup catalog before destructive work, processes the retained pgBackRest catalog and refreshes the verified checkpoint afterward. If expiry exits with an outstanding hold, investigate the physical manifests and retained roots before explicitly releasing it. [Expiry wrapper](../../scripts/m6/recovery/expire)

```bash
scripts/m6/recovery/expire --project "$KUFANG_STACK" --retention-file /absolute/private/retention.json \
  --reader-file /absolute/private/reader.json
```

## Verify and restore

### Staging POSIX scratch verification and expiry

**Recommendation.** Run these commands as the deployment user on the staging host from the deployed checkout, with the same `KUFANG_DEPLOY_DIR` used for bootstrap. Set `KUFANG_PROJECT`, `KUFANG_BACKUP_VOLUME` and `KUFANG_BACKUP_WRITER_FILE` in that state's private `.env`. The volume must be a dedicated local Docker volume. Provision separate owner-only mode-600 reader and retention files outside the checkout. For POSIX all three files use `type: posix` and the same `repositoryId`, `dbCipherPass`, `mediaCryptPass` and `mediaCryptSalt` values. [Staging launcher](../../kufang/deploy/deploy.sh) · [POSIX source and role validation](../../scripts/m6/recovery/staging.sh)

**Recommendation.** After bootstrap, use the verified bootstrap proof or take a new checkpoint as below. Run the check with at least 1 GiB available and a fresh scratch name starting with `kufang2-m6-`. Omit `--target-time` for the named restore point. For timestamp recovery, append `--target-time "$checkpoint_utc"` with the exact `checkpoint.cutoffAt` from the same proof. [Backup proof](../../kufang/ops/backup/backup.py) · [Restore command](../../scripts/m6/recovery/restore)

```bash
umask 077
evidence=$(mktemp -d)
reader=/absolute/private/reader.json
retention=/absolute/private/retention.json
scratch=kufang2-m6-staging-scratch
kufang/deploy/deploy.sh backup-pitr checkpoint > "$evidence/checkpoint.json"
# After confirming state=verified, use checkpoint.id from that proof.
checkpoint=$(python3 -c 'import json,sys; print(json.load(sys.stdin)["checkpoint"]["id"])' < "$evidence/checkpoint.json")
checkpoint_utc=$(python3 -c 'import json,sys; print(json.load(sys.stdin)["checkpoint"]["cutoffAt"])' < "$evidence/checkpoint.json")
kufang/deploy/deploy.sh backup-pitr restore --scratch "$scratch" --checkpoint "$checkpoint" \
  --reader-file "$reader" > "$evidence/restore.json" 2> "$evidence/restore.log"
kufang/deploy/deploy.sh backup-pitr holds
```

**Verified.** The restore acquires a durable pin in the source database. The scratch container runs the source DB's local image with no network and a read-only repository mount. PostgreSQL pauses at the selected target and the runner verifies WAL and required media bytes. The command leaves the scratch volumes and the hold for review. This verifies the physical DB and media set. Application authorization, replay, readiness and promotion of a matched release require separate review and procedures. [Restore wrapper](../../scripts/m6/recovery/restore) · [Physical runner](../../kufang/ops/backup/restore.py) · [M6 §§A–C](../project/contracts/M6.md#a--backup-watermark-and-recovery)

**Recommendation.** Review the private proof and the hold ID printed in the log. Preserve them on failure and keep the hold until repair or explicit abandonment. After review, use `release` with the matching hold ID. For a separate matched release set, create a release hold against its verified checkpoint and retain the returned ID until the set is retired. Remove a reviewed scratch set only when its volumes are no longer needed. Each `hold` is a separate operation that blocks expiry until released. [Hold commands](../../kufang/deploy/deploy.sh) · [Recovery admission](../../kufang/ops/backup/backup.py)

```bash
# Release the reviewed scratch restore hold.
kufang/deploy/deploy.sh backup-pitr release "$restore_hold_id"
docker volume rm "$scratch-postgres" "$scratch-media" "$scratch-status"
# Create and later release a matched-release hold when applicable.
kufang/deploy/deploy.sh backup-pitr hold release --point "$checkpoint"
kufang/deploy/deploy.sh backup-pitr release "$release_hold_id"
```

**Recommendation.** After a successful manual expiry, schedule a weekly systemd expiry timer after the verified Sunday full, with `Persistent=false` and room for an oldest-point scratch restore. The deployment guide gives an example at 07:32 UTC. Expiry shares the deployment lock with the host backup timer. Review `holds` first. Expiry acquires its own durable retention hold, invalidates the cleanup catalog, expires pgBackRest, verifies the oldest surviving combined point in fresh scratch volumes, prunes unreferenced media and publishes a fresh checkpoint. If the command fails, inspect `holds`, the retained catalog and the private logs before resolving any remaining hold. After a reviewed abandonment, explicitly release the matching retention hold and reverify the catalog before relying on the cleanup horizon. [Timer recommendation](../../kufang/deploy/README.md#m6-physical-backup-and-health) · [Expiry wrapper](../../scripts/m6/recovery/expire) · [Catalog update and holds](../../kufang/ops/backup/backup.py)

```bash
kufang/deploy/deploy.sh backup-pitr holds
kufang/deploy/deploy.sh backup-pitr expire --retention-file "$retention" --reader-file "$reader"
kufang/deploy/deploy.sh backup-pitr status
```

**Verified.** Scratch verification and expiry require the exact running source DB and repository service. If the DB cannot supply a live pin or retention hold, the command stops before starting a scratch or expiry container. Preserve the repository, inhibit expiry and escalate for incident recovery of the source catalog or a separately verified matched set. This path covers locally available POSIX repositories and individually verified checkpoints. [Source checks](../../scripts/m6/recovery/staging.sh) · [Restore admission](../../scripts/m6/recovery/restore) · [Expiry admission](../../scripts/m6/recovery/expire) · [M6 recovery contract](../project/contracts/M6.md#a--backup-watermark-and-recovery)

### Disposable drill

**Recommendation.** Run the native application drill from the integrated tree in the orchestrator's exclusive drill slot. Its setup builds the selected app revision and the POSIX backup layer and removes its disposable resources after the run. Keep the resulting aggregate report outside the checkout. [Integrated drill driver](../../scripts/m6/recovery/run.py)

```bash
M6_OUTPUT=$(mktemp -d)
python3 scripts/m6/recovery/run.py --revision "$(git rev-parse HEAD)" \
  --output "$M6_OUTPUT/physical-recovery.json"
```

**Verified.** The checkpoint takes a consistent live inventory before the marker, drains the assigned top-level XIDs visible in the first post-marker snapshot, and then reads the committed media journal. The union includes requirements for commits around the marker and transient references between checkpoints. No writer lock is acquired, so `barrierHeldMs` is zero. The controller closes WAL through the post-cutoff transaction used for time recovery, normalizes `pg_switch_wal()` when its return position includes only the next segment's page header, and selects the latest compatible full or differential backup. Each checkpoint lists every WAL object from that base through the new endpoint. It compares archived names and stored sizes through the previous verified endpoint. A pending archive marker (`.ready`) makes the proof wait for PostgreSQL to complete the push. It reads back segments with a completion marker (`.done`) or whose WAL file PostgreSQL has recycled or removed. It also accepts markerless local WAL once the repository returns the exact segment size. The proof tolerates archiver retries within the deadline. Archiver stats are advisory. No sample starts in the last 10 seconds of the deadline, leaving time for the readback. At the deadline, the proof names the waiting segment and reports the last available archiver failure name and time. An older segment or timeline history file can block the queue. A stats reset or archive command exit `127` can leave stats empty. The proof points to the PostgreSQL archiver log in that case. It reads back the endpoint and all new segments at their expected PostgreSQL segment size. Each attempt has a 240-second deadline that includes the wait and a 4,096-segment range limit. The private backup status volume caches the endpoint and archive fingerprint after manifest and catalog publication. The controller reuses the cache only for a registered checkpoint on the same repository, base, timeline and PostgreSQL system identifier. Scratch restore checks the entire pinned archive range before starting the selected base and confirms recovery paused at the requested target. The restore proof reports time to the verified pause as `replaySeconds`. [Checkpoint and archive proof](../../kufang/ops/backup/backup.py) · [Scratch restore](../../kufang/ops/backup/restore.py) · [Journal triggers](../../kufang/database/migrations/sql/000013_m6_recovery.sql) · [PostgreSQL 18 archiver statistics](https://www.postgresql.org/docs/18/continuous-archiving.html#BACKUP-ARCHIVING-WAL)

**Verified.** The endpoint cache requires no schema migration. The first checkpoint on a new base or with an absent cache reads back the full range. Existing manifests remain eligible for restore and receive the same archive presence check. If the full proof exceeds either bound, take a new physical backup in the off-hours window. [Checkpoint controller](../../kufang/ops/backup/backup.py) · [Scratch restore](../../kufang/ops/backup/restore.py)

**Recommendation.** Read `status.json` through the operator status command or the private app mount. Check full and differential timestamps, WAL/media verification times, combined cutoff, oldest recoverable point and last drill. Compare the combined age to 15 minutes. Expiry and interrupted operations can leave a hold requiring operator review. A retained watermark gives a previous point to check during an incident. [Status publication](../../kufang/ops/backup/backup.py) · [M6 status contract](../project/contracts/M6.md#e--monitoring-and-authorization)

**Recommendation.** Pin the desired checkpoint and preserve the matching build identity and its credentials. Run physical restore into a new scratch project with fresh volumes. Omit `--target-time` to recover to the named restore point. For PITR, use the exact UTC timestamp from the verified point. The runner checks that PostgreSQL paused at the expected target, recomputes the required inventory from the recovered DB, and SHA-256 verifies every restored file. Keep the restore marker, networks and ordinary deliveries blocked until DB, media, authorization and service checks finish. Retain a failed recovery pin while investigating. [Restore wrapper](../../scripts/m6/recovery/restore) · [Physical runner](../../kufang/ops/backup/restore.py)

```bash
scripts/m6/recovery/restore --project "$KUFANG_STACK" --scratch kufang2-m6-scratch \
  --checkpoint "$CHECKPOINT_ID" --reader-file /absolute/private/reader.json \
  --target-time "$CHECKPOINT_UTC"
# After verification or explicit abandonment of the scratch recovery:
scripts/m6/recovery/backup --project "$KUFANG_STACK" release "$RESTORE_HOLD_ID"
```

**Recommendation.** For the application drill, use a seeded-empty disposable project with the author's app build and its test hooks, an already bootstrapped local backup repository, an active app on the running slice's assigned loopback range, and a created stopped worker service. Stop the scheduler. The command exercises only synthetic access and material. Preserve the RPO/RTO JSON with the release gate. [Native recovery drill](../../scripts/m6/recovery/drill.py) · [M6 §G](../project/contracts/M6.md#g--test-list-and-frozen-contract-self-check)

```bash
scripts/m6/recovery/drill --project "${KUFANG_STACK}-disposable" \
  --origin http://127.0.0.1:8300 --reader-file /absolute/private/reader.json
```

**Verified.** The DB build inputs pin PostgreSQL 18.7, pgBackRest 2.60.1 and rclone 1.60.1. PostgreSQL uses the PostgreSQL License and pgBackRest and rclone use MIT. The base supplies the operating system and resulting image package manifests are available under `/usr/share/doc`. [Dockerfile](../../kufang/ops/backup/Dockerfile) · [PostgreSQL license](https://www.postgresql.org/about/licence/) · [pgBackRest license at 2.60.1](https://github.com/pgbackrest/pgbackrest/blob/release/2.60.1/LICENSE) · [rclone license at 1.60.1](https://github.com/rclone/rclone/blob/v1.60.1/COPYING)

## S3 operator configuration

**Verified.** The checked-in local restore and expiry wrappers use a network-disabled container. Their underlying runners accept the same role-specific repository settings and can address an S3-compatible target over TLS when launched on a separately provisioned recovery network. There is no networked staging reader or expiry wrapper. [Restore wrapper](../../scripts/m6/recovery/restore) · [Expiry wrapper](../../scripts/m6/recovery/expire) · [S3 configuration](../../kufang/ops/backup/settings.py)

**Recommendation.** Treat a networked invocation as operator configuration pending verification against an isolated endpoint. Keep the resource limits, fresh scratch volumes, read-only reader-key and pin mounts, and `restore.py --pin /run/secrets/kufang-recovery-pin.json` entrypoint from the local wrapper. Use the dedicated recovery network for endpoint access and no published ports. For expiry, use independent retention credentials with `retention.py expire` and `retention.py prune` under the durable source hold, and use the recovery reader for the oldest-point restore. Preserve the order and the source database commands in the local expiry wrapper. [Recovery runner](../../kufang/ops/backup/restore.py) · [Expiry order](../../scripts/m6/recovery/expire)
