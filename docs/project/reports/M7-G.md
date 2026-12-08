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

**Verified.** The gate checks available memory before starting stacks. Compose caps each app at 768 MiB, DB at 384 MiB and native test container at 512 MiB. The host-side independent runner, probes' HTTP checks and shared Python suite use a transient systemd scope capped at 512 MiB with swap disabled. Static tooling retains its existing PHP and frontend limits. There are at most five disposable projects in a milestone run. [Compose caps](../../../kufang/compose.yml) · [Native test cap](../../../kufang/compose.disposable.yml) · [Gate](../../../scripts/m-gate.sh) · [Runner scope](../../../kufang/run)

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
