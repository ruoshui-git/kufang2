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

python3 scripts/m6/load/run.py timed-peak-with-backup \
  --revision "$M6_REVISION" --slot "$M6_SLOT" \
  --output "$M6_OUTPUT/timed-peak-with-backup.json" \
  --compose-overlay kufang/ops/backup/compose.yml \
  --prepare-backup-command 'scripts/m6/recovery/backup --project {project} bootstrap' \
  --backup-command 'scripts/m6/recovery/backup --project {project} run --type diff'
```

**Verified.** The default matrix runs steady and mixed peak at 1×, 10×
and 100×, with three 10× mixed peaks and a 100× mixed peak at the 1,536 MiB
stress cap. The 100× limit starts at fixture setup and includes warmup,
drain and verification. The backup case runs a matched 10× no-backup
peak and a verified differential backup with the same S1-enabled resource
allocation and pre-established repository. The generator and monitoring
run outside the measured service caps. [Case specifications](run.py) · [Limits](stack.py)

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

**Recommendation.** Run focused checks outside the benchmark slot as
capacity allows. The fixture smoke runs one request per representative
offer class and tests the PostgreSQL oracle against an omitted signed leg.
It uses V1 by default and accepts `--revision` for the integrated candidate.
It never runs the timed schedule. [Fixture smoke](check_fixture.py)

```sh
PYTHONDONTWRITEBYTECODE=1 python3 -m unittest discover -s scripts/m6/load -v
PYTHONDONTWRITEBYTECODE=1 python3 scripts/m6/load/check_fixture.py
```
