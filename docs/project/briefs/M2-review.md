# Independent review M2R: catalog, places, people, access admin, staging profile (`kufang/`)

**Role:** independent reviewer. **Don't change code**, commit or push. Work read-only in a detached checkout of `origin/integration/m2` at `85e3a3e` (make your own with `git worktree add --detach`, and remove it when you're done). **Don't start containers or run the gates**: root is running them on this host. Static reading, `git`, `grep` and similar commands are fine.

## Under review
- **Diff:** `git diff main...85e3a3e` on `integration/m2`: 100 files, about 8.6k lines added.
- **Intent:**
  - `docs/project/briefs/M2-orchestrator.md`;
  - the frozen addendum `docs/project/contracts/M2.md`;
  - decisions D-058 (freeze, M2-01..08 and corrections C1–C3) and D-059 (first-admin bootstrap).
- **Governing docs:**
  - `AGENTS.md`;
  - `CONTRACTS.md` v1.0.28;
  - `docs/project/contracts/M1.md`;
  - `contract/schema.sql` and `probes.sql`;
  - decisions D-028, D-043, D-047, D-049…D-059;
  - requirements CAT-01..04, LOC-01..02, PEO-01..02, BAT-01..04, SER-01..02, SCN-01..02, OPN-01, TRF-02, ACL-01..02.

## Look for
- **Authorization and privacy:**
  - every new API and page route rechecks current grants;
  - a hidden ancestor, place, person, lot or unit never leaks through IDs, counts, labels, error shapes, conflicts, partial props or ordering;
  - "not found" vs "forbidden" follows the common rules;
  - D-058 C3: authorization follows the current tree after a move.
- **D-058 C1 / D-059:**
  - the web app can't insert accounts or write `enabled`/`password_hash`, checked in the migrations' grants, not just the code;
  - the first-admin `SECURITY DEFINER` routine: owner, `search_path`, `EXECUTE` grants, the empty-table check under concurrency, and no general capability write for the operator role.
- **Concurrency and stock safety:**
  - the topology guard (shared vs exclusive) and lock order against the M1 shared write order;
  - deadlock risk;
  - LOC-02 retire/delete races in both commit orders;
  - opening-declaration races with first receipt;
  - factor changes vs postings;
  - guarded deletion vs a first reference (in both orders).
- **Frozen-baseline fidelity:**
  - M1 hashes, vectors and DTOs stay byte-identical when the M2 extensions are absent (M2-04, M2-08 omission vs null);
  - the legacy `/scan` resolution set is exactly M1's (C2 / M2-05);
  - nothing in `prototypes/` changed.
- **Migrations:**
  - fresh install and upgrade from M1 data;
  - backfill determinism (printable codes, retained-reference index);
  - constraints and grants match the addendum;
  - no row-level production data or secrets.
- **Staging profile (`kufang/deploy/`):**
  - secrets handling: generated on the host, mode 600, never printed or committed;
  - Traefik labels and the trusted-proxy peer;
  - no published DB ports;
  - memory caps ≤ 1.25 GiB total;
  - test hooks refused;
  - backup/restore/rollback correctness;
  - no host-specific values committed.
- **Front end:**
  - no UUIDs in operator-facing text;
  - Simplified Chinese copy;
  - the C3 move warning;
  - the CLI commands shown for account lifecycle;
  - scan choice on ambiguity;
  - phone layout and 44 px targets;
  - XSS sinks.
- **Tests:**
  - missing denied cases;
  - tests that can't fail;
  - whether the S0 black-box cases would catch a reversed rule.
- **Maintainability:** module boundaries, oversized classes, duplication with M1 code.

## Report
- Give each finding an ID `M2R-NN`, with severity (Critical/High/Medium/Low), `file:line`, a concrete failure scenario, and a suggested fix.
- Before you call something a contract violation, check it against the frozen text and the runner cases. Quote the rule.
- End with a verdict: merge, merge with fixes, or don't merge.
- List the commands you ran and what you didn't check.
