# Independent review M1R: production app foundation and engine port (`kufang/`)

**Role:** independent reviewer. **Don't change code**, commit or push. Work read-only in a detached checkout of `origin/integration/m1` at `feb5a42` (make your own with `git worktree add --detach`). **Don't start containers or run the gates.** Root is running the full gates on this host at the same time. Static reading, `git`, `grep` and similar commands are fine.

## Under review
- **Diff:** `git diff main...feb5a42`, on branch `integration/m1`. It has 181 files and about 30k lines, of which about 16k are lockfiles.
- **Intent:**
  - `docs/project/briefs/M1-orchestrator.md`;
  - the frozen addendum `docs/project/contracts/M1.md`;
  - `docs/investigation/16-implementation-plan.md`.

  The prototype `prototypes/laravel-php/` is ported into a production modular monolith with identical contract behavior.
- **Governing docs:**
  - `AGENTS.md`;
  - `CONTRACTS.md` **v1.0.25**, especially §2, §3 and the 1.0.15–1.0.25 normative blocks;
  - `docs/project/contract/schema.sql` and `probes.sql`;
  - decisions D-037, D-040, D-044 and D-047…D-053;
  - requirements ACL-04, AUD-03, AUD-06 and TIME-01.

## Look for
- **Security:**
  - authorization on every API and page route and on every file read;
  - CSRF, session rotation, revocation and throttling;
  - Argon2id parameters;
  - the DB role grants against the addendum: runtime can't update `enabled` or `password_hash`; the operator is a separate non-root entry with SCRAM and no `trust`;
  - the trusted-proxy client identity for upload admission (R3-03);
  - secrets or host values in the diff;
  - sensitive data in logs.
- **Test-hook isolation:** the test provider, clock, fault and source-IP headers must be impossible to enable in `production`. Check the refusal path and any other way the hooks could load.
- **Port fidelity:**
  - transaction boundaries, idempotency receipts and outbox intents committed with the effect;
  - lease and fence handling in the worker;
  - D-047 R3-04/05/07/09, D-049's count-confirm order and D-051/D-053's unit visibility, implemented once and used everywhere.
  - Compare against the prototype where behavior differs.
- **Schema fidelity:** do the migrations reproduce `schema.sql` exactly (constraints, triggers, grants), apart from the documented role delta?
- **Front end:**
  - `Cache-Control: private, no-store` and `Vary` on pages;
  - history encryption and clearing on revocation;
  - the service worker never caches private responses;
  - XSS sinks (`v-html`);
  - Simplified Chinese copy;
  - phone layout and touch targets.
- **Tests:** missing denied cases, tests that can't fail, and whether the D-049 and D-051 tests would catch a reversed order or a missing branch.
- **Maintainability:** module boundaries, dead code carried over from the prototype, and oversized classes.

## Report
- Give each finding an ID `M1R-NN`, with severity (Critical/High/Medium/Low), `file:line`, a concrete failure scenario, and a suggested fix.
- Mark each finding as introduced by this diff or inherited from the prototype.
- End with a verdict: merge, merge with fixes, or don't merge.
- Report any commands you ran, with their results. Say what you didn't check.
