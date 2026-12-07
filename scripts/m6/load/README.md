# M6 S2 load measurements

**Verified.** The frozen cases are `paired-capped-load` (INV-06/10/11/15/20/24)
and `timed-peak-with-backup` (ADV-14/20/30). The driver implements the §D
offered schedule using Python's standard library. Every run uses production PHP
with the existing isolated production-test profile. It creates independent
disposable volumes for the warmup and timed runs. [M6 contract §D/G](../../../docs/project/contracts/M6.md#d--load-method-and-contract-issue-m6-01) · [Driver](run.py) · [Offer and expected effect manifest](workload.py)

**Recommendation.** Run from a committed integration tree that includes S1
for backup overlap and S3 for readiness. Use a quiet orchestrator-granted
slot and put raw JSON in a private directory outside the repo. These commands
use the local Docker Unix socket. The two named load cases run serially.
Use the same inputs when comparing results. [Stack lifecycle](stack.py)

```sh
M6_OUTPUT=$(mktemp -d)
M6_REVISION=$(git rev-parse HEAD)
export KUFANG_M6_PORT_BLOCK=8340
python3 scripts/m6/load/run.py paired-capped-load \
  --revision "$M6_REVISION" --slot "$M6_SLOT" \
  --output "$M6_OUTPUT/paired-capped-load.json"

python3 scripts/m6/load/run.py checkpoint-only-peak \
  --revision "$M6_REVISION" --slot "$M6_SLOT" \
  --output "$M6_OUTPUT/checkpoint-only-peak.json" \
  --compose-overlay kufang/ops/backup/compose.yml \
  --prepare-backup-command 'scripts/m6/recovery/backup --project {project} bootstrap'

python3 scripts/m6/load/run.py timed-peak-with-backup \
  --revision "$M6_REVISION" --slot "$M6_SLOT" \
  --output "$M6_OUTPUT/timed-peak-with-backup.json" \
  --compose-overlay kufang/ops/backup/compose.yml \
  --prepare-backup-command 'scripts/m6/recovery/backup --project {project} bootstrap' \
  --backup-command 'scripts/m6/recovery/backup --project {project} run --type diff'
```

**Verified.** The default matrix runs steady and mixed peak at 1×, 10×
and 100×, with three 10× mixed peaks and a 100× mixed peak at the 1,536 MiB
stress cap. Use `--peak-only --scale 1 --scale 10` to rerun the four D-074 gating mixed peaks,
or `--peak-only --scale 100` for the two capacity peaks. The 10× report compares
each class's median p95 and p99 across its three repetitions. Each gated run
must sample every latency class. In gated steady runs, two CSV offers and
20 image offers are spread across the window alongside the regular mix.
The differential
pair reports performance separately from its correctness and backup proof.
The 100× limit starts at fixture setup and includes warmup,
drain and verification. The backup case runs a matched 10× no-backup
peak and a verified differential backup with the same S1-enabled resource
allocation and pre-established repository. The checkpoint-only case runs one
tick of the five-minute checkpoint cycle inside the 180-second peak, with its
first tick at second five. It verifies that the command skipped physical
backup and proved the combined WAL/media checkpoint. The generator and
monitoring run outside the measured service caps. [Case specifications](run.py) · [Limits](stack.py)

**Verified in source.** The load cases use a loopback-published nginx
fixture at the original load port (`8310` for S2, `8340` for integration).
It maps `admin`, `west`, `both` and `viewer` to `192.0.2.11` through
`192.0.2.14`, replaces the incoming `X-Forwarded-For` with the single mapped
address and rejects unknown selectors. The app accepts that header from the
fixture's exact `.4` bridge address. Its nginx still enforces one concurrent
upload per resolved address and eight globally. The fixture gets 32 MiB and
0.0625 vCPU from the app's allowance, and the observer records both services
under the same aggregate cap. An upload retries structured HTTP 503
`RETRYABLE` with the original key and bytes, capped at four attempts and ten
seconds to schedule retries from the first attempt. An attempt can finish
after that window. The upload gate measures from the scheduled offer, and the
report separately gives pool queue time and time from the first attempt.
The evidence post uses its own dispatch time. [Session](http_client.py) · [Ingress configuration](ingress.conf) ·
[Compose overlay](ingress.compose.yml) · [Limits](stack.py) ·
[Native upload limits](../../../kufang/docker/nginx.conf) · [Upload offer](workload.py)

**Recommendation.** For repeated local drills, set `KUFANG_M6_IMAGE_CACHE` to a
unique `kufang2-m6-*` image repository name. The driver reuses a cached image
only when its commit and profile labels match the requested build. The operator
owns removal of these cache tags after the last drill. [Image build](stack.py)

**Verified.** Fixture scale follows the cohort dimensions in §4. Every
cohort supplies 559 items, 112 places, 733 holding keys including 78
retained zeros, 655 opening lines, six lots and 2,992 gallery associations.
The fixture uses six shared synthetic PNG objects for the cohort galleries.
It reports distinct-object sizes and the deduplication ratio. The image
burst uses distinct 512 KiB originals. The separate history condition adds
20,000 effective events per cohort by paired transfers and verifies counts,
legs and unchanged final balances before capturing the app's actual SQL
with `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)`. [CONTRACTS §4](../../../docs/project/CONTRACTS.md#4-deterministic-seeds) · [Core fixture](core.sql) · [History fixture](history.sql) · [Plan collector](explain.php)

**Verified.** The oracle uses a deterministic expected ledger. Each
accepted key must have its recorded outcome, one event and one audit post
with exact signed legs, allocations and required evidence where applicable.
The comparison includes all full-key holdings, retained zeros, loan remainders,
serial custody, visible rows and the publication inventory. The report
checks ownership, frozen-scope revocation, private originals and exact
CSV content. The controlled workload includes concurrent exact replay,
changed-payload conflict, a count-boundary denial and a denied thousand-line
post with visible lines preceding the hidden line. [Workload and ledger checks](workload.py) · [Publication checks](measure.py)

**Verified.** JSON includes planned and completed offers, per-operation
sample sizes, offered-to-completion and separate HTTP times, worker
completion, error and status counts, database connections and lock waits,
queue lag, file/DB sizes, CPU and cgroup memory/swap/OOM evidence.
The S1 command must finish in the actual peak and produce a verified
WAL/media proof with cutoff LSN, timing and barrier metadata. The report
includes the writer hold, overlapping write latency and matched no-backup
differences. It treats inability to sample resource counters as missing
evidence. [Observers and proof checks](measure.py)

**Verified.** The load fixture runs four native worker loops with a one-second
sleep between claims. A production-test worker and its heartbeat subprocess
each retain a normal worker connection and a draft-worker connection after
checking the disposable marker. Four concurrent jobs can therefore hold eight
connections to each role. The native scheduler keeps another worker connection
in `schedule:work` and can add two, one for `schedule:run` and one for the tick
command. Six simultaneous jobs with heartbeats would need 35 application
connections once the scheduler and eight FPM children are included. The
fixture provisions nine runtime slots for the eight FPM children serving this
workload, which enqueues CSVs through `/reports`. It assigns twelve worker
slots, nine draft-worker slots and one slot each for the operator and backup
roles. Migration finishes before those limits apply. The observer records
application and total sessions against the 32 and 36 limits respectively.
[Worker entry point](../../../kufang/docker/worker) · [Marker checks](../../../kufang/app/Testing/TestServiceProvider.php) · [Heartbeat](../../../kufang/app/Domain/Jobs/Worker.php#L307) · [Scheduler](../../../kufang/routes/console.php) · [FPM](../../../kufang/docker/php-fpm.conf) · [CSV workload](workload.py#L292) · [Role limits](stack.py) · [Connection observer](measure.py)

**Verified.** A focused Docker check on production-test revision `d3129c5`
queued six synthetic CSVs via `/reports` and briefly blocked report preparation
and the scheduler heartbeat write with PostgreSQL locks. `pg_stat_activity`
showed eight worker and eight draft-worker sessions from the four jobs and their
heartbeat children, concurrent with three scheduler sessions. The old fixture
at `c9b515d` logged PostgreSQL role-limit refusals for both worker logins. The
revised fixture peaked at 19 application and 21 total sessions under each
memory cap and logged zero role-limit refusals. This check exercised connection
admission outside the timed workload and backup overlap.

**Recommendation.** Run the focused smoke in an authorized quiet slot before
the timed pair. Expect `ingress: 4 overlapping uploads admitted, 4 same-actor
overlaps denied, unknown selector rejected`. The smoke holds one partial body
per session simultaneously. Each overlapping request with the same selector
and a different incoming `X-Forwarded-For` must get `503 RETRYABLE`. Completing
each held body with invalid PNG bytes must get `415 UNSUPPORTED_MEDIA` from the
app, proving that all four held requests passed the limiter without recording
upload receipts. The subsequent image offer verifies a normal authenticated
upload and evidence receipt. The smoke also runs the other offer classes and
tests the PostgreSQL oracle against an omitted signed leg. It uses V1 by
default and accepts `--revision` for the integrated candidate. [Fixture smoke](check_fixture.py)

```sh
PYTHONDONTWRITEBYTECODE=1 python3 -m unittest discover -s scripts/m6/load -v
KUFANG_M6_PORT_BLOCK=8340 PYTHONDONTWRITEBYTECODE=1 \
  python3 scripts/m6/load/check_fixture.py --revision "$(git rev-parse HEAD)"
```
