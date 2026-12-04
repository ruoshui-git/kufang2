# P3b · Laravel PHP and Laravel Rust: security and operational seam

P3b compared Laravel PHP 13 (PHP 8.5) with Laravel Rust 0.2.0 (Rust 1.100.1). Each engine implemented contract v1.0.20's P3b scope:

- password login with Argon2id;
- operator password reset and account disable/enable;
- throttling;
- sessions, CSRF and revocation;
- both approval modes;
- optimistic drafts with a queued draft post;
- private originals with a thumbnail;
- a scoped queued CSV report with its manifest;
- one shared Vue 3 + TypeScript Inertia client.

Both engines were checked against one independent black-box runner, written without reading engine code. Django stopped after P3a (D-036). These are disposable investigation prototypes (D-002), not the product.

## Final gate (root-verified)

**Verified.** Root ran `prototypes/p3b-gate.sh all all` on `integration/p3b` @ `311edd3`. The run used contract 1.0.20 and the S0 runner at `7a3e984`, with a fresh PostgreSQL 18.7 database and media volume per run.

| Engine · profile | Runner cases (pass / fail / deferred) | Allowed / denied | Assertions | Retries | Reconciliation failures | Browser (desktop + mobile) | Native tests | Probes |
|---|---|---|---|---|---|---|---|---|
| PHP · dev | 84 / 0 / 3 | 5,146 / 1,073 | 39,747 | 14 | 0 | 8 / 8 | Pest 65 (1,010 assertions) | 87 / 87 |
| PHP · production-test | 84 / 0 / 3 | 5,146 / 1,073 | 39,747 | 14 | 0 | 8 / 8 | Pest 65 | 87 / 87 |
| Rust · dev | 84 / 0 / 3 | 5,146 / 1,073 | 39,747 | 14 | 0 | 8 / 8 | 11 unit + 40 HTTP groups | 87 / 87 |
| Rust · production-test | 84 / 0 / 3 | 5,146 / 1,073 | 39,747 | 14 | 0 | 8 / 8 | 11 unit + 40 HTTP groups | 87 / 87 |

- **Verified, shared runner.** 45 / 45 shared runner tests passed on PostgreSQL in every run.
- **Verified, production (hooks off), both engines.** The launcher refuses to start when `KUFANG_P3A_TEST_HOOKS` is set. It exits nonzero, prints `production refuses KUFANG_P3A_TEST_HOOKS` and leaves no containers. With hooks off, the HTTP smoke shows that clock, fault and source-IP test headers are ignored and that expired sessions stay expired.
  - R3-10 tightened the refusal probe to require the exact diagnostic, in `9c88254`. Root reran it against both launchers and it passed.
- **Verified, physical WAL recovery smoke.** It passed at the synthetic WAL cutoff `0/408AC70`. The receipt before the cutoff and its exact stock were retained, the later receipt was excluded, and a missing original was detected and then repaired.
- **Verified, deferrals.** The 3 deferred runner cases are P3c by design: paired capped load, the timed mixed peak, and the full release and recovery experiment (§6).

**Profiles (D-037, D-040):**

| Profile | PHP | Rust |
|---|---|---|
| `dev` | CLI server | debug build |
| `production-test` | PHP-FPM + OPcache | the `--release` binary |
| `production` | same artifacts as `production-test`, with test hooks refused | same artifacts as `production-test`, with test hooks refused |

`production-test` uses the production artifacts with test hooks on, so the deterministic runner can drive them. P3c benchmarks use only `production`.

Reproduce with:

```bash
prototypes/p3b-gate.sh all all                    # both engines, dev + production-test + production, then the recovery smoke
prototypes/p3b-gate.sh php production-test        # one engine and profile
```

## Review history

| Round | Scope | PHP findings | Rust findings | Runner findings | Contract issues | Outcome |
|---|---|---|---|---|---|---|
| Orchestrator and workers | build | — | — | 3 fixture defects | P3B-01..06 | D-038, D-039 |
| R1 (`a13ce21`) | full | 8 | 8 | 1 | 4 | Not met. D-040 / 1.0.17 |
| Fix round | — | 1 contract gap (count ownership) | — | — | 1 | D-041 / 1.0.18 |
| R2 (`df34394`) | full | 4 | 3 | 1 | 4 | Not met. D-042 / 1.0.19 |
| Fix round | — | item visibility gap | 2 item-visibility gaps; schema trigger rejected by root | — | 1 | D-043 / 1.0.20 |
| R3 (`311edd3`) | narrow | 6 (2 PHP-only) | 7 (3 Rust-only) | 1 | 1 | Not met. The owner accepted with deferrals (D-044) |

Findings that affect both engines are counted once for each engine. Details and dispositions are in [REVIEW_FINDINGS](../docs/project/REVIEW_FINDINGS.md) (sections P3B-R1..R3).

**Deferred under D-044:**
- **Release requirements:**
  - Operator isolation: a separate non-root operator process, SCRAM database authentication, and the canonical `UPDATE(enabled)` grant moved off the app role.
  - Client identity for upload admission behind a proxy.
- **P4 contract decisions:**
  - retained-scope replay for draft create and queue;
  - the JSON `Content-Type` grammar;
  - the field for a combined count stage-5 failure;
  - worker outcome precedence;
  - unit visibility for filters;
  - whether D-043 extends to business references.

## Implementation size

**Verified.** These are `git diff --numstat` counts from P3a's merge `b5ab201` to `311edd3`. Lock files, READMEs and RESULTS files are excluded. Rust's `src/` includes some inline unit tests.

| | Laravel PHP | Laravel Rust | Rust ÷ PHP |
|---|---|---|---|
| P3b application code added / removed | +2,236 / −88 | +4,361 / −288 | ≈2.0× |
| P3b test code added | +1,006 | +1,669 | ≈1.7× |
| Application size now (`app/` vs `src/`) | 4,915 lines | 9,434 lines | ≈1.9× |
| Test size now (`tests/`) | 2,140 lines | 3,672 lines | ≈1.7× |

The shared client added 1,073 application lines and 638 test lines, and the S0 runner added 2,500 runner lines and 232 test lines. Both are common to the two engines.

## Framework-provided vs application-owned work

**Verified.** Details are in [laravel-php/RESULTS.md](laravel-php/RESULTS.md) and [laravel-rust/RESULTS.md](laravel-rust/RESULTS.md).

| Area | Laravel PHP | Laravel Rust |
|---|---|---|
| Password hashing | Framework (Argon2id hasher, configured to contract parameters) | RustCrypto `argon2` crate. The framework documents bcrypt only |
| Sessions, CSRF, revocation, throttle buckets | Application-owned SQL. Contract locking and revocation races exceeded the framework defaults | Application-owned SQL |
| Inertia protocol | Application-owned responses | `inertia-laravel-rust` 0.1.1 adapter, plus an application-owned page shell and authorization middleware |
| Outbox, leases, fencing, retry budget | Application-owned (PostgreSQL claim, lease, fence) | Application-owned. The framework queue worker was not used |
| Private media and thumbnail | Application-owned, with ingress bounds in nginx (Lua deadline) | Application-owned admission semaphore and staging budget |
| Operator CLI | Artisan commands under a dedicated operator DB login | Separate binary path and container under an operator role |

Each engine has a Composer, Cargo and pnpm lock. Composer audit reports 0 advisories. Cargo audit's PostgreSQL graph passes with 3 maintenance warnings. The full lockfile scan reports one advisory, in the SQLite graph, which is not compiled. Licenses are in each engine's RESULTS.

## Effort

**Assumption.** These are agent wall times from worker handoffs. No provider reported token counts. All work used `gpt-6.2-sol`, high effort, priority tier.

| Work | PHP | Rust |
|---|---|---|
| Initial implementation | ≈28 min (ws4, stopped: out of credits) plus finisher time (ws1, stopped: out of credits) | ≈48 min (ws1) |
| R1 fix round | ≈60 min (ws3; the first attempt on ws4 failed at start) | ≈52 min (ws2) |
| R2 fix round | ≈64 min (ws3) | ≈33 min plus a ≈19 min fix-up for the rejected schema trigger (ws2) |

**Shared work:**
- orchestrator: ≈50 min (ws4, ran out of credits);
- S0 runner: ≈15 min initial plus follow-ups of 1–7 min each across 5 rounds (ws1, ws3);
- S4 client: ≈16 min (ws4);
- reviews: 2–5 min each.

Root gates and the timing pass are not agent time.

## Dev-loop cost

**Verified.** Figures are from each engine's RESULTS.

| | PHP | Rust |
|---|---|---|
| Cold build | 53 s Docker build (P3a) | 144 s debug; 506–598 s release, at ≈0.93–0.96 GB peak RSS |
| Warm build | 1.07 s | 0.25–0.74 s |
| Stack up in the root gate (dev / production-test) | 32 s / 10 s | 177 s / 423 s, including compile |
| Native tests in the root gate (dev / production-test) | 80 s / 49 s | 29 s / 31 s |

## Functional-runner wall time (not a benchmark)

**Verified.** These are root gate timings at `311edd3` for the full 84-case runner run. The host was shared: another project's Hyper-V and Laravel workload may have overlapped these runs.

| Engine | dev | production-test |
|---|---|---|
| PHP | 815 s | 417 s |
| Rust | 347 s | 279 s |

**Verified, quiet-machine rerun.** On 2026-12-04, root reran the gate on `production-test` at `9c88254` four times in the order PHP, Rust, Rust, PHP. Nothing else was running, and the load average stayed between 1.0 and 2.5. Every run reported 84 / 0 / 3, 39,747 assertions, 0 reconciliation failures, 8 / 8 browser and a passing recovery smoke.

| Run | Engine | Stack up | Native tests | Functional runner |
|---|---|---|---|---|
| 1 | PHP | 9.5 s | 47.9 s | 418.1 s |
| 2 | Rust | 458.9 s (release compile) | 32.4 s | 289.0 s |
| 3 | Rust | 428.6 s (release compile) | 33.1 s | 279.7 s |
| 4 | PHP | 10.2 s | 47.8 s | 408.1 s |

The quiet runs are within about 4% of the earlier shared-host timings, so host contention did not change the comparison. For this serial suite, Rust's runner time is about 0.69× PHP's (284 s vs 413 s on average). Reproduce it with `for e in php rust rust php; do prototypes/p3b-gate.sh "$e" production-test; done`.

These are serial black-box functional timings with test hooks, barriers and reconciliation queries. They are not capped load benchmarks. P3c measures throughput and latency under the 2 vCPU / 3 GiB and 1.5 GiB caps using the hooks-off `production` profile.

## Not verified

- **Capped load, latency percentiles, the timed peak and the §6 release and recovery experiment.** These are P3c.
- **Upload admission behind a real reverse proxy** (R3-03, release).
- **Physical phone image picker** (release, P2R-14).
- **The D-044 deferrals**, listed above.
- **Token usage.** No provider reported it.
