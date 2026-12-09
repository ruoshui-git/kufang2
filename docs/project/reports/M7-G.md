# M7 Phase 0 G gate evidence

## Gate layout

**Verified.** D-079 gives workers one warm-build gate for Pint, Larastan, Vue type checking and ESLint, with an optional Pest or Playwright slice. The milestone gate builds dev, production-test and production concurrently, once per profile with `--no-cache`. The dev build also tags its cached frontend stage for static checks and the dependency audit. Quality and publication checks run once against the committed source. [D-079](../DECISIONS.md#d-079-gate-levels-de-duplication-and-parallel-tests--owner-answers-2026-12-08) · [Gate dispatch](../../../scripts/m-gate.sh) · [Launcher](../../../kufang/run)

| Verified milestone profile | Host ports, all on loopback | Suites |
| --- | --- | --- |
| Dev, three disposable projects | 8380/8381, 8382/8383, 8384/8385 | Three concurrent Pest shards. Reset all three stacks, then one Playwright invocation with three workers. |
| Production-test | 8390/8391, 8392/8393 for ingress | Role and disposable-marker checks, 87 canonical SQL probes, ingress tests, 45 shared database tests, one independent runner. |
| Production | 8396/8397 | Test-hook refusal, real-clock HTTP smoke, three native tests tagged `production`. |

**Verified.** Each Pest process runs a disjoint file shard in its own Compose project with its own PostgreSQL instance, app, test push mock and media volume. Pest's locked shard implementation keeps scenarios from one file together, including the shared `beforeAll` fixture in InventoryTest. The three hooks-on shard counts are combined and checked against the 474-test, 15,816-assertion M6 floor. The old gate's hooks-on Pest command excluded the three `production`-tagged tests. The production profile runs those separately against its hooks-off app. [Old gate and launcher at `fcd0af8`](https://github.com/ruoshui-git/kufang2/blob/fcd0af8/kufang/run#L412-L425) · [Inventory fixture](../../../kufang/tests/Feature/InventoryTest.php#L59) · [Production tests](../../../kufang/tests/Feature/ProductionProfileTest.php) · [M6 record](../TASK_LEDGER.md#L166)

**Verified.** The initial three-shard run hit `PostgreSQL did not observe writer reaching its gate` in the export publication race. The single-case run with the old fixture passed with 31 assertions. The fixture now claims the specific export's outbox row and gives the worker and its renderer up to ten seconds to reach the same advisory lock. This case still verifies that the worker is blocked before revoking the grant. Other barrier callers keep the five-second observation timeout. [Export race](../../../kufang/tests/Feature/M4Blackbox/ExportsTest.php#L282) · [Worker fixture](../../../kufang/tests/Feature/M4Blackbox/Support.php#L144) · [Barrier](../../../kufang/tests/Feature/M5Blackbox/Http.php#L121)

**Verified.** Playwright binds each stable `parallelIndex` to one of the freshly reset dev projects. Browser HTTP, seed SQL and the fixture's `worker-once` use that worker's endpoint. Existing specs import the worker fixture and ESLint requires that import for future specs. The four existing mobile/CSP skips remain in the specs. [Fixture routing](../../../kufang/tests/browser/worker-fixture.ts) · [SQL and CLI fixtures](../../../kufang/tests/browser/fixtures.ts) · [ESLint](../../../kufang/eslint.config.mjs) · [Export skips](../../../kufang/tests/browser/m4-exports.spec.ts) · [Dev CSP skip](../../../kufang/tests/browser/m6-accessibility.spec.ts)

**Verified.** Initial browser traces showed Compose trying to recreate an active worker network because the outer launcher's network prefix reached another worker. The fixture clears the outer network and proxy settings before invoking `worker-once` so the launcher derives them from the selected worker's port. [Fixture environment](../../../kufang/tests/browser/fixtures.ts#L148) · [Launcher defaults](../../../kufang/run#L44)

**Verified.** The parallel accessibility pilot also caught the correction editor autosaving between the focus check and the overflow audit. The test waits for the persisted draft URL before running the existing audit. Its focus, axe, overflow and screenshot checks remain in the same case. [Correction keyboard audit](../../../kufang/tests/browser/m6-accessibility.spec.ts#L443)

**Verified.** The first full-gate attempt exercised both production profiles concurrently and the frozen refusal probe found the live `-production-test` app under the `-production` prefix. The gate now uses a disjoint Docker name for production-test while keeping the optimized profile and refusal probe. [Namespace assignment](../../../scripts/m-gate.sh#L51) · [Frozen refusal probe](../../../prototypes/shared/src/p3a/p3b_production.py#L24)

**Verified.** The gate checks available memory before starting stacks. Compose caps each app at 768 MiB, DB at 384 MiB and native test container at 512 MiB. The host-side independent runner, ingress checks and shared Python suite use a transient systemd scope capped at 512 MiB with swap disabled. Static tooling retains its existing PHP and frontend limits. There are at most five disposable projects in a milestone run. [Compose caps](../../../kufang/compose.yml) · [Native test cap](../../../kufang/compose.disposable.yml) · [Gate](../../../scripts/m-gate.sh) · [Runner scope](../../../kufang/run)

## Reproduce the gates

**Recommendation.** Run on the project's WSL2 Docker host with a systemd user session, pnpm, uv and registry access. Choose the first of two consecutive ports in the worker's assigned block. Paths after the slice name are passed to its test runner. Use `worker check` for a static-only change. [M7 resource and port rules](../briefs/M7-orchestrator.md#constraints) · [Gate usage](../../../scripts/m-gate.sh)

```bash
KUFANG_STACK=kufang2-m7-worker-example P3A_HTTP_PORT=8304 \
  scripts/m-gate.sh worker pest tests/Feature/OpsStatusTest.php

KUFANG_STACK=kufang2-m7-worker-example P3A_HTTP_PORT=8304 \
  scripts/m-gate.sh worker browser tests/browser/m4-media.spec.ts
```

**Verified.** The previous script requires an M1–M6 stack prefix. The baseline uses `fcd0af8`, a fresh clone, and ordinary worker ports 8300–8303. The old `all` run retains its images and quality volume, so remove only its measurement namespace after the command has exited. The new `milestone` command owns cleanup and emits a private report directory per run. [Old gate](https://github.com/ruoshui-git/kufang2/blob/fcd0af8/scripts/m-gate.sh) · [New gate](../../../scripts/m-gate.sh)

```bash
checkout=$PWD
measurement=$(mktemp -d)
git clone --no-local "$checkout" "$measurement/old"
git -C "$measurement/old" checkout --detach fcd0af8
(
  cd "$measurement/old"
  export KUFANG_STACK=kufang2-m6-m7baseline P3A_HTTP_PORT=8300
  export KUFANG_GATE_REPORTS=$measurement
  /usr/bin/time -f 'old-total wall=%e sec' scripts/m-gate.sh all
)
docker volume rm kufang2-m6-m7baseline-quality
docker image rm kufang2-m6-m7baseline-app:dev kufang2-m6-m7baseline-app:production-test \
  kufang2-m6-m7baseline-app:production kufang2-m6-m7baseline-frontend:local

candidate=$(git rev-parse HEAD)
for run in 1 2 3; do
  git clone --no-local "$checkout" "$measurement/new-$run"
  git -C "$measurement/new-$run" checkout --detach "$candidate"
  (
    cd "$measurement/new-$run"
    KUFANG_STACK="kufang2-m7-measure-$run" KUFANG_GATE_REPORTS="$measurement" \
      /usr/bin/time -f 'milestone-total wall=%e sec' scripts/m-gate.sh milestone
  ) || break
done
```

## Verification by suite

| Verified WSL2 run | Result | Command and evidence |
| --- | --- | --- |
| Fresh-clone worker at `623bf09` | Exit 0 in 371.53 s. Warm build 260 s, stack startup 16 s, Pest 3 s, static checks 104 s and cleanup 4 s. Pest 7 passed, 58 assertions. | `scripts/m-gate.sh worker pest tests/Feature/OpsStatusTest.php` with the worker variables above. The `quality.log` shows Pint, Larastan, `vue-tsc` and ESLint passing. |
| Revised export publication fixture | Three focused invocations each passed 1 test with 31 assertions. | `kufang/run test --colors=never tests/Feature/M4Blackbox/ExportsTest.php --filter 'publication rechecks a grant revoked after the export was rendered'` |
| Three concurrent Pest processes with fixtures at `ef1f826` | 474 tests and 15,816 assertions passed. The three processes recorded 145/4,705, 115/4,764 and 214/6,347. Their Pest wall times were 395.49 s, 382.84 s and 506.80 s. | `kufang/run test --colors=never --fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete --shard=N/3` concurrently on three disposable dev stacks. The images used the untouched baseline app with the revised PHP fixture files. |
| Three-worker browser proof at `ef1f826` | 150 passed, 4 skipped, 0 failed, 0 flaky. Total 528.23 s, with 500.50 s in Playwright. | `kufang/run browser` from a fresh candidate clone, with three reset dev stacks tagged from the baseline app image and the worker endpoint map. `results.json` has two D-012 phone export skips and two dev CSP skips. |
| Production-test suite proof at `bb52d4a` | Role and marker checks passed. SQL probes 87/87. Ingress passed. Shared database tests 45/45. Runner 84 passed, 0 failed, 3 deferred, with 5,146 allowed, 1,073 denied, 39,747 assertions, 14 retries and 0 reconciliation failures. | `kufang/run verify-roles`, `probes`, `verify-ingress`, `shared-tests --database` and `contract --report-dir ...` from a fresh clone with a warm optimized image. The script reset before each Python suite. `contract.json` records exact parity. |
| Production suite proof at `ef1f826` | Build, hook refusal and HTTP smoke passed. The smoke recorded 5 allowed outcomes, 14 expected denials and 126 assertions. The production Pest group passed 3 tests with 20 assertions. | `kufang/run production-smoke refusal`, `build --runtime-only`, `up`, `production-smoke http` and `test` from a fresh clone with `P3B_PROFILE=production`. |

**Verified.** The runner still defers `paired-capped-load`, `timed-peak-with-backup` and `decisive-release-transition-and-physical-restore`. D-045 moved those drills to M6. [D-045](../DECISIONS.md#d-045-laravel-php-is-the-production-stack-p3c-dropped-2026-12-04) · [M6 load and recovery results](../../../kufang/RESULTS.md#final-root-measurements)

## Fresh-clone measurements

**Verified.** The fresh-clone legacy `fcd0af8` gate exited 0 in 7,676.70 s. All four hooks-on Pest passes recorded 474 tests and 15,816 assertions. The dev browser run passed 150 tests with four skips. Both independent runs matched exact parity. Slice diagnostics shared the host during the dev build and Pest portion of this sample. The prior root M6 full-gate reference is 7,292 s. [Legacy gate](https://github.com/ruoshui-git/kufang2/blob/fcd0af8/scripts/m-gate.sh) · [M6 reference](../TASK_LEDGER.md#L166)

| Verified legacy elapsed seconds | Dev | Production-test | Production |
| --- | ---: | ---: | ---: |
| Cold build | 295.38 | 218.48 | 208.18 |
| Warm build | 15.72 | 1.18 | 1.19 |
| Stack startup | 14.09 | 10.41 | 10.00 |
| Database and operator roles | Unmeasured | 4.00 | 4.25 |
| Cold Pest | 1,576.84 | 613.13 | — |
| Reset before warm Pest | 39.70 | 23.56 | — |
| Warm Pest | 1,195.37 | 615.06 | — |
| SQL probes | 15.01 | 15.77 | — |
| Ingress | 40.77 | 37.78 | — |
| Reset before shared database tests | 14.01 | 11.10 | — |
| Shared database tests | 2.25 | 2.25 | — |
| Reset before independent runner | 12.40 | 12.70 | — |
| Independent runner | 1,004.99 | 533.02 | — |
| Reset before browser suite | 14.62 | — | — |
| Browser suite | 961.38 | — | — |
| Test-hook refusal | — | — | 0.25 |
| Cold HTTP smoke | — | — | 9.78 |
| Reset before warm HTTP smoke | — | — | 11.57 |
| Warm HTTP smoke | — | — | 1.04 |
| Stack teardown | 2.25 | 1.50 | 1.50 |

**Verified.** Legacy static checks took 81.29 s and the audit took 6.50 s. Gitleaks reported a 12.5 s scan with zero leaks. The offline shared suite reported 45 tests in 0.492 s, including ten database-only skips. The legacy script timed builds, starts, resets and the main suites with GNU Time. An external log monitor timed the other elapsed steps from the end of warm dev Pest forward. [Legacy instrumentation](https://github.com/ruoshui-git/kufang2/blob/fcd0af8/scripts/m-gate.sh#L50-L68)

**Verified.** The first full gate after the namespace fix passed at `4537522` in 1,385.44 s. The scope description was then changed to a plain action label. `systemctl --user show -p Description -p MemoryMax -p MemorySwapMax` on the next active contract scope reported `Kufang disposable contract`, `536870912` bytes and zero swap. [Runner scope](../../../kufang/run)

**Verified.** Three consecutive fresh-clone milestones passed. The first used `4537522`. The next two used `fb8a21e`, whose only application-directory change from `4537522` sets the systemd scope description. Each recorded 474 hooks-on Pest tests and 15,816 assertions, three production Pest tests and 20 assertions, 150 Playwright passes and four expected skips, 87/87 probes, 45/45 shared database tests, exact independent runner parity, production refusal and HTTP smoke, and clean static checks and audits. [Scope change](https://github.com/ruoshui-git/kufang2/commit/fb8a21e) · [Reproduction commands](#reproduce-the-gates)

| Verified new elapsed seconds | `4537522` | `fb8a21e` run 1 | `fb8a21e` run 2 |
| --- | ---: | ---: | ---: |
| Publication | 14 | 15 | 20 |
| Disposable-stack guard | 1 | 0 | 2 |
| Cold builds (dev / production-test / production) | 322 / 281 / 277 | 360 / 298 / 289 | 451 / 391 / 385 |
| Dev stack startup (3 shards) | 22 / 22 / 22 | 38 / 38 / 35 | Unpreserved |
| Production-test stack startup | 22 | 35 | Unpreserved |
| Production stack startup | 20 | 34 | 30 |
| Dev Pest (3 shards) | 391 / 381 / 513 | 534 / 526 / 668 | 477 / 479 / 609 |
| Reset before browser suite (3 stacks) | 14 / 14 / 22 | 22 / 25 / 31 | 31 / 32 / 33 |
| Browser suite | 492 | Unpreserved | Unpreserved |
| Roles | 6 | 16 | 7 |
| SQL probes | 9 | 14 | 13 |
| Ingress | 42 | 46 | 44 |
| Reset before shared database tests | 18 | 21 | 24 |
| Shared database tests | 3 | 5 | 3 |
| Reset before independent runner | 16 | 21 | 23 |
| Independent runner | 730 | 890 | 801 |
| Production test-hook refusal | 2 | 8 | 4 |
| Production HTTP smoke | 2 | 2 | 2 |
| Production Pest | 3 | 5 | 3 |
| Static checks | 115 | 155 | 147 |
| Audit | 10 | 11 | 15 |
| **Full milestone gate** | **1,385.44** | **1,695.51** | **1,672.14** |

**Verified scope.** The third run on `fb8a21e` was interrupted after the production checks, static checks, audit and all Pest shards passed. Its browser suite was active at the last check. WSL had restarted by the next inspection and the temporary logs were unavailable. The table records the timings captured before the restart. Cleanup removed the interrupted run's containers, volumes, networks, image tags and generated credential directories. A third completed milestone run at the exact final code revision remains unverified.

## Integration confirmation at `4b8bc19`

**Verified.** A fresh clone of `integration/m7` at `4b8bc195479648d883fe24036fe77671f7c5b52b` passed in 1,755.96 s on WSL2. The only gate-code difference from `fb8a21e` admits the orchestrator's assigned 8340–8349 block for worker runs. The milestone path and fixed profile ports are identical. This completes the third full run of the final milestone gate implementation. The Phase 1A native worker gate overlapped part of the run. [Gate revision](https://github.com/ruoshui-git/kufang2/commit/4b8bc19) · [Worker port guard](../../../scripts/m-gate.sh#L58)

```bash
checkout=$PWD
measurement=$(mktemp -d)
git clone --no-local "$checkout" "$measurement/clone"
git -C "$measurement/clone" checkout --detach 4b8bc195479648d883fe24036fe77671f7c5b52b
(
  cd "$measurement/clone"
  KUFANG_STACK=kufang2-m7-orch-confirm KUFANG_GATE_REPORTS="$measurement" \
    /usr/bin/time -f 'integrated gate wall=%e sec' scripts/m-gate.sh milestone
)
```

**Verified.** Pest shards recorded 145/4,705, 115/4,764 and 214/6,347 for a total of 474 tests and 15,816 assertions. Production recorded 3/20 and passed refusal and HTTP smoke. Playwright passed 150 with the 4 existing skips, 0 failures and 0 flakes. Probes were 87/87 and shared database tests 45/45. The runner reported 84/0/3 with exactly 5,146 allowed, 1,073 denied, 39,747 assertions, 14 retries and 0 reconciliation failures. Build, static checks, dependency audit and publication checks passed. The gate removed its stacks and tagged images. [Baseline counts](#verification-by-suite) · [Cleanup and counts checks](../../../scripts/m-gate.sh)
