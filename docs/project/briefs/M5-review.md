# Independent review M5R: intake API, uploads client, uploads v2 path

**Role:** independent reviewer. **Don't change code**, commit or push. Work read-only in a detached checkout of `origin/integration/m5` at `5c406c8` (make your own with `git worktree add --detach`, and remove it when you're done). **Don't start containers or run the gates**: root is running them on this host. Static reading, `git`, `grep`, and running the Python client's unit tests with `uv` in a throwaway container (`--network none`, named `kufang2-m5-review-*`, removed afterwards) are fine.

## Under review
- **Diff:** `git diff main...5c406c8` (about 65 files, 12k lines added): the `Intake` module in `kufang/app/Domain`, migrations, operator token commands, routes, nginx/Dockerfile changes, `tests/Feature/M5Blackbox` and the other M5 Pest tests, and the Python client `tools/uploads-v2/`.
- **The uploads side:** branch `v2-path` in `/home/ruoshui/code/kufang-uploads` (local only, `e667e94`): `tools/v2/run` and `docs/v2-path.md`. Read them with `git -C /home/ruoshui/code/kufang-uploads show v2-path:<path>`. Don't check out the branch there; don't read its `credentials/` or `backups/`; never run its tools.
- **Intent:**
  - the frozen addendum `docs/project/contracts/M5.md` (frozen by D-063, amended by D-064);
  - decisions D-063, D-064 and D-065 (snapshot seed);
  - the brief `docs/project/briefs/M5-orchestrator.md`.
- **Governing docs:**
  - `AGENTS.md`;
  - `CONTRACTS.md` v1.0.28;
  - `contracts/M1.md` and `contracts/M2.md`;
  - `contract/schema.sql`;
  - decisions D-016, D-025, D-049..D-062.

## Look for
- **Authentication:**
  - the bearer token's generation, storage (hash only) and constant-time lookup;
  - token secrets never in logs, errors or audits;
  - cookies alone can't reach intake, and tokens can't reach the cookie routes;
  - disable/revoke/expiry take effect under the stated lock order, and an in-flight apply rechecks them;
  - the database role privileges: the app can't issue or rewrite tokens.
- **Authorization and privacy:**
  - every composed write uses the native authorizers against current grants;
  - hidden rooms, items, observations and evidence never leak through basis, preview, status, replay, conflicts or error ordering;
  - stage-order precedence follows the addendum.
- **Atomicity and idempotency:**
  - one transaction per apply;
  - no partial state on failure in a later room or media;
  - an identical replay writes zero;
  - key conflict, stale version and stale basis outcomes;
  - status after an ambiguous response;
  - two concurrent applies of one plan;
  - apply against go-live and against an operator write, in both orders;
  - the deadlock risk against the shared guard order.
- **Stock semantics:**
  - complete targets, with omitted keys meaning zero;
  - empty rooms;
  - the D-063 serial rules (same room only, no guessed units);
  - lots, including month and unknown expiry;
  - the ledger instant vs the reviewed source opening time (never backdated);
  - go-live is permanent.
- **D-064 `resolveReview`:** the allowed and denied cases, and that an approved plan never clears `needsReview` without the flag.
- **Media (D-063 M5-03):**
  - WebP and PDF are admitted on the intake route only, and the core upload route is unchanged;
  - PDFs are never rendered and are delivered as private downloads with `nosniff`;
  - content-type sniffing, decompression bombs and pixel bounds;
  - digest verification before publish;
  - staging is owned by the actor, and global blob existence never authorizes.
- **Limits and throttling:** bounds are inclusive, the body is counted without Content-Length, compressed bodies are rejected, and the 429 windows are checked atomically.
- **Migrations:** fresh install and upgrade from M2, the constraints, no cascades that erase evidence, and grants matching the addendum.
- **Client (`tools/uploads-v2`):**
  - the token is never printed or logged;
  - the deterministic UUIDv5 scheme;
  - JCS and digests match the server's;
  - snapshot building per D-065;
  - reconciliation arithmetic is exact (Decimal);
  - it handles a malformed register safely;
  - no network access except the configured base URL;
  - tests that can't fail.
- **Uploads v2 path:**
  - only new files;
  - it never calls the ERPNext importer or `tools/remote.sh`;
  - credentials are read from `credentials/v2-<env>.env` without echo;
  - production v2 is refused without explicit approval;
  - run outputs go under `batches/<batch>/runs/v2-<env>/`.
- **Publication:** no real names, phone numbers, addresses, item rows, photos or host values in this public repo (the rehearsal data is private).
- **Frozen baseline:** nothing in `prototypes/`, `CONTRACTS.md` or `contract/*.sql` changed, and the core JPEG/PNG upload vectors are unchanged.
- **Tests:** missing denied cases; whether the S0 black-box cases would catch a reversed rule.

## Report
- Give each finding an ID `M5R-NN`, with severity (Critical/High/Medium/Low), `file:line`, a concrete failure scenario, and a suggested fix.
- Before you call something a contract violation, quote the frozen rule.
- End with a verdict: merge, merge with fixes, or don't merge.
- List the commands you ran and what you didn't check.
