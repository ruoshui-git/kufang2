# Staging deployment

**Verified.** Root operates the v2 Compose project `kufang-v2` behind the shared Traefik on the staging/sample server. v2 uses the former sample hostname. The ERPNext staging stack serves its existing uploads workflow and the old sample stack is stopped with its volumes retained. The recorded v2 baseline is M4 with RN-STG-05 and Web Push configured. The checkout's private environment notes hold host and access details. [Project state](../project/PROJECT_STATE.md#L13) · [D-055](../project/DECISIONS.md#L401)

## Deployment layout

**Verified.** The baseline Compose file defines web (Nginx and PHP-FPM), worker, scheduler, one-shot tools and PostgreSQL. Traefik's HTTPS router uses the public-host rule, `websecure` entrypoint, `le` resolver and web service label. Only web joins the edge. No staging service publishes a host port. Private media and PostgreSQL live on separate named volumes. [Staging Compose](../../kufang/deploy/compose.staging.yml)

**Verified source.** S4's edge implementation defaults the Compose project, image repository, router and service to `kufang-v2`, and the edge to `kufang-v2-edge`. The launcher checks a dedicated internal bridge, the ownership label, membership of the authorized running Traefik and any existing v2 web container, and the exact private CIDR with no overlap. The app/backend network stays untrusted. [S4 edge implementation `8472c20`](../../kufang/deploy/README.md#initialize-the-host-once) · [M6 §F and D-073 ruling 7](../project/contracts/M6.md)

**Recommendation.** Root supplies the shared Traefik container name and unused private IPv4 range. The new bridge has lower gateway priority. Preserve all existing ERPNext networks, routers and services, and persist the added attachment in Traefik's container definition for recreation. Verify both staging routes after activation. [Staging edge procedure](../../kufang/deploy/README.md#initialize-the-host-once)

```bash
export KUFANG_PROJECT=kufang-v2 KUFANG_EDGE_NETWORK=kufang-v2-edge
docker network create --driver bridge --internal --ipv6=false \
  --subnet "$KUFANG_EDGE_CIDR" --label "net.kufang.edge-project=$KUFANG_PROJECT" "$KUFANG_EDGE_NETWORK"
docker network connect --gw-priority=-1 "$KUFANG_EDGE_NETWORK" "$KUFANG_EDGE_TRAEFIK"
docker network inspect "$KUFANG_EDGE_NETWORK"
```

**Recommendation.** For existing staging update a private copy of its deployment file with `KUFANG_EDGE_NETWORK`, `KUFANG_EDGE_CIDR` and `KUFANG_EDGE_TRAEFIK` and remove `KUFANG_EDGE_PEER`. Preserve project, database subnet, volumes, router, public host and image identities and the prior deploy settings for rollback. Follow the integrated deployment README for final staging acceptance. [Staging edge procedure](../../kufang/deploy/README.md#initialize-the-host-once) · [D-073](../project/DECISIONS.md#L645)

## Release and backup acceptance

**Verified source.** The forward migration applies `000013_m6_recovery`, `000013_push_enrollment_proof`, `000014_ops_status` and `000015_export_generation`. They add the recovery journal and catalog, browser enrollment proof, scheduler heartbeat and export storage generation. Deployment reapplies the managed DB roles and logging settings before migrating. The initial checkpoint inventories existing private files against the already deployed data. The upgrade has no separate data import. [Migrations](../../kufang/database/migrations) · [Activation order](../../kufang/deploy/deploy.sh) · [Recovery catalog](../../kufang/database/migrations/sql/000013_m6_recovery.sql)

**Verified source.** The app needs its production image and the PostgreSQL 18.7 layer with pgBackRest 2.60.1 and rclone 1.60.1. Keep the existing DB and private media volumes. The local backup profile adds a dedicated external repository volume plus project-owned control and status volumes. Only the repository service mounts the repository writable. It communicates with the DB through Unix sockets and reads live private media through a read-only mount. The detailed ops bearer is optional for deployments that use the CLI. Code running inside the web container can read the bearer when mounted and reach the internal listener. [Backup image](../../kufang/ops/backup/Dockerfile) · [Staging backup Compose](../../kufang/deploy/compose.backup.yml) · [Internal bearer mount](../../kufang/deploy/compose.ops-token.yml)

1. **Recommendation.** Record the M6 checkout, production app image tag/ID and pinned pgBackRest PostgreSQL layer ID. Keep the previous images and verified matched pre-upgrade DB and media inventory. The first M6 activation needs a pre-M6 recovery set made with the already deployed release's procedure. Use the release's staging-accept verification on a disposable project before any staging change. [Baseline release instructions](../../kufang/deploy/README.md) · [M6 §§A, C](../project/contracts/M6.md)
2. **Recommendation.** Keep private deployment state outside the repo with an owner-only mode-0600 env file. Provision an independent ops bearer file, repository configuration, file-mounted encryption and access keys, and the existing worker-only VAPID private mount. Give repository writer, retention and recovery distinct authority. Preserve existing app, DB and cursor secrets during this upgrade. Mount a separate POSIX repository volume per project. The owner selects and provisions the eventual S3-compatible off-host target. [M6 §§A, E](../project/contracts/M6.md) · [Push Compose override](../../kufang/deploy/compose.push.yml)
3. **Recommendation.** Drain and migrate as in the [operator runbook](operator-runbook.md#release-and-rollback). Use `kufang/deploy/deploy.sh up "$image_tag"` with the loaded production tag, check `status` and `operator ops-status --json`, then verify HTTPS login, public `/ready`, public refusal of `/api/v1/ops/status`, private downloads, scheduler and queue recovery. Verify existing ERPNext staging routing separately under root authority. [Release launcher](../../kufang/deploy/deploy.sh) · [M6 §§C, E–F](../project/contracts/M6.md)
4. **Recommendation.** Provision the POSIX configuration offline with the command below. Set `KUFANG_BACKUP_WRITER_FILE`, `KUFANG_BACKUP_IMAGE` and `KUFANG_BACKUP_VOLUME` in the private deployment file. The writer settings hold the generated database and media encryption material and mount at `/run/secrets/kufang-backup-writer.json`. The DB publishes aggregate status to `/var/lib/kufang-backup-status`, which web and the operator mount read-only. [Image loading and volume creation](../../kufang/deploy/README.md#m6-physical-backup-and-health) · [M6 §§A, E](../project/contracts/M6.md)

   ```bash
   scripts/m6/recovery/backup provision --file "$KUFANG_BACKUP_WRITER_FILE" --image "$KUFANG_BACKUP_IMAGE"
   ```

   **Verified source.** After root activates the images, `backup-pitr bootstrap` provisions the DB-side configuration under the deployment lock, creates the stanza, runs the pgBackRest archive check and takes the first full backup. It then reads back contiguous WAL and the encrypted media inventory for the first combined checkpoint. Accept the bootstrap when it returns a verified proof and `status` shows the combined watermark. Recovery and expiry use separate identities. [Deploy command](../../kufang/deploy/deploy.sh#L286) · [Bootstrap and checkpoint](../../kufang/ops/backup/backup.py#L318) · [Restore and expiry](backup-recovery.md)

   ```bash
   kufang/deploy/deploy.sh backup-pitr bootstrap
   kufang/deploy/deploy.sh backup-pitr status
   ```

5. **Recommendation.** Confirm the expected combined watermark and test the release's restore command into a scratch project. Record the catalog point, matching image, WAL and media proof and authorization checks. Keep `KUFANG_MEDIA_RETENTION_SECONDS` unset until root verifies the recovery catalog on this environment. Same-host POSIX supports logical recovery. Off-host coverage remains open under REQ-OPS-03. [D-072](../project/DECISIONS.md#L628) · [D-073](../project/DECISIONS.md#L645)

## Rollback

**Recommendation.** On unsafe activation leave routing and delivery closed. Preserve the failed state and choose verified forward repair, compatible rollback or a matched image/DB/media restore via the [operator runbook](operator-runbook.md#release-and-rollback). Keep the pre-M4 D-070 guard during M6. Record the validated target, readiness and authorization evidence, and changes to routing or deployment settings before restoring public service. [M6 §C](../project/contracts/M6.md#c--release-transition-and-rollback) · [D-070](../project/DECISIONS.md#L596)
