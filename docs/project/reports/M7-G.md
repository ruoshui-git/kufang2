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

**Verified.** The legacy `fcd0af8` gate's dev cold build took 295.38 s, warm build 15.72 s, startup 14.09 s and first Pest pass 1,576.84 s. That pass reported 474 tests and 15,816 assertions. The reset before warm Pest took 39.70 s. Slice diagnostics ran on the same host during parts of this sample. The prior root M6 full-gate reference is 7,292 s. [Legacy gate](https://github.com/ruoshui-git/kufang2/blob/fcd0af8/scripts/m-gate.sh) · [M6 reference](../TASK_LEDGER.md#L166)

**Verified scope.** The suite results above are separate proofs. The full fresh-clone sequence remains pending while the legacy serial measurement finishes.
