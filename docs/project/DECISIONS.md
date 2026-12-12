# Decision Log

Each entry records the decision, the reason, the rejected alternatives and who approved it (owner or root). Supersede an entry with a new one instead of editing it. Proposed architecture decisions awaiting the owner are marked **Proposed**.

## D-001: Orchestration topology (2026-12-04)
- **Topology:** Root (Claude) plans, verifies and merges. Multi-slice milestones go to a Codex Sol orchestrator, which runs worktree workers on `t3/*` branches and integrates on `integration/<milestone>`. Fresh delegates on a different account review independently. Research tasks go directly from root to read-only/doc-writing delegates in the shared checkout.
- **Approved by:** owner ("Use tiered-delegation for this task and future tasks").

## D-002: Investigation scope and guardrails (2026-12-04)
- Investigation only: research, audits, disposable prototypes and benchmarks. No Kufang v2 production implementation until the owner approves architecture and plan. No production/staging/VPS changes; existing app and Docker stack are read-only.
- **Approved by:** owner (request §3).

## D-003: Investigation lives in a new local repo `kufang2` (2026-12-04)
- Git repo at the T3 project root, `main` local only. No GitHub remote yet (creating one is outward-facing; ask the owner).
- **Approved by:** root.

## D-004: kufang2 is a public GitHub repository (2026-12-04)
- `github.com/ruoshui-git/kufang2`, public, for free GitHub Actions minutes. Supersedes the "local only" part of D-003.
- Consequence: strict publication rules in `AGENTS.md` — no secrets, no personal data, no production dumps or row-level production data; root scans every commit before pushing.
- **Approved by:** owner.

## D-005: Use both production data and dev sample data (2026-12-04)
- Production copies come only from existing backups or read-only access via the owner's established tooling, run by root; never written to production. Stored outside the repo (`/home/ruoshui/code/kufang2-data/`, git-ignored location outside the tree) and restored only into disposable `kufang2-proddata-*` containers bound to localhost.
- Dev sample data (`development.localhost`, staging seed) is used for volume/synthetic scenarios.
- **Approved by:** owner.

## D-006: The owner is the sole user, designer and developer (2026-12-04)
- Day-to-day there is one operator; a supervisor occasionally views. Workflow study and requirement questions go to the owner directly (questionnaire after the requirements inventory).
- Implication for design: optimize for a single expert operator now; keep multi-user roles and multi-temple scope as realistic future needs, not as heavy present-day machinery.
- **Approved by:** owner.

## D-007: Login (2026-12-04)
- Traditional password login with optional TOTP two-factor; passkeys optional (offered, not required).
- **Approved by:** owner.

## D-008: Pre-1.0 frameworks allowed if they pass the prototype gate (2026-12-04)
- A pre-1.0 beta (e.g. Laravel Rust 0.2) may be chosen for production if it passes every P3 correctness, operational, upgrade and recovery test. A stable support policy is a tiebreaker, not a requirement.
- **Approved by:** owner.

## D-009: Size for more than one person (2026-12-04)
- Performance and concurrency budgets include concurrent imports, reporting peaks and multiple simultaneous users, not only the single operator. Refines D-006: the sole-operator fact shapes today's workflows and UX priorities, but architecture, permissions and concurrency must not assume a single person.
- **Approved by:** owner.

## D-010: Prototype technical baseline (2026-12-04)
- PostgreSQL **18.7** for every prototype, benchmark and the infrastructure plan (P1R2-06).
- Required background work (reports, reconciliation, thumbnails, notifications) goes through a **transactional outbox** written in the same DB transaction as the business effect; handlers are idempotent (P1R2-04).
- Instants are stored as `timestamptz`; business dates and site civil time (America/New_York) are modelled separately (P1R1-05, P1R2-03).
- PHP pins come from a clean Composer solve (P1R2-02).
- **Approved by:** root (technical, reversible; within D-002 investigation scope).

## D-011: Owner questionnaire answers — domain and workflows (2026-12-04)
Answers to `docs/investigation/OWNER-QUESTIONNAIRE.md` (owner numbering in brackets).
- **Ownership (Q1):** one organization owns everything; temples are places. No ownership dimension on stock now.
- **Cross-site transfer (Q2):** one-step transfer; no in-transit state.
- **Lending (Q3):** only members borrow now. Managed borrower list, checkout with optional due date, no reservations.
- **Sets (Q4):** a set is lent and counted as one unit. Kits deferred; keep a design hook to later break a unit into tracked pieces.
- **Repairs (Q5):** no off-site repair custody now; record damage and repair outcomes only.
- **Counting (Q6):** no freeze; baseline recheck before confirming; matched counts recorded as a session with no adjustment.
- **Initial counting (Q7):** rooms switch to transactions individually.
- **Expiry (Q8):** suggest FEFO, never enforce; expired stock may be received (flagged) and disposed; issuing expired stock needs explicit confirmation.
- **Backdating (Q9 + Q26):** effective dates may be arbitrarily far back (no period window), **except** that no event may take effect before the latest confirmed count of any affected location; an event dated before a later count is never cancelled/amended in place — a dated correction after the count is linked to it. Backdating is a grantable permission.
- **Permissions and approvals (Q9):** flexible per-account capabilities: e.g. some accounts may not dispose/adjust at all; some accounts' disposals/adjustments require a second approver; administrators need none. Second-approver is a first-release feature.
- **Donations and value (Q10):** optional donor reference; quantities only, with an optional declared value field. No costing/GL (RN-04).
- **Initial-count replacement (Q27):** commissioning-only tool, switched off per room once that room goes live.
- **Approved by:** owner.

## D-012: Owner answers — first-release scope (2026-12-04)
- **Phone (Q11):** every workflow except bulk import and exports must work on a phone.
- **Printing (Q12):** records/reports at launch; barcode/QR label printing is expected soon — design for it now (stable printable identifiers, label templates as a near-term phase), not deferred indefinitely.
- **Images (Q13):** standard file/image picker; tested on the owner's iPhone.
- **Data intake (Q14):** no ZIP import. The owner's real workflow is the `kufang-uploads` pipeline: agents pull from the Capture server, clean data, the owner reviews in a purpose-built local site, and agents push through the app's HTTP API. v2 must expose a first-class, idempotent, reviewable **agent import API** (target-based room balances during commissioning; operations afterwards).
- **Admin surface (Q28):** focused admin area (items, locations, users, permissions, settings); no generic record editor.
- **Approved by:** owner.

## D-013: Production framework must have a stable support policy; Rust is still prototyped (2026-12-04)
- Supersedes D-008. Production uses a framework with a published stable support policy (currently Laravel PHP 13). Laravel Rust 0.2.0 is still prototyped on the same contract for comparison and future reconsideration.
- MIT/free libraries only (Q18; PrimeVue 5 excluded).
- **Approved by:** owner.

## D-014: Operations, migration and hosting (2026-12-04)
- **Recovery (Q19):** RPO ≤ 15 min, RTO ≤ 2 h.
- **Files (Q20):** local volume with off-host backups.
- **Hosting (Q21 + owner note):** v2 is hosted on the **staging/sample server, never on the production server**. The existing *sample* deployment there may be removed and replaced by v2 (nobody uses it). Production ERPNext keeps running untouched. Root confirms the concrete plan with the owner before the first write to that server.
- **Migration (Q22, Q23):** v2 is populated by re-running the `kufang-uploads` pipeline against v2, not by migrating ERPNext's database. ERPNext stays a reference only. Pre-furniture costume loans are **not** imported; the most current `kufang-uploads` data is authoritative.
- **Labels (Q24):** old codes/barcodes remain as aliases; item merge deferred.
- **Cutover (Q25):** one-day write freeze acceptable; cutover is paused until the owner says otherwise.
- **Approved by:** owner.

## D-015: The whole staging/sample server is available to v2 (2026-12-04)
- Refines D-014. The owner allows removing the ERPNext **staging** stack too, or everything on that server ("I'll just rebuild staging when I need it"). v2 may use the whole server (2 vCPU, ~3.8 GiB RAM, minus the shared Traefik edge). Production server remains off-limits.
- Benchmark envelope becomes 2 vCPU / 3 GiB for the whole v2 stack (leaving headroom for the edge and OS); the 1.5 GiB run is kept as a stress variant.
- Root still confirms the concrete removal/deploy plan with the owner before the first write to that server.
- **Approved by:** owner.

## D-016: Owner answers, round 2 (2026-12-04)
- **Backdating rule confirmed** (D-011): any effective date with backdating permission, except before the latest confirmed count of an affected place; then a dated, linked correction after the count.
- **Counting reality:** there are no daily counts. Today is the **commissioning phase**: the owner counts room by room and uploads a room when it is finished; re-uploads simply replace that room's quantities and history is unimportant. Once the baseline is established, history **is** important. Hence: commissioning replacement is per room, takes effect at upload time, and keeps only before/after evidence; after a room goes live, counts are ordinary count sessions over whichever places they cover, a newer count supersedes an older one, and confirmed counts are never reversed in place.
- **Concurrent count + movement:** impossible in practice today (one person). The design keeps the cheap baseline recheck for correctness under D-009 but adds no UX for it.
- **Agent import API:** the owner will design it in a later step together with item codes. It is **removed from the P3 prototype contract** except the core commissioning room-replacement command it will rely on.
- **Expired stock:** may be transferred or lent (unusual; lot-tracked goods are normally given out, not lent).
- **Undated lots:** recorded as "expiry unknown" deliberately at receipt (not blank); never flagged expired; sorted after dated lots in FEFO suggestions; listed in an "unknown expiry" report so dates can be filled in later. (Root recommendation, owner asked for one.)
- **2FA recovery:** server command-line reset only for now; no email dependency; recovery codes not required in R1.
- **Future effective times:** reject more than 5 minutes ahead (default, not objected to).
- **Approved by:** owner (root recommendation for undated lots).

## D-017: Root decisions to freeze the prototype contract (2026-12-04)
- **Custody recovery (P2R-01):** a dated, linked operation records a tagged unit found at a place while its record says lost or on loan. On an open loan it atomically settles the obligation as "recovered by staff" and adds one holding; after a recorded loss it adds the holding and keeps the loss as history (losses remain independently reportable). Requires authority over origin and destination and respects count boundaries.
- **Approvals (P2R-03):** any signed stock adjustment (count adjustment, correction, disposal) goes through the same approval transaction when the actor's grant requires approval; a matching count with zero effect needs none; administrators are exempt.
- **Future times (P2R-04):** a supplied effective time up to +5 min ahead of server time is clamped to server time; beyond +5 min is rejected. No event is ever effective in the future.
- **Authentication (P2R-08):** session revocation wins at commit: commands recheck the session under lock with account → session order. Throttling uses a fixed window. 2FA recovery is CLI-only; no recovery codes, no web password reset in P3. WebAuthn is a separate optional spike, not a P3 gate.
- **History (P2R-10):** reports show effective history including current corrections; every export stores a snapshot manifest (query, as-of, row count, digest).
- **P3 phasing:** P3a inventory engine + oracle; P3b security and operational seam (+ shared Inertia client); P3c paired benchmarks and decisive recovery experiment. Agent import API excluded (D-016).
- **Approved by:** root (technical, within owner decisions).

## D-018: Password-only login; no 2FA or passkeys for now (2026-12-04)
- Supersedes D-007 and the authentication parts of D-016/D-017. Login is username + password only, with the basics kept: password hashing, failed-login throttling, secure/expiring sessions, session revocation, CSRF. No TOTP, no recovery codes, no passkeys/WebAuthn, and no passkey spike. Password reset for the owner is via the server command line.
- Rationale: no current need; Laravel Rust lacks first-party 2FA, so dropping it also keeps the stack comparison fair.
- **Approved by:** owner.

## D-019: Django joins P3a; permissive licenses allowed (2026-12-04)
- Django 5.2 LTS implements the P3a inventory-engine phase of the frozen contract alongside Laravel PHP 13 and Laravel Rust 0.2.0. Whether it continues into P3b/P3c is decided after P3a (R7: scores within noise of Laravel PHP).
- License rule (refines D-013 "free only"): any free, OSI-approved permissive license (MIT, BSD, Apache-2.0, ISC and similar). Excludes paid/commercial tiers and restrictive copyleft.
- **Approved by:** owner.

## D-020: Count boundary covers every selected place (2026-12-04)
- Resolves the P2-F CONTRACT ISSUE (P2R-02). A confirmed (non-commissioning) count sets a count boundary for **every place selected in the session**, including selected empty places and places whose rows were left blank. Blank rows produce no adjustment but the place is still protected from earlier-dated postings. Commissioning room replacement is separate (D-016).
- Rationale: conservative and simple to explain; the owner selects whole places when counting.
- **Approved by:** root.

## D-021: Exact count and approval basis preimages (2026-12-04)
- Resolves CONTRACT ISSUE P3A-01 (raised by the P3a orchestrator). CONTRACTS.md 1.0.1 defines the exact RFC 8785 preimage objects for `reviewDigest` (count basis) and `basisDigest` (approval basis), with golden vectors. No wire vector changes. Root reproduced the existing count `reviewDigest` (`30ca1e…`) from the defined preimage, so the frozen 1.0 vector was already consistent with it.
- Rationale: the 1.0 text listed the members but left types, optionality, row membership and the fixture implicit, so engines could diverge silently.
- **Approved by:** root.

## D-022: Reject U+0000 text and same-place transfers (2026-12-04)
- Resolves the P3a CONTRACT ISSUEs P3A-02 and P3A-03 with contract amendment 1.0.2.
- U+0000 anywhere in JSON text is a stage-3 error: 422 `INVALID_FIELD` at that field's pointer. PostgreSQL `text` cannot store it, so rejecting it at the wire keeps the three engines consistent.
- A `Transfer` line with `from == to` is a stage-3 error: 422 `INVALID_FIELD` at `/lines/{n}/to`. Such a line has no physical meaning, and the schema keeps one leg per holding for each allocation. Same-place moves that change condition (damage, repair) are unaffected.
- **Approved by:** root.

## D-023: Site-date floor for input instants (2026-12-04)
- Resolves CONTRACT ISSUE P3A-04 with contract amendment 1.0.3. Every input instant must project to an America/New_York date in 0001–9999. Because of the tzdb LMT offset of -04:56:02, the floor is `0001-01-01T04:56:02.000000Z`. An out-of-range instant is rejected at stage 3 with 422 `INVALID_TIME` at its field.
- Rationale: libraries otherwise overflow (Python `OverflowError`) or emit year 0 BC (PostgreSQL). Literal bounds make the three engines agree. No real business date is anywhere near the floor.
- **Approved by:** root.

## D-024: LGPL PostgreSQL driver allowed for the Django P3a prototype only (2026-12-04)
- **Verified:** psycopg 3.3.9 and psycopg-binary 3.3.9 declare `LGPL-3.0-only` (PyPI JSON metadata). psycopg2 2.9.13 is "LGPL with exceptions". Django 5.2 supports only these two PostgreSQL drivers, so no permissive-licensed option exists.
- Decision: the disposable P3a Django comparator may use psycopg 3 as briefed. It is never distributed, and D-019's permissive-license rule is not otherwise relaxed.
- **Owner question (bundled with the D-019 Django continuation decision):** for a self-hosted server that is never distributed, LGPL is commonly regarded as low-obligation. Would an LGPL database driver be acceptable if Django went to production? If not, Django is ineligible for production.
- Scope extended to test tooling (P3a review): the shared oracle's psycopg 3 dependency is also allowed. It is test tooling and never shipped.
- **Approved by:** root (prototype scope only).

## D-025: Canonical commissioning evidence rows (2026-12-04)
- Resolves CONTRACT ISSUE P3A-05 (from S0) with contract amendment 1.0.4. `opening_revision.before_rows` and `target_rows` are JSONB arrays of positive `{key:HoldingKey,qty:Decimal-string}` rows. Each key is full, with explicit null lot and unit. Rows are in holding-key order, and an empty side is `[]`.
- Rationale: the rows are immutable audit evidence and the oracle compares them exactly across three engines, so the encoding must be unambiguous.
- **Approved by:** root.

## D-026: Stale revision before room phase (2026-12-04)
- Resolves CONTRACT ISSUE P3A-06 with contract amendment 1.0.5. The §3 stage order stands: a stale `expectedRevision` gives 409 `STALE_VERSION` (stage 5) before any room-phase check. The fresh-key commissioning example after go-live uses the current revision 2 and yields 409 `ROOM_PHASE` (stage 7). Replaying the original key returns the original 201.
- **Approved by:** root.

## D-027: Count preview denies custody-conflicting serial observations (2026-12-04)
- Resolves CONTRACT ISSUE P3A-07 with contract amendment 1.0.6. When a positive count observation names a tagged unit that is on loan, lost, or held outside the counted scope, or is observed anywhere except its current physical position (a count never relocates a unit, per ADV-11), the count is denied at **preview** with 409 `DEPENDENCY` at `/observations/{n}`. Confirmation re-runs the check and returns 409 `DEPENDENCY` with field null if custody changed in a way the revision check did not catch.
- Rationale (root chose this over the orchestrator's alternative of keeping the preview and denying only at confirm): the error points at the exact row while the counter still has the input in hand. A review that could never be confirmed is not stored. Confirm-only denial could report only `field: null`, because confirmation carries only `reviewDigest`. The fix path is custody recovery (ADV-31/32) or a transfer, followed by a fresh count.
- **Approved by:** root.

## D-028: Scan visibility (2026-12-04)
- Resolves CONTRACT ISSUE P3A-08 with contract amendment 1.0.7.
- A plain-item scan follows global `catalog_read` and ignores where the item is stocked. One organization owns the catalog, and a scan returns only IDs.
- A tracked-unit scan follows custody:
  - physical custody needs `read` at the current place;
  - a loaned unit needs it at the loan origin;
  - a lost or terminal unit needs it at the place of last custody;
  - a never-stocked unit needs `catalog_read`.
- Hidden matches act as if they don't exist: no visible match returns 404, and only two or more visible matches return `IDENTITY_CONFLICT`.
- **Owner note:** if you ever want plain item IDs hidden from staff who only work at other temples, that would be a later scoped-catalog change. P3 assumes a shared catalog.
- **Approved by:** root.

## D-029: Inactive borrower is a business error, not "not found" (2026-12-04)
- Resolves CONTRACT ISSUE P3A-09 with contract amendment 1.0.8.
- Unknown members are a stage-4 error: 404 `NOT_FOUND`, field null.
- A known inactive member on a new checkout is a stage-8 error: 409 `DEPENDENCY` at `/memberId`. Inactive donors on receipts follow the same rule at `/donorId`.
- Settlement of an inactive member's outstanding allocations still works.
- Rationale: root chose this over the orchestrator's 404-for-both. Settlement must still find inactive borrowers, so they cannot be "invisible". Staff who are allowed to lend should see "borrower inactive" rather than a misleading "not found". Hiding which borrowers exist is not a requirement for a single-organization member list.
- **Approved by:** root.

## D-030: Count observation outside selected places (2026-12-04)
- Resolves CONTRACT ISSUE P3A-10 with contract amendment 1.0.9. An observation whose `key.placeId` is not among the input's `placeIds` is a stage-3 error: 422 `INVALID_FIELD` at `/observations/{n}/key/placeId`. Root accepted the orchestrator's recommendation.
- General rule: error pointers index the submitted document.
- **Approved by:** root.

## D-031: Settlement, damaged-use and custody-recovery failure outcomes (2026-12-04)
- Resolves CONTRACT ISSUEs P3A-11, P3A-12 and P3A-13 with contract amendment 1.0.10. Root accepted the orchestrator's recommendations.
- Unknown or hidden references are 404 at stage 4.
- Settlement:
  - an identity mismatch is 409 `DEPENDENCY` at `/lines/{n}`;
  - chronology and remainder errors are `LOAN_CHRONOLOGY` / `LOAN_REMAINDER` at the first offending submitted line, including when a race is lost.
- Damaged use:
  - a sum mismatch is 422 `ALLOCATION_MISMATCH` at the allocation's `damageFrom`;
  - invalid source lineage is 409 `DEPENDENCY` at the source entry;
  - a historical dependency with no single source is body-level.
- Custody recovery: a known but incorrect identity is 409 `DEPENDENCY` with field null.
- **Approved by:** root.

## D-032: Recovery unit visibility; empty-room opening scope (2026-12-04)
- Resolves the two CONTRACT ISSUEs left open in the P3A-R1 fix round, with contract amendment 1.0.11.
- (1) A custody recovery's `unitId` is checked at stage 4 with the D-028 custody visibility rule. A hidden unit returns 404. A visible but unrelated unit returns 409 `DEPENDENCY` with field null.
- (2) An opening with no storable coverage has the scope set `[roomId]`, stored as a single `event_place` row. Corrections, including zero-effect provenance, record and return the original's scope set as `Posted.placeIds`. There is no global-grant fallback.
- Rationale: one visibility rule for units everywhere. No event has an empty scope, so authorization can never silently widen.
- **Approved by:** root.

## D-033: Unknown entry unit (2026-12-04)
- Root found during P3a verification that the engines disagreed: PHP and Rust returned `UNREPRESENTABLE_QTY`, Django `ALLOCATION_MISMATCH`, both at `/lines/{n}/entryUnit`. The contract (1.0.12) fixes 422 `UNREPRESENTABLE_QTY` at `/lines/{n}/entryUnit` for an entry unit that is neither the base unit nor a configured conversion.
- **Approved by:** root.

## D-034: Retired item in new lines; terminated session (2026-12-04)
- From review P3A-R2. The engines disagreed on a retired item: PHP returned `PLACE_INELIGIBLE` and Rust and Django returned `REFERENCE_IN_USE`, and the contract was silent.
- Contract 1.0.13 fixes these outcomes:
  - A retired item in a new line → 409 `DEPENDENCY` at `/lines/{n}/itemId`. This is stage 8, immediately after the D-033 conversion check. It matches D-029, where a reference in the wrong state is a `DEPENDENCY`.
  - A database session terminated before commit (57P*/08*) → 503 `RETRYABLE`, with no write and the key unclaimed.
- **Approved by:** root.

## D-035: Corrections cannot target a count confirmation (2026-12-04)
- From review P3A-R3. The shared case accepted either `COUNT_BOUNDARY` or `DEPENDENCY`, and Rust rejected the request before checking action authorization.
- Contract 1.0.14: a correction of any mode aimed at a count-confirmation event fails at stage 8 with 409 `DEPENDENCY` and field null. The normal 404 (stage 4) and 403 (stage 6) checks come first.
- Rationale: confirmed counts are immutable (D-016/D-020), and a real difference is recorded by a fresh count.
- **Approved by:** root.

## D-036: Django stops after P3a; LGPL driver acceptable (2026-12-04)
- The D-019 follow-up. Django does not continue into P3b or P3c, and its P3a results stay on main as comparison evidence. P3b and P3c compare Laravel PHP 13 (the production candidate, D-013) with Laravel Rust 0.2.0.
- The D-024 owner question is answered: an LGPL PostgreSQL driver is acceptable for a self-hosted, never-distributed server. On licensing alone, Django would remain eligible.
- Rationale: in P3a the independent reviews found more defects in Django than in PHP (about 5 vs 1), and three Codex accounts are out of credits.
- **Approved by:** owner.

## D-037: Lean Laravel PHP; P3b on both Laravel stacks; P3c benchmarks in production mode (2026-12-04)
- Root's P3a reading, accepted by the owner: Laravel PHP is ahead on correctness effort (≈1 vs ≈5 engine defects found by independent review, ≈1.7× less code, faster fix rounds). P3a timings do not compare speed, because neither engine ran in production mode: PHP used the built-in CLI server (`prototypes/laravel-php/Dockerfile:18-19`) with no OPcache settings, and Rust ran a debug build (`prototypes/laravel-rust/Dockerfile:16`).
- P3b continues on Laravel PHP 13 and Laravel Rust 0.2.0 (D-036). P3b also adds a production-mode run profile per engine and reruns the P3a gate under it: PHP with OPcache enabled behind a production server (PHP-FPM + a web server, or Octane/FrankenPHP; record the choice and why), Rust built with `--release`. The debug/dev profile stays for the dev loop.
- P3c benchmarks only the production-mode profiles. If Laravel Rust shows no large, meaningful gain under the 3 GiB / 1.5 GiB caps, P4 recommends Laravel PHP on correctness and agent-effort evidence.
- P3b records implementation effort per stack (agent wall time, review/fix rounds and, where the provider reports it, token usage) as P4 comparison evidence.
- **Approved by:** owner ("keep going with your rec").

## D-038: P3b contract gaps P3B-01..04 (contract 1.0.15) (2026-12-04)
- Root ruling on the P3b orchestrator's CONTRACT ISSUEs. The normative text is in `CONTRACTS.md` 1.0.15, in the "Drafts, approval and background work" section.
- **P3B-01, drafts:** owner-only visibility with current read over the draft's references (404 otherwise). Create and update run stage 3 and 4, plus a stage 6 capability check in direct or approval mode; business stages run only at confirm/queue. A stale or posted version is 409 `STALE_VERSION`. Delete needs visibility only.
- **P3B-02, approvals:** visible to the proposer or to a distinct account with read + direct `approve` at every scope place (§2 already requires direct `approve`), so a non-reviewer gets 404, not 403. In stage 5: already approved → `STALE_VERSION`; a wrong supplied digest → `REVIEW_REQUIRED` at `/basisDigest`; a changed recomputed basis → `REVIEW_REQUIRED` null. Self-approval or a proposer who lost authority → 403. **Grant replacement increments `auth_rev` but keeps sessions**; current grants are evaluated per request (ADV-21).
- **P3B-03, exports:** server-generated report UUID, stable on replay. The leaf set is frozen at request (read ∩ report ∩ filter). The worker publishes `failed` if the requester's scope no longer covers that set, and doesn't regenerate narrower. The report and its artifact are requester-only and need current read + report on every frozen leaf (404 otherwise).
- **P3B-04, uploads:** 413 `LIMIT` for size or megapixels; 415 for media type or malformed bytes; 422 `INVALID_FIELD` at `/digest` for a missing, malformed or mismatched header. Normative 24-hour staging expiry, injectable for tests. An expired upload, or missing or corrupt bytes, on a new posting → 409 `FILE_REQUIRED` at `/evidence/{n}/uploadId`.
- **Integration conventions** (not contract): the P3a runner's `kufang_session` cookie name and `X-CSRF-Token` header carry forward to P3b.
- **Approved by:** root (the owner delegated contract rulings within the investigation).

## D-039: P3b contract gaps P3B-05/06 (contract 1.0.16) (2026-12-04)
- **P3B-05:** each engine owns the namespace and derivation of the `draft_post` `requestKey` and its internal receipt. The key must stay stable across deliveries. At most one internal receipt and one posting may commit per successful intent. The key must never collide with a client `Idempotency-Key`. The runner checks these through effects and reconciliation, not key format. This is the orchestrator's recommendation, adopted.
- **P3B-06:** after the derivative fails terminally, a visible original's thumbnail returns 404 `NOT_FOUND` (field null, no bytes). Access to the original is unchanged. This is the recommendation, adopted.
- **Approved by:** root.

## D-040: P3B-R1 rulings (contract 1.0.17) and production-profile rules (2026-12-04)
- **Contract 1.0.17** resolves the review's CONTRACT ISSUEs CI-1..3 and pins R1-02/03/05/07. See the normative block before the shared-client paragraph.
- **CI-4, ADV-15 mapping.** P3b closes ADV-15 with the retained P3a commissioning replay checks plus the ordinary receipt crash/retry with a required original. The literal versioned commissioning package with evidence belongs to the §6 decisive experiment (P3c).
- **Test hooks never run in production (R1-01).** Each engine's production launcher refuses to start when `KUFANG_P3A_TEST_HOOKS` is set. Deterministic oracle schedules run on `dev` and on a `production-test` profile, which uses the same optimized artifacts (PHP-FPM + OPcache; Rust `--release`) with hooks on. The gate then starts the real `production` profile with hooks off and runs a smoke check:
  - log in;
  - send `X-P3A-Clock` and any fault headers, and show they are ignored;
  - confirm that an expired session stays expired.

  P3c benchmarks use only the hooks-off `production` profile.
- **Upload admission (R1-04).** Stage-1 checks stay before authentication, but are bounded:
  - a concurrency limit taken before the body is read;
  - a read deadline;
  - a cap on concurrent staged bytes;
  - image dimensions read from the header before any full decode, which runs under a decoder permit.

  PHP sets the same bounds at the web-server ingress (body size, timeouts, connection limits). Each engine adds native tests.
- **Addendum (S0 questions, 2026-12-04):**
  - **Test-only source address.** With hooks on, engines take the observed login source address from a valid IPv4/IPv6 literal in `X-P3A-Source-IP`, so the runner can fill the network buckets independently (R1-12). A malformed value is treated as absent. With hooks off the header is ignored.
  - **Provenance-only approval.** `POST /approvals` with `command:"correction"` and a `provenance` correction has no signed effect, so it is a stage 3 422 `INVALID_FIELD` at `/input/correction/mode` (R1-08).
- **Approved by:** root (contract rulings delegated within the investigation).

## D-041: Count sessions are principal-bound (contract 1.0.18) (2026-12-04)
- Found during the P3B-R1 fix round. PHP binds a count session to its creator (other accounts get 404). Rust lets any authorized account confirm it. The contract named "principal-bound resources" without listing counts.
- Ruling: count sessions belong to their creating account, like drafts. Every retained P3a case already confirms counts as their creator. A distinct reviewer acts only through a `count_confirm` approval.
- S0 fixes the fixture in `approval-basis-unavailable-or-count-completed` (the original proposer, given direct `adjust`, confirms its own count) and adds a cross-account count denial case. Rust implements the binding.
- **Approved by:** root.

## D-042: P3B-R2 rulings (contract 1.0.19) and the remaining fix round (2026-12-04)
- Contract 1.0.19 resolves the four contract issues the R2 reviewer raised (draft header precedence, upload stage-1 form and order, direct count stale codes, deleted queued draft and retry budget). Each picks one behaviour where PHP and Rust differed.
- **Bounded closing rule for P3b.** One more fix round covers R2-01..08 and the 1.0.19 rules. A narrow re-review (R3) then checks only those fixes. After R3, Medium and Low findings that don't affect correctness of the comparison may be deferred to P4 or release, with a disposition. Repeated full re-reviews give diminishing returns for a disposable prototype, and finding counts per round are recorded as P4 comparison evidence.
- **Approved by:** root.

## D-043: Item visibility (contract 1.0.20) (2026-12-04)
- **Found by:** the PHP fixer, in S0 case `report-replay-serial-filter-visibility`.
  - Rust shows an item to any actor with global `catalog_read`, and otherwise requires `read` where the item is held or lent.
  - PHP requires `read` where the item is held, even when the actor has `catalog_read`.
  - The contract settled this only for `/scan` (D-028).
- **Ruling:** keep Rust's rule, which matches D-028: the catalog belongs to one organization (D-011) and an item response discloses no placement. The S0 case stays as written; PHP changes.
- **Clarification (Rust question):** "current holding" means a holding row with positive quantity, and "open loan allocation" means remaining > 0. Holdings browse with an explicit `itemId` applies the same check. Rust fixes both gaps it reported (`reads.rs` skipped the check for holdings; `catalog.rs` counted zero holdings and closed allocations).
- **Approved by:** root.

## D-044: P3b closes with deferrals (2026-12-04)
- **Owner choice:** "Accept, defer the rest". P3b merges once root's full gate at `311edd3` passes, with these deferrals:
  - **Release requirements:**
    - **R3-01/R3-02, operator isolation.** The operator CLI runs as a separate non-root process with an immutable bootstrap and no web-writable paths. Database logins use password/SCRAM authentication, never `trust`. The app role does not keep `UPDATE(enabled)`: the canonical grant moves to the operator role in the production schema.
    - **R3-03.** Upload admission keeps the client identity through a trusted proxy.
  - **P4 contract decisions:** R3-04 (retained-scope replay for draft create/queue), R3-05 (JSON `Content-Type` grammar), R3-06 (combined count stage-5 failure field), R3-07 (worker outcome precedence), R3-08 (unit visibility for filters), R3-09 (whether D-043 extends to business references). Each one picks one behaviour for the production build.
  - **Fixed now:** R3-10 (the runner probe requires the exact diagnostic). Root makes this trivial change after the gate.
- **Rationale:** the comparison question is answered. Both stacks reach identical contract results, and their P3b defect rates are similar. Further rounds keep finding rare edge cases in disposable prototypes, which costs credits without changing the comparison.
- **Approved by:** owner.

## D-045: Laravel PHP is the production stack; P3c dropped (2026-12-04)
- **Owner choice:** "Laravel PHP is probably the way to go. On the real site I think the bottleneck will likely be db anyways, not the web app." Kufang v2 is built on Laravel PHP 13 + Inertia + Vue 3 TS + PostgreSQL (D-013).
- Laravel Rust stops after P3b, like Django after P3a (D-036). Its prototypes and results stay on main as evidence.
- **P3c is dropped** (owner, same day: "I thought we did enough tests already"). Its checks move to the production build's release milestone, on the real app: a capped load smoke at 2 vCPU / 3 GiB (and the 1.5 GiB stress variant), the §6 backup/PITR and release-transition drill with measured RPO/RTO, and R4-1 read cost via query plans. The ERPNext comparator is dropped. No separate UI prototype: the P3b shared client already proved Vue 3 + TS + Inertia on Laravel PHP; the build adopts Nuxt UI 4 (F-frontend-research recommendation), validated on the hardest real screens in the first milestone with Element Plus 2 as the fallback.
- **Evidence:** P3a (≈1 vs ≈5 engine defects per independent review), P3b (`prototypes/P3B-RESULTS.md`: identical contract results, ≈1.9× less application code than Rust, Rust ≈0.69× PHP functional-runner wall time on a quiet host).
- **Approved by:** owner.

## D-046: The owner delegates the implementation plan and the R1 build to root (2026-12-04)
- **Owner instruction:** "make both changes, and go on. At this point I think you can finish the entire app and hand me the final results." This is the owner's approval to proceed from the investigation into the production build without a separate approval stop for the architecture and implementation plan.
- Root writes the P4 deliverables (architecture, risks, phased implementation plan), approves them under this delegation, and runs the implementation milestones to a verified, independently reviewed R1 app on `main`.
- Root decides open product and contract questions within `REQUIREMENTS.md` and the existing decisions. Each one is recorded as a D-entry marked "root decision under D-046" so the owner can review it at hand-off. This includes the intake/import API and item codes that D-016 reserved for the owner.
- **Owner gates that stay in force:**
  1. Any write to the staging/sample server or any other server (D-014, D-015): root presents the concrete plan and waits for confirmation.
  2. Production ERPNext and production data stay untouched; cutover stays paused (D-014).
  3. The `kufang-uploads` and `kufang-capture` repositories stay read-only, and their tools are not run. A v2 client for the importer is built in this repo and handed to the owner, or added there only with the owner's go-ahead.
- Production code goes in this public repository, so the publication rules in `AGENTS.md` apply to every commit.
- **Approved by:** owner.

## D-047: The D-044 contract questions (contract 1.0.21) — root decision under D-046 (2026-12-04)
- **R3-04, replay scope.** An idempotent replay of draft create or queue returns the original result only when the actor can currently read the scope recorded with the original receipt. The scope of the replayed request body is not used for this check; the body must still match the canonical input, or the request gets `IDEMPOTENCY_CONFLICT`.
- **R3-05, JSON `Content-Type`.** Accept `application/json` (type and subtype case-insensitive), with an optional single `charset=utf-8` parameter (value case-insensitive, optionally quoted, optional whitespace around `;`). Anything else, including other parameters, another charset or `+json` suffixes, is `415`.
- **R3-06, combined failure.** When a count submission has both a stale revision and a wrong digest, `STALE_VERSION` wins and points at the first stale revision in line order. The runner's supersession check must fail if the precedence is reversed (a non-vacuous control).
- **R3-07, worker outcome precedence.** At every attempt a worker applies, in this order:
  1. deleted or superseded source → terminal `STALE_VERSION`;
  2. current authorization lost (including a queued draft whose scope is now hidden, and a report after revocation, even after a transient error) → terminal `FORBIDDEN` with no effect;
  3. retry budget exhausted → terminal failure;
  4. a transient error → retry.
- **R3-08, unit visibility for filters.** A serial (unit) filter is authorized only when the unit's current position, or the origin of its open loan, is at a place the actor can read, or the actor has global `catalog_read`. A retained zero-quantity holding row never authorizes it. Holdings browse applies the same unit check.
- **R3-09, scope of D-043.** D-043's item-visibility predicate applies only to read and browse surfaces: GET item, and `itemId` in `HoldingsFilter` for holdings and reports. Posting and draft references are checked by each operation's own scope and source rules, so a depleted item can still be received at a readable place.
- **Approved by:** root under D-046.

## D-048: Production architecture and milestone plan — root decision under D-046 (2026-12-04)
- Per `docs/investigation/16-implementation-plan.md`:
  - **Location:** `kufang/`, a Laravel 13 / PHP 8.5 modular monolith.
  - **Runtime:** PHP-FPM + Nginx; PostgreSQL 18; queue, sessions and cache in PostgreSQL; no Redis.
  - **Front end:** Vue 3 + TS + Inertia 3 + Nuxt UI 4, with Element Plus 2 as the fallback decided at the M1 gate.
  - **Engine:** ported from `prototypes/laravel-php`.
  - **Gates:**
    - the P3 black-box runner retargeted as a regression gate;
    - per-milestone contract addenda in `docs/project/contracts/`, frozen by root before parallel slices;
    - milestones M1–M6.
- The CONTRACTS.md P3 interface (v1.0.20 + D-047 → 1.0.21) becomes the production app's `/api/v1` baseline.
- **Approved by:** root under D-046.

## D-049: Count-confirm stage-5 precedence (contract 1.0.22, corrects D-047 R3-06) — root decision under D-046 (2026-12-04)
- **CONTRACT ISSUE M1-01.** D-047's R3-06 wording ("`STALE_VERSION` pointing at the first stale revision") doesn't fit `POST /counts/{id}/confirm`, whose body is only `{reviewDigest}`. 1.0.19 already gives the combined case's two outcomes, `REVIEW_REQUIRED` with field `null` (scope revision changed) and `REVIEW_REQUIRED` at `/reviewDigest` (digest mismatch).
- **Ruling.** Stage 5 of direct count confirmation checks in this order, and the first match wins:
  1. the count is no longer pending (confirmed or superseded) → 409 `STALE_VERSION`, field `null`;
  2. a scope revision changed since preview → 409 `REVIEW_REQUIRED`, field `null`;
  3. the supplied `reviewDigest` differs from the stored one → 409 `REVIEW_REQUIRED` at `/reviewDigest`.

  So a changed revision combined with a wrong digest gives `REVIEW_REQUIRED` with field `null`. The `count_confirm` approval path applies the same order.
- **Verification.** Native tests in the production app cover each state alone and every pair. Each assertion fails if the order is reversed. The shared runner and its baseline counts stay unchanged. This replaces D-047's request for a runner-side check.
- **Approved by:** root under D-046.

## D-050: Unit visibility is custody-only (contract 1.0.23, corrects D-047 R3-08) — root decision under D-046 (2026-12-04)
- **CONTRACT ISSUE M1-02.** D-047's R3-08 also let global `catalog_read` authorize a serial/unit filter. That contradicts D-028, under which `/scan` shows a tracked unit only by its custody scope. It also contradicts the runner case `report-replay-serial-filter-visibility`, which both P3b engines passed.
- **Ruling.** A tracked unit is visible to an actor only when its current position, or the origin of its open loan, is at a place where the actor holds `read`. Global `catalog_read` covers plain items (D-028, D-043), never tracked units. A retained zero-quantity holding row never grants visibility. This applies to scan, holdings browse, unit filters, and replay of a report whose filter names a unit; such a replay returns 404 once custody read is lost.
- The shared runner and its baseline counts stay unchanged.
- **Approved by:** root under D-046.

## D-051: One tracked-unit visibility rule, D-028's (contract 1.0.24, corrects D-050) — root decision under D-046 (2026-12-04)
- **CONTRACT ISSUE M1-03.** D-050 dropped two of D-028's branches: lost or terminal units, and never-stocked units. That conflicts with the scan contract (1.0.7) and the runner case `scan-catalog-and-custody`.
- **Ruling.** There is one tracked-unit visibility predicate, D-028's. It applies everywhere a unit appears: scan, holdings browse, unit filters and report replay with a unit filter.
  - In physical custody: `read` at the current place.
  - On loan: `read` at the loan allocation's origin.
  - Recorded lost or otherwise terminal: `read` at the place of last physical custody.
  - Never stocked: global `catalog_read`.

  In every other case `catalog_read` has no effect. Deny wins. A retained zero-quantity holding row never grants visibility.
- So a unit physically held at a place the actor can't read stays hidden even with global `catalog_read` (the M1-02 case). D-032's custody-recovery reference rule is unchanged.
- The shared runner and its counts stay unchanged.
- **Approved by:** root under D-046.

## D-052: Build/test-only MPL-2.0 tools and one license metadata override — root decision under D-046 (2026-12-04)
- **Allowed, unmodified, in build/test stages only:** `axe-core` and `@axe-core/playwright` 4.14.1 (browser accessibility audit), and `lightningcss` 1.33.0 with its platform binaries (CSS build tooling), all MPL-2.0. MPL-2.0 is file-level copyleft, which applies only to modified MPL files. We don't modify these files, and D-036 already accepts LGPL for a self-hosted server that is never distributed.
- **Conditions:**
  - The license gate lists each excepted package by exact name and version, with its purpose.
  - The gate verifies that none of their implementation ships in served application artifacts.
  - The gate stays strict for every other package.
  - A version bump needs the exception re-checked.
- **`vaul-vue` 0.4.1:** an exact-version, integrity-pinned metadata override to MIT. The npm `gitHead` and the release tag both resolve to commit `1b1f6dfdba6a775410508884097443d35c9a8690`, whose `LICENSE` is MIT. There is no general allowlist for "Unknown" licenses.
- **Approved by:** root under D-046.

## D-053: D-051 does not change report generation (contract 1.0.25) — root decision under D-046 (2026-12-04)
- **CONTRACT ISSUE M1-04.** D-051's unit predicate applies to explicit unit references in a report's filter when the report is requested or replayed, and to interactive browse and scan.
- Worker generation, publication and artifact reads keep the frozen-leaf scope of 1.0.15 (P3B-03): leaf places are frozen at request time, and current `read` + `report` on them is rechecked at publication and on artifact access. Rows at those leaves are visible by custody anyway.
- No new worker grants.
- **Approved by:** root under D-046.

## D-054: Unexpected server failures use the error envelope (contract 1.0.26) — root decision under D-046 (2026-12-04)
- **CONTRACT ISSUE M1R2-05.** An unmapped server-side failure returns HTTP 500 with `{"error":{"code":"INTERNAL","field":null}}`, `Cache-Control: private, no-store`, and an `X-Request-Id` header equal to the correlation ID in the allowlisted server log. The body never includes exception text, SQL, bindings or stack traces.
- **Approved by:** root under D-046.

## D-055: Staging/sample server authority; v2 runs in parallel with ERPNext (2026-12-04)
- **Owner instruction:** "You're allowed to do anything you like to the staging/sample server. Do not touch the prod server for now. Do not change Kufang Capture. Do build a pipeline/process for interaction btw kufang-uploads and our new server, but as a parallel, not as a replacement, so the laravel version can coexist right now with ERPNext."
- **Staging/sample server:** root may change it without a per-change confirmation. This replaces D-046 gate 1 for that server; D-014/D-015's confirmation step no longer applies to it. The production server stays off-limits.
- **Root's deployment plan (Recommendation):**
  - Remove the unused ERPNext `sample` stack.
  - Keep the ERPNext `staging` stack, which the uploads workflow uses for staging-first runs.
  - Run v2 as its own Compose project behind the existing Traefik edge, reusing the `sample` hostname (its DNS already points at this host).
  - Side effect: the `temple_inventory` repo's automatic sample deployment will fail once the sample stack is gone. That repo isn't changed here.
- **Kufang Capture** stays unchanged.
- **kufang-uploads** gets an additive, parallel v2 path. Its existing ERPNext importer, workflow and rules keep working unchanged, so one reviewed batch can be applied to ERPNext as today and to v2 as well.
  - The v2 path lives in new files and commands, on a branch in the uploads repo, merged by root after verification.
  - It never runs the existing ERPNext tools, never reads `credentials/` or `backups/` beyond what the v2 path needs for its own v2 credentials, and never writes to ERPNext.
- **Plan change:** intake and the uploads v2 path (former M5) move ahead of operations (M3), right after M2. The first staging deployment happens with M2, so real data can flow into v2 early.
- **Approved by:** owner (instruction); deployment shape and ordering by root under D-046.

## D-056: PHP toolchain stays Composer + Pint + Larastan + Pest; Mago on watch — root decision under D-046 (2026-12-04)
- **Owner question:** is Mago, or another Rust-based PHP tool in the spirit of `uv`, worth using? Research: `docs/investigation/T-php-tooling.md` (ledger 5.11).
- **Evidence (Verified, 1 CPU / 1 GiB cap, `2453078`):**

  | Tool | Cold | Warm | Findings |
  |---|---|---|---|
  | Mago 1.63.2 format | 0.15 s | 0.09 s | would reformat 46 of 52 files |
  | Pint | 3.5 s | 0.2 s | — |
  | Mago analyze | 1.9 s | 1.6 s | 1,862 diagnostics, including Laravel query-builder inference gaps |
  | Larastan level 6, app + routes | 6.7 s | 0.56 s | 0 diagnostics |

  Every warm run is already under a second, so the speed gain doesn't justify the reformat churn or the loss of Larastan's Laravel understanding.
- **Decision:**
  - Keep Composer, Pint, Larastan, Pest and PHP-FPM + Nginx.
  - Persist the Pint and PHPStan caches across disposable containers.
  - Extend Larastan's scope to `tests/` and fix its 40 findings (in M2).
  - Mago is on watch: revisit at M6 or when it gains a Laravel analyzer extension. No optional second linter for now.
- **Approved by:** root under D-046.

## D-057: A lost captured session ends a queued job `UNAUTHENTICATED` (contract 1.0.27) — root decision under D-046 (2026-12-04)
- **Trigger:** the M1 root gate at `2453078` (ledger 5.10). In `dev` and `production-test` the independent runner reported 82/2/3: `operator-disable-enable-revokes-sessions` and `queued-draft-current-grants-version-session` expect `UNAUTHENTICATED`, but the M1R-04 fix had changed the worker to `FORBIDDEN`.
- **Ruling:** D-047 R3-07 step 2 ("current authorization lost") means lost grants or scope, which give `FORBIDDEN`. A captured session that is missing, expired or revoked, or whose account is disabled, is lost authentication and gives terminal `UNAUTHENTICATED` with no effect. `STALE_VERSION` still wins first. This is what §3, the runner and both P3b engines already did.
- **Consequence:** M1R-04 was a wrong finding, and root wrongly approved its fix. The fix is reverted; the Pest cases now assert `UNAUTHENTICATED` (stale source still `STALE_VERSION`). Lesson recorded for root: check a reviewer's contract reading against the runner cases before approving.
- **Approved by:** root under D-046.

## D-058: M2 addendum freeze, rulings M2-01..04 and corrections (contract 1.0.28) — root decision under D-046 (2026-12-04)
- **Frozen:** `docs/project/contracts/M2.md` at `d9973b1` on `integration/m2`, with corrections C1–C3 below applied by the orchestrator. Root checked each new rule against CONTRACTS v1.0.27, `contracts/M1.md` and the runner registry.
- **M2-01 approved.** OPN-01 is a separate live `opening_declaration` event on the ordinary posting path, with the scoped direct `open_stock` grant (plus `backdate` when historical). Active history means any committed effect on the item/place pair at any effective date, except an original/inverse pair fully compensated by an exact reverse; it gives 409 `REFERENCE_IN_USE`. Commissioning rooms give `ROOM_PHASE`; `/openings/replace` is unchanged. The exact reverse of a declaration needs `correct` and `open_stock`.
- **M2-02 approved.** A new `GET /scan/candidates` returns scoped, explicit choices for item, place, lot and unit, using the proposed lot predicate (global `catalog_read`, or positive lot stock or an open loan at a readable place, matching D-043 for items).
- **M2-03 approved, narrowed by C1.** New grant names: scoped `manage_places` and `open_stock`; global `manage_people`. Only `adjust` and `dispose` admit approval mode. Guarded deletion and the retained-reference index are approved as proposed.
- **M2-04 approved.** Optional `activityId`, `recorderId`, `handlerId` and `witnessId` on receipt, issue, transfer and checkout input. When all are absent or null they are dropped before hashing, so every M1 hash, vector and DTO stays byte-identical. Supplied references join the captured scope.
- **C1 · Account lifecycle stays operator-only (D-047 R3-01/02).** The web app never inserts accounts, never writes `enabled` or `password_hash`, and has no `requiresPasswordSetup` marker. The operator CLI gains `account-create` (login plus a password from stdin, audited like the other operator commands) next to `password-reset`, `account-disable` and `account-enable`. HTTP account administration lists accounts (`{id,login,enabled}`, read-only) and edits grants through the frozen `PUT /admin/grants` with global `manage_grants`. The admin UI shows the exact CLI command for lifecycle actions.
- **C2 · The original `/scan` keeps its M1 resolution set exactly** (item codes and their aliases, a unit's current asset tag and current manufacturer serial; D-028 counts). *(Clarified for CONTRACT ISSUE M2-05: root's first list left out the current manufacturer serial, which the runner case `scan-catalog-and-custody` relies on.)* Barcodes, printable `KF:` codes, old place paths and manufacturer-serial aliases resolve only through `/scan/candidates`, which the M2 UI uses.
- **M2-07 (query names):** `GET /units/tracked` takes `q` (exact, case-sensitive: current asset tag, current manufacturer serial or a historical manufacturer-serial alias) and an optional `itemId` (D-043 visibility, otherwise 404), plus the common `limit`/`cursor`. D-051 applies before filtering and pagination.
- **M2-08 (rename under a hidden ancestor):** `PUT /places/{id}` may omit `parentId` to keep the current parent; explicit `null` is a root request (temples only); the two hash differently. A label or code edit that keeps the parent needs read and direct `manage_places` at the node, not read at a hidden ancestor. Responses never disclose hidden ancestry; a response `parentId` of `null` means root or not visible.
- **C3 · Authorization follows the current tree.** Grants resolve by closest current ancestor (CONTRACTS §2), so after a move a place's history, including its earlier events, is visible under its new ancestry and no longer under the old one. `path_at_post` keeps the old path text. A move that changes the temple needs `manage_places` at both temples, and the admin UI states this consequence before confirming.
- **Approved by:** root under D-046.

## D-059: First-administrator bootstrap (CONTRACT ISSUE M2-06) — root decision under D-046 (2026-12-04)
- **Problem:** on a fresh stack no account can call `PUT /admin/grants`, and the operator CLI can't write grants.
- **Ruling:** the operator CLI gets `account-create --first-admin`. It succeeds only when the account table is empty, and it serializes with every other operator account creation.
  - In the same transaction, it creates the account and gives it direct global grants for every frozen M1 and M2 capability, including `manage_grants` and `approve`. It writes one operator audit entry.
  - It is implemented as one narrow `SECURITY DEFINER` routine owned by the migration role, with `EXECUTE` granted only to `kufang_operator` and a fixed `search_path`. The operator role gains no general write on `capability`.
  - It fails with a clear message once any account exists.
- Ordinary `account-create` makes an account with no grants. An administrator then grants it through `PUT /admin/grants`.
- **Tests:**
  - the first-admin path works on an empty table and is denied on a non-empty one, including a race between two first-admin calls;
  - the runtime and operator roles can't call the routine's internals directly;
  - the new administrator can log in, grant another account, and post.
- **Approved by:** root under D-046.

## D-060: M2R review rulings — root decision under D-046 (2026-12-05)
- **M2R-02, grant documents:** global `manage_grants` gives no place visibility. `GET /admin/accounts/{id}/grants` and the account page return 404 for the whole grant document when any grant scope names a place the caller can't read; rows are never filtered, so whole-set replacement stays safe. This matches ACL-02 whole-document visibility and the frozen write route, which already gives 404 for a hidden place.
- **M2R-06, editor defaults:** a reopened draft never re-binds a saved line to the common default. Saved lines keep their concrete `to`; the default fills only rows created in the current editing session and rows the operator explicitly sets to "use default". No editor metadata goes on the frozen wire.
- **M2R-07, legacy codes:** no M1 data has been deployed, so no identity-preserving mapping is needed. The M2 migration refuses, with an actionable diagnostic, any existing local code containing `/` or any flattened path collision. A constraint forbids `/` in new local codes.
- **M2R-01, M2R-03, M2R-04, M2R-05:** defects, fixed as the reviewer recommends (alias matches recheck the current visibility of the alias's recorded ancestors; preference replay rechecks every place the original summary disclosed; supplementary unit labels apply the D-051 predicate; item scans stage quantity one with a guarded undo).
- **Approved by:** root under D-046.

## D-061: Receipt scans stage separate rows; no merging — root decision under D-046 (2026-12-05)
- **Why:** three review rounds (M2R-05, M2R2-01..05, M2R3-01..05) each found new wrong-stock paths in the logic that merged a scan into an existing row (destination mode, entry-unit conversion, unassigned lot allocations, active-row tracking, async races).
- **Ruling (SCN-02):** each eligible item or serial scan in the receipt editor stages **one new row** of exactly one base unit for the scanned item. It never increments or merges into an existing row or allocation.
  - The new row takes the destination **and** destination mode (common default or explicit override) of the row that was active when the scan **started**. If that row was removed, or its destination or mode changed while the lookup was pending, the result is discarded with a message.
  - A lot-tracked item's new row has its own unassigned lot allocation, which the operator picks.
  - Undo removes exactly the row its scan created, only while that row is unedited and unsaved; it is disabled while saving, kept after a rejected save and discarded after success (M2R2-04 stays).
  - Operators can merge duplicate rows themselves by editing; the server accepts several lines for the same item and destination.
  - Manual lot selection still merges an explicitly chosen duplicate lot within one line (M2R2-03). Quantity arithmetic normalizes trailing fractional zeros (M2R3-05).
- **M2R3-06:** `unitScales` is recomputed on every receipt page response, including partial reloads, and is `null` without `catalog_read`.
- **Addendum after M2R4 (general rule for every scan in every editor):**
  - **Bind at start:** a scan binds, when it starts, to stable identities: the row key and, for a lot or serial lookup, a stable allocation key, plus the destination and mode. When the result arrives, it applies only if every bound target still exists unchanged; otherwise it's discarded with a message. Never re-resolve "the first blank" or "the active row" at response time.
  - **No merging from scans:** the top-level scanner assigns a lot only to the bound empty allocation. If that lot is already on the line, it tells the operator and changes nothing. Duplicate-lot merging stays only in the explicit allocation picker.
  - **Undo:** an undo that removes the active row makes the scan's source row active again. If the source row is gone, there's no active row until the operator picks one.
  - **Pending scans:** these are tracked at the draft level. Save and confirm are disabled until every pending scan has applied, been discarded or been cancelled.
- **Approved by:** root under D-046.

## D-062: Editor async hardening rules and a bound on the M2 editor review loop — root decision under D-046 (2026-12-05)
- **Why:** four review rounds on the receipt editor (M2R-05 → M2R5) each closed the reported paths and found deeper async edge cases (camera, pickers, in-editor item creation, save-to-reload). The backend, contract and runner stayed green throughout.
- **Rules for every draft editor (applies now and in M3):**
  1. **Lock through navigation:** from the start of save, confirm, queue or approve until the resulting navigation or reload has finished (or the request failed), the editor accepts no edits, scans or lookups.
  2. **Bind every async result:** scans, lot lookups and in-editor item creation bind at start to stable row/allocation keys and a row revision (bumped on every edit to that row). A result whose bound revision changed is not applied; the operator is told, and a created catalog item stays available for explicit selection.
  3. **Camera lifecycle:** camera detection runs only while its scan panel is open and visible. Collapsing it stops detection and settles any pending lookup. A code counts as handled only once it is accepted, and the operator is told to rescan a code that left the frame first.
  4. **No implicit merges:** no scan or exact-match lookup merges allocations. The lot picker merges a duplicate lot only after the operator explicitly selects the displayed lot.
  5. **No silent cancellation:** cancelling a pending lookup (for example by switching pickers) shows a message in the editor.
- **Loop bound:** one fix round for M2R5-01..06 under these rules, then a check limited to those findings. Any further editor finding goes to the M3 backlog (operator workflows RCV/UX hardening) rather than blocking M2. This is safe because v2 on staging is not the system of record: ERPNext stays authoritative (D-055), and production cutover is paused. Backend, authorization, contract or data-integrity findings still block.
- **Approved by:** root under D-046.

## D-063: M5 intake freeze rulings (CONTRACT ISSUES M5-01..04) — root decision under D-046 (2026-12-05)
- **Freezes** `docs/project/contracts/M5.md` at `integration/m5` `8b496f4` plus these rulings.
- **M5-01 · serials and opening times: accepted as recommended.**
  - Commissioning intake takes exact serial targets under the native same-room custody rules. Cross-room serial moves, guessed units and active-loan or terminal units are rejected.
  - Live serial intake movements wait for a separately reviewed M3 contract.
  - The native ledger instant stays the guarded apply instant (D-016), one per plan. The reviewed source opening time (the approved batch instant for a first opening, kept through later replacements, emptying and reopening while commissioning) is stored in intake lineage, not as a backdated ledger event.
  - This answers the open INTK-07/08 question in `REQUIREMENTS.md`. INTK-08's "retain existing opening times" is read as retaining the reviewed source opening instant.
- **M5-02 · legacy reconstruction: accepted.**
  - Older reviewed uploads batches (including those without `stock_mode`) may be projected offline into complete commissioning targets for a fresh v2, using the uploads initial-count projection order.
  - Source moves and dates are kept as evidence. ERPNext database documents are never translated, and legacy history folds are never recreated.
  - A gap that prevents complete reconciliation needs a reviewed supplement or is reported as an explained mismatch.
- **M5-03 · formats and manuals: accepted, intake route only.**
  - Still WebP and PDF originals are admitted with the stated limits; the core JPEG/PNG upload route and its vectors stay unchanged.
  - `manual` becomes a private item attachment role. PDFs are never rendered or derived server-side and are delivered as private downloads with `nosniff`.
  - Reference-only evidence is retained by digest as a durable blob reference. Cover supersession keeps history.
- **M5-04 · approval trust: attestation by the authorized submitting account.**
  - An intake token is issued only by the operator CLI, bound to an account and limited to that account's current grants. Its holder attests that the external review approved exactly the normalized review digest, skips and source.
  - The server records the attestation, the submitting account, the artifact digest and the reference. A changed plan or basis needs a new attestation.
  - Native second-approver rules still apply to M3 transaction mode.
  - **Why:** the uploads workflow's review happens outside v2 with the owner, and v2 on staging is not the system of record (D-055). An independently authenticated reviewer or signed artifact is **revisited before production cutover** (M6 hand-off list).
- **Approved by:** root under D-046.

## D-064: Resolving flagged observations (CONTRACT ISSUE M5-05), and rehearsal approvals — root decision under D-046 (2026-12-05)
- **M5-05: add an explicit flag, as recommended.** An observation in a plan may carry `resolveReview?: boolean`. Omitted normalizes to `false`, and the flag is part of the normalized plan and its review digest.
  - **When `true` is accepted:** the locked observation already has `needsReview=true`, its `expectedRevision` matches, and the plan carries an explicitly reviewed, currently eligible mapping for it.
  - **What clears the flag without a stock change:** a matching room `verify`.
  - **What clears it with a stock change:** a complete room `replace` in the same approved plan.
  - **Otherwise:** `true` is rejected with 422 `INVALID_FIELD` at that observation's `resolveReview`. If the flag isn't set, or the revision is stale, the usual stale-basis rules apply.
  - The resolution appends a new observation revision; old revisions and their links remain resolvable. Without the flag, an approved plan never clears `needsReview`, including a metadata-only edit.
- **Rehearsal approvals (S4):**
  - **Local rehearsal:** the run is on a disposable local stack, so root authorizes the orchestrator to attest approval of each generated plan. The artifact is that plan's private preview report under `kufang2-data/m5-rehearsal/`; its digest goes in the attestation, and the reference reads "local rehearsal, root authorization D-064". Private rows never go into chat or commits.
  - **Staging:** root approves each plan after reviewing it.
- **Approved by:** root under D-046.

## D-065: Repopulation uses a current-state snapshot, not a replay of history — root decision under D-046 (2026-12-05)
- **Why:**
  - The S4 rehearsal replayed the historical uploads batches in order: a baseline, then 55 parts of four oversized batches. 40 parts plan exactly. 15 are blocked on legacy review inputs that only the owner could supply:
    - 170 observation-to-collection mappings;
    - 19 conflicting Capture photo records;
    - 11 original-owner dispositions;
    - 7 legacy-media retentions;
    - room renames, a warehouse parent, a stock room and a skip reason.
  - INTK-09 asks for repopulation from **current** authoritative uploads data. It does not ask for a replay of each historical batch. History-faithful replay would recreate the legacy workflow's own gaps in v2.
- **Ruling:**
  - **Seed (INTK-09 and the staging seed):** one approved snapshot plan, split into room-group parts only where the plan bounds require it.
    - **Room targets:** the current complete target for every room, from the current uploads state (the register's current item × room quantities, cross-checked with the latest batch projections where they exist).
    - **Catalog:** the current items, with their current codes, titles, notes and units.
    - **Observations:** the current register rows (Capture entry → item and room), with their current status.
    - **Evidence:** the current cover and gallery media and the Capture originals that exist by digest.
  - **History:** historical batches are referenced as source evidence (batch refs and digests in observation and collection provenance), not replayed as stock commands.
  - **Gaps:** a current-state gap, such as a missing original's bytes, a photo whose owner is ambiguous, or an observation with no current room, becomes an explicit reviewed skip or a reference-only link with a stated reason. Each one is counted as an **explained** mismatch in the report.
  - **After the seed:** new uploads batches go through the normal per-batch v2 path (S3) in parallel with ERPNext.
  - **Kept as evidence:** the work already done (the exact baseline, the zero-write replay over 22 business tables, the 40 offline-verified historical parts). It is not required for the exit gate.
- **Exit gate (M5 brief):** the rehearsal passes when the snapshot seed reconciles item and room totals with the register with zero **unexplained** mismatches, and an identical replay of the whole seed writes zero.
- **Approved by:** root under D-046.

## D-066: Bound on the M5 snapshot-builder review loop — root decision under D-046 (2026-12-05)
- **Why:** three review rounds (M5R, M5R2, M5R3) found progressively narrower edge cases in the offline snapshot builder (`tools/uploads-v2 snapshot`). The builder's output is a private plan that root reviews and approves before apply, and the server revalidates every plan (authorization, stock rules, digests).
- **Ruling:**
  - M5R3-01 (High: a file name alone verified media) is fixed by root in the builder, commit `integration/m5` after `ca5a71e`.
  - **Moved to the backlog:** M5R3-02 (separate direct and shelf register rows), -03 (an oversized basis response doesn't split), -04 (BZIP2 ZIP rejected), -05 (recursive matcher depth) and -06 (the packer ignores the JSON byte bound). Each fails closed with a structured error or a refused build. None can admit wrong stock or media. The real current data doesn't hit them: the private rerun matched exactly. They go to M6 hardening.
  - Further builder findings go to M6 unless they can admit wrong stock, media or scope.
- **Approved by:** root under D-046.

## D-067: M3 freeze rulings (CONTRACT ISSUES M3-01..05) — root decision under D-046 (2026-12-05)
- **Freezes** `docs/project/contracts/M3.md` at `integration/m3` `8dfb192` plus these rulings.
- **M3-01 · count clock: native rule.** The frozen §2 time rule governs counts: a preview up to +5 minutes ahead is clamped to now, and confirm checks the pinned applied instant (runner `counts.py` clock case). REQ-CNT-02's "60 seconds ahead" is read as satisfied by that rule; no separate editor or release clock rule is added.
- **M3-02 · draft kinds: accepted as recommended.** The draft-kind expansion in M3.md §D is frozen, together with the linked-version precedence for direct and approval finalization. Existing native review endpoints stay. A stale linked version can't post through any entry point.
- **M3-03 · signed copy after posting: accepted.** Section E's append-only signed-copy route is frozen. It needs direct `attach` and an active receipt, uses native media admission (JPEG/PNG), and evidence retention is guarded. A posted receipt never loses an earlier signed copy.
- **M3-04 · approval-mode agent recounts: no atomic agent approval in R1.**
  - Transaction-mode intake applies only operations the token's account may complete with direct authority, such as recounts within its authority and matches.
  - Where a signed adjustment needs a distinct second approver, intake returns the native `APPROVAL_REQUIRED` with no effect. The operation is then completed through the native UI review by a distinct approver.
  - The external attestation (D-063 M5-04) is never treated as a second principal.
- **M3-05 · flagged observations in live rooms: they stay pending.**
  - Transaction-mode schema v2 rejects `resolveReview: true` with 422 `INVALID_FIELD` at that flag.
  - Flags are cleared only by the D-064 commissioning paths (verify or complete replacement while the room is still commissioning).
  - Live-room flags remain visible for follow-up. A rule for clearing them from live evidence is a later decision.
- **Approved by:** root under D-046.

## D-068: Bound on the M3 review loop — root decision under D-046 (2026-12-05)
- **Why:** M3R found 8 issues (2 High). Its confirmation pass, M3R2 (`192bca7..740f6a6`), confirmed 5 fixed and 3 partial, and found 5 narrower issues. Two of them are High privacy and error-order gaps (M3R2-01 approval writes, M3R2-02 count preview stage order).
- **Ruling:**
  - M3R2-01..05 are fixed in one more round, each with a regression test that fails before the fix.
  - A final confirmation pass checks only those five fixes and their adjacent callers.
  - After it, a new finding blocks the merge only if it can leak hidden data, admit wrong stock, break the frozen contract error order, or lose an operator's saved work. Everything else goes to the M6 backlog with its review ID.
- **Approved by:** root under D-046.

## D-069: M4 freeze rulings (CONTRACT ISSUES M4-01..03) and notification noise — root decision under D-046 (2026-12-06)
- **Freezes** `docs/project/contracts/M4.md` at `integration/m4` `5178c02` plus these rulings. REQ-REP-02's history mode was already settled by D-017 (P2R-10) and is not reopened.
- **M4-01 · evidence retention: accepted as recommended.** Posting-time evidence, M3 signed copies, M5 accepted and reference-only links, superseded covers and published export originals keep their bytes with no automatic expiry in R1. Only optional M4 post-posting evidence and non-protected item associations can be detached (direct `correct` plus the §E write authority), leaving a tombstone and audit entry. A compensated event's evidence is read-only. Physical byte reclamation stays off until an explicit backup/media horizon is configured; M6 sets that horizon together with the backup design. This also answers the REQ-MED-02 DECISION NEEDED on superseded evidence.
- **M4-02 · XLSX precision: accepted.** Quantity cells stay numeric. A value whose canonical decimal doesn't round-trip at Excel's 15 significant digits fails the XLSX export with `LIMIT` and a Chinese message pointing to CSV or PDF. Real stock (scale 0 and 6) never comes near the bound; tests cover both sides of it.
- **M4-03 · attachment formats: PDF and UTF-8 text accepted; WebP rejected.** REQ-MED-02's acceptance test needs image, PDF and text samples, so the separate bounded `POST /media/uploads` route admits private PDF (16 MiB) and UTF-8 plain text (1 MiB, no NUL) for M4 optional item and event media only. Still WebP is not admitted in R1: no R1 requirement needs it, the standard iPhone picker delivers JPEG, and it would add a decoder surface. JPEG/PNG and the M3 signed-copy admission are unchanged.
- **Root addition · notification noise (NOT-01, §F).** An account never gets an inbox notice for its own posting, correction or count. Inbox entries go to every other authorized reader as §F says. Push for movement, correction and count notices is opt-in per account (`pushEvents`, default false, added to the notification preferences next to `dailyExpiryDigest`). Export results, the daily digest (when opted in) and device tests push to enrolled devices without that flag. Reason: a few operators posting all day would otherwise push every phone on every receipt.
- **Approved by:** root under D-046.

## D-070: Rolling staging back from M4 needs a matched restore (CONTRACT ISSUE M4-04) — root decision under D-046 (2026-12-06)
- **Issue:** an image-only rollback to the M3 image over a database that already holds M4 supplemental event attachments would run M3's older place-scoped authorization over them, so M4's whole-document rule wouldn't apply.
- **Ruling: accepted as recommended.** A downgrade from M4 to M3 on staging restores the matched pre-M4 set: the M3 image, the database dump taken just before the M4 upgrade, and the private media as of that dump. An image-only rollback is allowed only while no M4-only data exists (straight after the upgrade, before any M4 write). The release runbook says so, and root takes the pre-upgrade backup as for every release.
- **Approved by:** root under D-046.

## D-071: M4R fix round, export resource budget and a bound on the M4 review loop — root decision under D-046 (2026-12-06)
- **Why:** M4R (`main...e598739`) found 8 issues (4 High): export authorization dependencies (M4R-01/02/04), export resource bounds (M4R-05), rollback safety (M4R-07), and smaller cursor, retention and sign-out gaps.
- **Ruling:**
  - All of M4R-01..08 and the reviewer's listed test gaps are fixed in one round, each with a regression test that fails before the fix (or, for M4R-05 and M4R-07, a measurement or a guarded command that demonstrably refuses).
  - **M4R-05 budget:** retrieval stops at the frozen row caps and a byte budget before the full result is materialized; one wall-clock deadline (120 s) covers retrieval, rendering and packaging; output spills to bounded private storage. Acceptance: a staging-cap run (worker 160 MiB) at the CSV and XLSX row caps with maximum-length notes and many groups peaks at or below 120 MiB (25% headroom) or fails cleanly with `LIMIT`. If that can't be met at the frozen caps, the fixer raises a `CONTRACT ISSUE` proposing lower caps instead of shipping a thinner margin.
  - **M4R-07:** the runbook documents the D-070 matched restore. The rollback command refuses an M4→M3 image downgrade when any M4-only row exists, scheduler-created rows included, and names the restore procedure.
  - A confirmation pass then checks only these fixes and their adjacent callers. After it, a new finding blocks the merge only if it can leak hidden data, admit wrong stock, break the frozen contract error order, or lose an operator's saved work or files. Everything else goes to the M6 backlog with its review ID.
- **Approved by:** root under D-046.

## D-072: M6 scope and plan — root decision under D-046 (2026-12-06)
- **Owner instruction:** "You can plan and start it."
- **Scope.** M6 is the implementation plan's release-readiness milestone, plus the backlog that the review-loop bounds deferred to it (D-066, D-068, D-071).
  - **Plan items:**
    - REQ-OPS-01..05;
    - the three runner cases D-045 deferred, `paired-capped-load`, `timed-peak-with-backup` and `decisive-release-transition-and-physical-restore`, run as drills on the real app;
    - R4-1 query plans;
    - pgBackRest with WAL archiving;
    - a PITR drill with RPO ≤ 15 min and RTO ≤ 2 h measured locally;
    - the V1→V2 release transition with a leased job;
    - a security self-review, an accessibility pass, and the operator runbook.
  - **Backlog:**
    - RN-STG-01..03, and the client half of RN-STG-04 (the server half landed in M4);
    - M1R3-03, M3R3-03, M3R4-01;
    - M4R2-03, M4R2-04, M4R3-02;
    - M5R3-02..06;
    - the media retention horizon (M4-01);
    - the D-056 Mago re-check.
- **Adaptations to the plan:**
  - **Staging deployment.** The plan's "staging deployment plan prepared and not executed" is superseded by D-055: v2 already runs on staging. M6 documents the running deployment and its changes, and root executes them.
  - **Cutover runbook.** It is drafted to fit the one-day write freeze (REQ-OPS-04) and stays unexecuted. Cutover stays paused.
  - **Off-host backups.** The real off-host target needs an account and credentials only the owner can provide. M6 makes the repository configurable (local POSIX or S3-compatible) and runs every drill against a local repository. Until the owner names a target, staging backs up to a repository on its own host. That gives point-in-time recovery from logical errors, not from losing the host, and REQ-OPS-03 stays partly open.
- **Freeze questions for root:**
  - **M6-01:** the latency and throughput thresholds that REQ-OPS-01 left as DECISION NEEDED.
  - **M6-02:** the media retention horizon tied to the oldest recoverable backup point.
- **Delegation:**
  - The orchestrator runs on codex_ws4 (brief `briefs/M6-orchestrator.md`), with workers spread across codex_ws1/2/3/5.
  - Root's independent reviews run on the personal account: a milestone review and a separate security review.
  - After merge, root deploys M6 to staging, bootstraps backups there and runs a restore check into a scratch project.
- **Hand-off.** It follows M6:
  - a final independent review with no open High finding;
  - the hand-off package from the implementation plan;
  - `HANDOFF.md`, listing every root decision under D-046 for the owner.
- **Approved by:** root under D-046, with the owner's go-ahead to plan and start M6.

## D-073: M6 freeze rulings (CONTRACT ISSUES M6-01, M6-02) — root decision under D-046 (2026-12-06)
- **M6-01 (the REQ-OPS-01 DECISION NEEDED).**
  - The primary-cap service budgets in `contracts/M6.md` §D are adopted as initial release thresholds:
    - current reads: p95 1 s / p99 2 s;
    - historical reads and ordinary mutations: 2 s / 4 s;
    - evidence upload and CSV enqueue: 3 s / 6 s;
    - 1,000-line posts: ≤ 20 s each;
    - CSV and image derivative work: ≤ 120 s each;
    - throughput: ≥ 95% of offers completed in the window, with a drain of at most 120 s.
  - These numbers are uncalibrated. A miss is reported with its measurement and cause, and the threshold is never relaxed silently.
  - Lost work, a scope leak, an unplanned error or a primary-cap OOM always fails the gate.
- **M6-02 (media retention horizon, M4-01).**
  - Physical reclamation needs both a 35-day minimum orphan age and proof from a verified combined recovery catalog that no retained restorable point, in-flight checkpoint, release hold or active restore references the bytes.
  - A missing or stale catalog disables destructive cleanup.
  - The setting stays unset by default. Root turns it on per environment only after that environment has a verified catalog.
- **Release-transition drill.**
  - V1 is the milestone's starting `main` image and V2 is the M6 build.
  - No job-payload version change is added to production code just for the drill. A test-only variant may live only in the drill harness.
- **Bounds:**
  - the checkpoint writer barrier holds writers for at most 2 s, and the load drills measure it;
  - a 100× load run stops after 2 hours of wall time and is reported;
  - the ops status endpoint is internal only, and the CLI is the primary interface;
  - deploy refuses activation without the dedicated edge network (RN-STG-01).
- **Approved by:** root under D-046.

## D-074: M6 load results — scope of the M6-01 thresholds, upload retry and gate networking (CONTRACT ISSUE M6-01, second ruling) — root decision under D-046 (2026-12-07)
- **Evidence** (`kufang/RESULTS.md` M6, runtime 61fbe28, exact caps):
  - **1×:** steady and mixed peak pass. Mixed peak current p95 0.326 s, all holdings reconciled.
  - **10× steady:** passes.
  - **10× mixed peak, three repetitions:** current p95 0.917 / 0.876 / 1.004 s. #2 had two upload 503 `RETRYABLE`, each offered while the same client's previous upload was still in flight.
  - **10× peak with a differential backup:** the backup verified in the window with a 0 ms writer hold. Current p95 was 3.41 s and ordinary p95 4.74 s.
  - **100× primary peak:** saturates. 75% of offers completed in the window, p95 about 51 s, and PostgreSQL was throttled in 81% of CPU periods. Holdings reconciled.
  - **100× stress at 1.5 GiB:** the worker cgroup recorded 12 OOM kills. Holdings reconciled.
  - Real staging data is at the 1× scale: 655 holdings, against 748 in the 1× fixture.
- **Rulings:**
  1. **Where the thresholds gate.** The M6-01 thresholds gate the 1× and 10× scales at 2 vCPU / 3 GiB. At 10× each class is judged on the **median of the three repetitions'** p95 and p99. The 100× primary peak and the 1.5 GiB stress run are **capacity characterization**: report the saturation point, CPU throttling and memory. Their correctness requirements still gate, at every scale:
     - every final holding reconciles;
     - no scope leak;
     - no work is lost after the client's retry budget;
     - a worker OOM kill loses no job: its lease expires and is re-claimed with one effect.
  2. **Upload `RETRYABLE` is retried by clients, as the contract intends.**
     - The browser upload path retries a `RETRYABLE` upload automatically, with the same bytes, a bounded backoff honouring `Retry-After`, and at most 4 attempts within 10 s. It shows the error only after that.
     - The load harness models the same client.
     - An offer that succeeds within the budget is a success, with latency measured from the first attempt.
     - The nginx one-upload-per-client rule stays unchanged.
  3. **Backups during the day:**
     - Full and differential backups run off-hours by schedule, and every backup and checkpoint process runs at the lowest CPU and I/O priority available (cgroup CPU weight or nice/ionice).
     - The daytime operation is the 5-minute media checkpoint. A 10× mixed peak with checkpoints only (no full or differential backup) must meet the ruling-1 thresholds.
     - `timed-peak-with-backup` with a differential keeps its correctness gates: backup verified in the window, barrier ≤ 2 s, every holding reconciled, no unplanned errors. Its latency is reported against the thresholds but doesn't gate.
  4. **Sizing for the owner.** The hand-off records the measured headroom and recommends at least 3 vCPU for the production host before cutover. Cutover stays paused, and the owner decides.
  5. **Gate networking.** The brief's "no external services" covers the application, tests and drills. It does not cover image builds and dependency audits. The fresh-clone gate may reach the package registries and pinned downloads its Dockerfiles and audits already use, as in M1–M4.
- **Approved by:** root under D-046.

## D-075: M6 load — CPU-set method and refused uploads at saturation (CONTRACT ISSUE M6-01, third ruling) — root decision under D-046 (2026-12-07)
- **Evidence** (`kufang/RESULTS.md` M6, "Root reruns on a shared CPU set"):
  - Quota-only caps throttled PostgreSQL in bursts while other services idled. On one shared 2-CPU set, the gating 10× checkpoint-only peak had current p95 0.160 s and the differential pair passed with the backup verified in the window.
  - The 100× peak at 3 GiB refused 11 uploads with `RETRYABLE` after the four-attempt budget. There was no partial effect: 11 receipts absent, none extra. The browser tells the user to retry with the same content.
- **Rulings:**
  1. Load samples run on one shared CPU set sized to the vCPU budget, with the per-service quotas kept. The D-074 10× medians from the quota-only method stand. They are the more pessimistic measurement and already pass.
  2. In D-074 ruling 1, "no work is lost after the client's retry budget" means no request that was accepted or reported as successful goes missing. A request refused with an explicit retryable error, with no partial effect and the failure shown to the client, is an overload refusal. It counts toward the saturation characterization, not as lost work.
  3. The ≥ 3 vCPU production recommendation from D-074 stands.

## D-076: M6 review dispositions — steady-run coverage and backup isolation — root decision under D-046 (2026-12-07)
- **Evidence:** the independent milestone and security reviews (REVIEW_FINDINGS "Review M6R") and the fix confirmation (M6R2).
- **Rulings:**
  1. **Steady runs cover every M6-01 class.** Gated 1× and 10× steady runs add two all-authorized CSV requests (at 25% and 75% of the window) and 20 image uploads spread evenly across it. These are non-main offers, so the 4/s main stream and its throughput floor are unchanged. This is stricter than the frozen schedule in contracts/M6.md §D, which put CSV and images only in the peak. It amends that schedule, and each gated run must report every class.
  2. **S-F1 (Medium) is accepted for staging and must close before production cutover.** Exploiting it needs code execution as `postgres` inside the DB container. Tracked as M6S-01: move archive-push and backup execution to the repository side behind a narrow request protocol, so the DB side can no longer reach a full pgBackRest repository server. On S3, also enforce immutability on the server side (versioning plus object lock, or a policy denying delete and overwrite to the writer key).
  3. **S-F5 (Low) must also close before production.** Tracked as M6S-05: run the expiry and restore runners with `--cap-drop ALL`, only the capabilities they need and `no-new-privileges`, and run expiry under the broker's lock.
  4. **S-F6 is accepted as documented.** The ops bearer is not a boundary against code running inside the web container.
  5. **N7 is accepted.** The load drain waits on every outbox topic. The load workload must not create jobs that the load stack's worker cannot claim.


## D-077: M6 media checkpoint fix, staging backup schedule and production sizing — root decision under D-046 (2026-12-07)
- **Evidence:**
  - The staging bootstrap at `cb23c98` verified the full backup and WAL, but the media step failed: the checkpoint copied and read back all 4,731 files (3.1 GB) on every run, which cannot finish in the 240 s deadline at 0.25 vCPU.
  - The fix (`fix/m6-media-checkpoint-scale`, merged as `3de6b09`) passed three review rounds (REVIEW_FINDINGS "Review M6M"), the root scale drill and the root fresh-clone gate at `1b54dd1`.
  - On staging (rows 10.20 and 10.29), the combined checkpoint verified and a scratch restore verified all 4,730 files. Steady checkpoints then took about 1.5 minutes, including WAL verification.
  - The owner asked why the new backend would need more than the 2 vCPU host, since the ERPNext app ran staging and the sample site together on it. The site's time zone is `America/New_York` (`docs/investigation/I-migration.md`).
- **Rulings:**
  1. **The media checkpoint design is accepted.** POSIX repositories keep a verified-object index and scrub 64 MiB / 256 objects per checkpoint; S3 reads back every object. Batches are resumable, repairs are atomic, and S3 manifests use a conditional PUT. Restore still verifies every file independently of the index.
  2. **Staging physical backups run at 07:02 UTC** (02:02 EST / 03:02 EDT): a differential Monday to Saturday and a full on Sunday, both with `Persistent=false`. The runbook's 02:02 UTC example is 21:02 EST for this site. The combined checkpoint stays every 5 minutes. The timers are system units running as the deployment user with `Nice=19` and idle I/O priority.
  3. **Sizing — amends D-074 ruling 4 and D-075 ruling 3.** 2 vCPU is sufficient for the expected load. At 2 vCPU, the measured 1× and 10× runs pass on the medians of three, the 10× peak with checkpoints passes, and the differential pair passes with the backup verified inside the window. The ≥ 3 vCPU figure was headroom for 100×-style bursts and is a recommendation, not a requirement. Production can run on the current host; add a vCPU only if `ops-status` or host monitoring shows sustained CPU saturation.
  4. **Off-host target:** the same target as the original app (owner's answer), under a separate `kufang-v2-staging/` prefix. Three scoped keys (writer, reader, retention) are pending from the owner. Conditional PUT is exercised on that endpoint before it is relied on (D-076).
  5. **Media retention** (`KUFANG_MEDIA_RETENTION_SECONDS`) stays unset until the first timer-driven full backup and a reviewed `backup-pitr expire` run.
  6. **Before production:** M6M-09 (a failed checkpoint proof gives no reason) and M6M-10 (the supervised loop's 02:00–04:00 UTC default window) close together with M6S-01 and M6S-05.
- **Approved by:** root under D-046.

## D-078: M7 — operator UI/UX rebuild — owner answers (2026-12-08)
- **Evidence:** the M7 gap research (ledger 11.0c): 137 current temple_inventory UI rules (`UI_UX_DECISIONS.md`, `DESIGN_SYSTEM.md`) classify as 3 present, 49 port, 83 adapt and 2 drop; 16 read-model gaps R01–R16; side-by-side screenshots. The report and screenshots stay outside the public repo in `/home/ruoshui/code/kufang2-data/m7-ui-research/`.
- **Rulings:**
  1. **Scope.** M7 rebuilds the operator UI as one coherent design derived from temple_inventory, adapted to kufang2's model (places and holdings, condition as a field, approvals, corrections, room go-live, intake evidence, saved views, uncertain expiry). It ports what makes sense, not every historical rule. Priorities follow the research: one list page per task, one column registry for every layout, thumbnails and an item detail page, persistent search/filters/chips, totals and grouping, selection with bulk actions, unified editors and pickers, the shell with density, sticky controls and keyboard, export of the visible projection with a job tray, and the dashboard.
  2. **Look.** Keep the original's visual language: jade `#28684e`, the environment badges, its geometry and its four densities (超紧凑/紧凑/均衡/宽松). Refinements are allowed only for coherence (one token set, one table, one toolbar, consistent states) and accessibility (the M6 axe and contrast bar). **Jade only**; tokens are structured so more themes can be added later.
  3. **Navigation.** The original's five destinations: 首页, 库存, 货物流动, 借用, 更多. 作业, 保存的视图 and 收件箱 fold into them; the spec says where each goes.
  4. **Read model.** List pages bind to the M4 `/browse/*` read model (totals, ≤2 group levels, as-of, columns, cursor, exports). The operational endpoints stay for the editors that write. Contract changes go in `contracts/M7.md`, are additive and opt-in, and keep every existing caller working. The four densities become a new preference field; the old two-value field keeps working and maps onto the new scale.
  5. **Out of scope:** a browser UI for bulk intake (R15). Intake evidence is shown on the related room, item and event pages.
  6. **Check-ins.** The owner reviews only when M7 is done. Root freezes the spec and `contracts/M7.md` under D-046, with an independent review.
- **Approved by:** owner (2026-12-08).

## D-079: Gate levels, de-duplication and parallel tests — owner answers (2026-12-08)
- **Evidence:** the M6 fresh-clone gate took 7,292 s (ledger 10.27). Pest ran four times (cold and warm, in dev and production-test, ≈70 min), the contract runner twice (≈36 min), every profile rebuilt with `--no-cache`, and all suites ran serially (Pest ≈2.2 s per test, Playwright with one worker). The cold/warm pairs and the runner parity check are leftovers of the P3 engine comparison.
- **Rulings:**
  1. **Two levels.**
     - **Worker gate:** check (Pint, Larastan, vue-tsc, eslint) plus the tests affected by the slice, about 5–15 minutes. Workers and fix delegates run it.
     - **Milestone gate:** every suite exactly once, from a fresh clone, with the dev, production-test and production profiles running in parallel on separate ports and stack names. Orchestrators run it before reporting; root runs it before merging to `main`.
  2. **No separate release level.** A release runs the milestone gate from a fresh clone at the release commit.
  3. **De-duplicate.** Drop the warm repeats of Pest and builds. Run the contract runner, probes and shared tests once per milestone gate (in the profile closest to production that allows test hooks). Production keeps its build, refusal check and HTTP smoke. A `--no-cache` build happens once per profile, only in the milestone gate.
  4. **Parallelize.** Pest runs in parallel with a separate database per process. Playwright runs with several workers where the data is isolated per worker. Independent steps run concurrently within the host limits.
  5. **No test is dropped.** The suites keep the same test and assertion counts. Any change in count needs a reason in the report.
- **Approved by:** owner (2026-12-08).

## D-080: Use library components before building custom ones — owner directive (2026-12-08)
- **Ruling:** when Nuxt UI 4, or a library already in the dependency tree, has a component for the job, M7 uses it. It is configured and themed through its props, slots, `ui` config and app.config. A custom component is built only when the library one demonstrably can't meet a spec requirement, and then it wraps the library primitive where possible. `docs/ui/DESIGN_SYSTEM.md` names the library component behind each inventory entry and states the specific gap behind every custom build. Reviewers check this. New dependencies need a D-013 license check and a stated reason.
- **Approved by:** owner (2026-12-08).

## D-081: M7 spec freeze path and rulings — root decision under D-046 (2026-12-08)
- **Evidence:** the M7 Phase 0 spec at `integration/m7` `bfa894c` (`docs/ui/UI_UX.md`, `DESIGN_SYSTEM.md`, `M7-slices.md`, `contracts/M7.md`), read by root. An independent review (M7SR, personal account; the author was ws4) is running.
- **Rulings:**
  1. **Freeze in two steps.** The spec at `bfa894c` plus these rulings is provisionally frozen. Phase 1A starts now: shell and navigation, tokens, the density preference (R12) and the route manifest. Phases 1B and 1C wait until root dispositions the M7SR findings as amendments to `contracts/M7.md`.
  2. **No compatibility pages for old browser URLs.** v2 is not in production, so the only existing bookmarks are on staging. The old browser list pages (`/holdings`, `/events`, `/loans`, `/damage`) redirect to their canonical lens, mapping the query parameters that have an equivalent and dropping the rest. There is no page-prop, cursor or query-meaning compatibility for them. Delete the old page components once nothing in the app links to them. The frozen `/api/v1` endpoints stay as they are; only the browser pages change.
  3. **Default columns follow the original.** Each lens's default visible columns and order, per layout, follow the original app's defaults where an equivalent exists. Record them in a registry table in `UI_UX.md` during Phase 1.
  4. **Performance gate.** Accepted as written. Phase 1 runs a one-repeat smoke; Phase 4 runs the full protocol.
- **Approved by:** root under D-046.

## D-082: M7 spec review dispositions — root decision under D-046 (2026-12-08)
- **Evidence:** the independent review M7SR (personal account; spec at `integration/m7` `bfa894c`) recommended freezing with amendments: 2 blockers, 9 high, 6 medium (REVIEW_FINDINGS "Review M7SR"). Where a finding offered a choice, root prefers cutting scope over specifying more machinery. M7 serves a single site with about 560 items and a few operators.
- **Rulings** (each amends `contracts/M7.md` and the UI docs):
  1. **M7SR-01:** R03 covers **active item cover images only**, served through the existing item-media authorization and byte route. There is no evidence-thumbnail projection in M7; event and count attachments stay on their native pages and routes, unchanged. Tests cover a missing derivative row, missing derivative bytes, a revocation between metadata and bytes, and the same digest on visible and hidden items.
  2. **M7SR-02:** export stays **single-root** in M7. `placeIds` with more than one root is a browse-only selector; the export dialog and `POST /exports` refuse it (422 at `/query/placeIds`), and the UI shows the reason and offers a single-root scope.
  3. **M7SR-03:** `query` stays round-trippable with the original cutoff selectors. The resolved instant goes only in top-level `asOf`, with its label in restrictions. Historical links and queued exports pin it deliberately. Test live page two and live selection using the exact echoed query.
  4. **M7SR-04, -11:** **drop `groupKey` and the group explorer.** Groups use per-prefix accumulators in the existing single pass, with global pagination and local collapse. On a `/cursor` rejection the UI clears rows, groups, images and selection, then restarts. Drill-down parity is promised only for unchanged committed history and authority.
  5. **M7SR-05:** the R02 tree, search, ranking and child counts use contiguous readable edges only. R01 stock totals keep the separately authorized physical relation. `active` is the node's own retirement state; inherited state from a hidden ancestor is omitted.
  6. **M7SR-06:**
     - Search fields are limited to `item` (name/code/alias), `lot`, `place`, `barcode` and `serial` (exact), and `record` where the dataset shows document identity. Category and activity are filters only. Member search and the attribution filter (`attributionRole/attributionId`) are deferred.
     - The contract gets a view × grain × field matrix naming the native authorizer and omission rule for each fact. Search, sort, grouping and facets derive only from those authorized facts.
     - Facets lift only their own predicate, keep the whole-record fence and count distinct documents.
  7. **M7SR-07:** the contract gets a per-action table for R09/R13: source keys, target and destination requirements, grant mode, and 404/403/unavailable outcomes. Destination validation stays in the editor. Allocation-only settlement visibility and the count baseline's requested scope and pinned cutoff are preserved. `placeIds,observedAt` join the declared picker shape.
  8. **M7SR-08:** R11 intake evidence covers **room** (opening lineage) and **event** (pinned operation lineage) parents, using the pinned observation and collection revisions and the existing intake scope check. The item page lists the item's events that carry lineage, through the event rule; there is no separate item join. Accepted verify or reference-only evidence with no event is out of M7. The cursor tie-breaker is stable.
  9. **M7SR-09:**
     - A legacy `PUT /preferences/display` updates only its two legacy fields and **keeps** the `displayDensity` override.
     - Effective density = override if set, otherwise the old mapping.
     - A saved view's stored `query.profile:"operator"` is its opt-in. Legacy list/detail/run return stored definitions unchanged, so an operator view shows its own keys to its owner.
  10. **M7SR-10:** the contract adds a precedence table: transport → syntax → visibility → token → action → time. Duplicate JSON members stay `400 BAD_JSON`. Operator requests use strict raw query parsing.
  11. **M7SR-12:** set-based thumbnail batch over the page's authorized (item, place) pairs. The Phase 1 smoke runs the movement and loan scenarios early, including restricted, pending and failed fixtures at page sizes 1/10/50.
  12. **M7SR-13:**
      - Endpoint cells are flattened to scalar text for export.
      - Loan history seeks by event-line coordinates.
      - Reversals and both recovery paths (`custody_recovery` and loan delta) are defined.
  13. **M7SR-14:**
      - **Panels:** the dashboard ships quick actions, kind counts, recent movements, the expiry preview and outstanding loans, plus a top-ten distribution per dimension computed in one authorized stock pass.
      - **Drill-downs:** there is no "other" bucket drill-down. Empty-place rows link to the place detail page.
      - **Predicates:** predicates are stated per panel.
  14. **M7SR-15:**
      - D-081 redirects replace the compatibility adapter in `UI_UX.md` and `M7-slices.md`, with frozen-API regression tests.
      - **Deferred:** mixed-unit quantity sort, the proxy scrollbar and the group explorer.
      - **Export:** the export entry stays wherever it is today (no new desktop-only rule). Phone export remains outside acceptance per D-012.
  15. **M7SR-16:**
      - The inventory adds `UDashboardSidebar`/`UDashboardPanel`, `UCollapsible`, `UFieldGroup`, `UCalendar` (range), `USlideover` and `UChart`, used where they fit. Any new dependency `UChart` pulls in needs a D-013 check.
      - The table is a thin adapter on `UTable`. Phase 1B first proves grouped rows and roving focus on `UTable`, using `body-top`/`expanded`/cell slots, and may build a custom renderer only with recorded evidence of a gap.
  16. **M7SR-17:** acceptance assertions are tightened as listed, with exact outcomes per surface. R14's tray shows only fields in the native job DTO.
- **Approved by:** root under D-046.

## D-083: M7 Phase 1 review deferred while accounts are out of credits — root decision under D-046 (2026-12-08)
- **Evidence:** Phase 1 is integrated at `integration/m7` `bc318ca` (`docs/project/reports/M7-Phase-1.md`).
  - Movement data p50 fell from 1,292 to 127 ms and loans from 369 to 62 ms.
  - Covers add exactly 3 SQL statements.
  - 53 Pest tests (2,900 assertions) and 12 Playwright cases pass.

  codex_ws1, ws2, ws4 and ws5 are out of credits, and the personal account is limited until about 05:41Z. Phase 1 authors include ws4, ws3 and the personal account, so no author-independent account is available.
- **Ruling:** Phase 2 proceeds on ws3 now. The independent Phase 1 review runs on the first refilled account that authored none of Phase 1. If that comes after Phase 2 lands, one review covers both phases, each against its own diff. Its findings are fixed before Phase 3 builds on them. The milestone-level root review is unchanged.
- **Approved by:** root under D-046.

## D-084: Stock aggregate location and batch columns; M7UX1 accepted — root decision under D-046 (2026-12-08)
- **Evidence:**
  - The Phase 1b captures (`kufang2-data/m7-shots/phase1b/`, app `bc7a8d6`) resolve M7UX-01..08 against the original's stock page.
  - The orchestrator asked for a ruling on aggregate location and batch counts (Phase 1 report, "Pending").
- **Rulings:**
  1. **Two new opt-in columns.** Operator stock browse at item-aggregate grain adds `locationCount` and `lotCount`. Both are exact integers.
     - **`locationCount`** counts the distinct readable physical places with a positive holding for that item, inside the row's already-authorized stock relation and cutoff.
     - **`lotCount`** counts the distinct lots with a positive holding in that same relation.
     - When `locationCount` is 1, the cell also carries that place's visible code path. Otherwise the UI shows "N 个库位" and links to the location-grain lens filtered to the item.
     - For untracked items, `lotCount` is null and shows as "—".
     - Hidden holdings never contribute.
     - Both are display columns in the registry and export as integers, with the single code path as text.
     - Tests cover a hidden second place (count 1, no hidden path) and a cutoff before a transfer.
  2. **M7UX1 accepted.** The live-cutoff and positive-stock chips stay as fixed, explanatory page restrictions. The account button shows the signed-in account's display name, not "账户".
  3. **Phase 2 UI may proceed** on the corrected shared components.
- **Approved by:** root under D-046.

## D-085: M7UX2 fixes before Phase 3; review deferral extended — root decision under D-046 (2026-12-09)
- **Evidence:**
  - Root visual review M7UX2 of the Phase 2 captures (`0cdc639`) found layout regressions in the shared layer: fixed-width container, overflowing tables, date format, header alignment, breadcrumb, i18n and inconsistent toolbars (REVIEW_FINDINGS, "Review M7UX2").
  - The accounts that authored none of M7 (ws1, ws2) are still out of credits.
- **Rulings:**
  1. **Shared-layer fixes first.** M7UX-09..17 are fixed in the shared layer before Phase 3 builds on it. The orchestrator recaptures the affected pages to `m7-shots/phase2b/` and then starts Phase 3 without waiting on root. Root checks the recaptures asynchronously, and anything still open is fixed in Phase 3.
  2. **Primary create actions in Phase 3.** M7UX-18, the primary create split buttons and phone FAB on movements and loans, ships with the Phase 3 editors.
  3. **Account button keeps the login.** It shows the signed-in login, because the account schema has no display-name field; this amends D-084.2. Adding a display-name field is not M7 scope.
  4. **Independent review deferral extended (amends D-083).** It becomes one cumulative review of Phases 1–3, each against its own diff, run on an account that authored none of M7 once one refills. It is run and its findings are fixed before Phase 4's milestone gate. If no such account refills, root asks the owner before closing M7.
- **Approved by:** root under D-046.

## D-086: R09 arrival selection limit; Phase 3 accepted into Phase 4 — root decision under D-046 (2026-12-09)
- **Evidence:**
  - Phase 3 report (`integration/m7` `9acf2b8`). The R09 eligibility read can return up to 200 repair or disposal arrivals, while the frozen exact-arrival native starter accepts up to 100.
  - M7UX2 recheck in REVIEW_FINDINGS.
- **Rulings:**
  1. **Both frozen limits stay.** The selection dialog asks the operator to narrow a selection over 100 arrivals before the exact editor opens. Eligibility still lists up to 200, so the operator sees the full set before narrowing. Native write validation is unchanged. No contract amendment.
  2. **Phase 4 may start.**
     - Before the polish work, it captures the Phase 3 surfaces (dashboard, item, lot, place and loan details, each editor with its picker open, admin lists, and the movement and loan create actions, M7UX-18) at both viewports to `m7-shots/phase3/` for root review.
     - The three M7UX2 recheck nits go into the Phase 4 polish.
  3. **The D-085.4 review needs an account that wrote no M7 code.** ws3, ws4, ws5 and personal have all authored M7 code. The owner is asked to refill ws1 or ws2. Phase 4 polish and the matrix may run meanwhile. The fresh-clone milestone gate runs only after that review's findings are fixed.
- **Approved by:** root under D-046.

## D-087 — Ready exports that can't be reauthorized fail closed (2026-12-10, root)
**Context.** The M7IR/M7IR2 fixes retain the actual match dependencies of an export: ancestor places for code-path `q` matches, catalog read for item barcodes, and lot/unit targets for lot/unit barcodes. Older ready exports, both M7 marked ones and unmarked M4 `locations` exports with a text search, lack those facts, so download can't recheck them.
**Decision.** Those artifacts are hidden from the tray and return the opaque 404 until regenerated from their original query. Fresh exports retain the dependencies and recheck them at download. This applies the existing M4 rule (authorization is rechecked at download) and changes no frozen contract.
**Why acceptable.** kufang2 hasn't cut over to production (PROJECT_STATE: pre-cutover items open), so no real user artifacts are affected. Serving an artifact whose authorization can't be rechecked would be a leak.

## D-088 — Checkout activity attribution: native reads keep it, operator reads guard it (2026-12-10, root)
**Context.** The M7IR rounds asked whether a checkout's activity caption may reach a settler after the activity's scope moves away. Two frozen rules apply. M2 PEO-02: "the same activity associated at checkout remains visible through authorized settlement and loan reads" (event attribution rows carry label snapshots). M3: LoanDetail keeps the native `GET /loans/{E}` DTO, and the event record shows attribution (AUD-04). The M7 contract (R04, the movement and loan rows of the fact table) separately guards activity facts in **operator** reads with `ReportAccess::activity`: browse, search, grouping, filters, picker matching, dashboard and exports.
**Decision.** Native reads and native pages keep the attributed activity snapshot: the allocation endpoint, the event record, print, and the LoanDetail and LoanSettlement page DTOs. Operator-profile reads apply current activity visibility, so the M7IR-03 picker-search guard stays. M7IR-S03 and S04 are therefore not leaks. M7IR-S10 restores the native DTO on LoanDetail and LoanSettlement.
**Why.** It follows both frozen contracts as written. Hiding the caption on one native page while the event page shows it would protect nothing.

## D-089 — Post-M7 backlog: review loop bound, framework update and the pre-M4 set (2026-12-10, root)
**Loop bound.** The post-M7 backlog (M7IR-S02, S05, S08) had three review rounds: M7IR4 (8 findings), M7BL (5) and M7BL2 (1 regression plus the M7BL-02 gap). A final recheck limited to M7BL2-01 and the M7BL-02 gap found nothing and called the branch ready to merge. Further minor findings on export reauthorization go to the backlog instead of another round, as in D-062, D-068 and D-071. Authorization, data-integrity and contract findings still block.
**Framework update.** The root gate at f4be538 failed only its dependency audit: six advisories published 2026-12-09 affect laravel/framework < 13.46.0. Root updated the lock to 13.46.0 (0474e60, no other package changes). Two gate runs at 0474e60 then failed on different timing-only cases while the 16 GB host was paging, and a same-conditions control at f4be538 ran normally. An isolated measurement found no worker or request slowdown on 13.46.0 (`reports/M7-Framework-Latency.md`), and the gate at 1999a0d passed at normal speed. No app change was needed.
**Pre-M4 set removed.** On 2026-12-10 the owner approved deleting root's local copy of the matched pre-M4 recovery set and the M5 rehearsal data to free disk. The D-070 path back to M3 after M4 writes is therefore gone. Staging has carried M4 and M6 writes since 2026-12-07, so rollback below the current release uses the matched pre-M6 set only.
- **Approved by:** root under D-046; the deletion by the owner.

## D-090 — Staging backup WAL rate, retention and the checkpoint proof (2026-12-10, root)
**Context.** On staging, checkpoints failed about 2.5 days after each full backup because the WAL proof reread every segment since the full (RN-STG-06). The repository grew about 950 MB a day with no expiry, against about 6 GB of free disk on the shared staging host (RN-STG-07). The owner ruled out paid upgrades and an off-host copy, and chose two weeks of history.
**Decision.**
1. `KUFANG_BACKUP_ARCHIVE_TIMEOUT` is a per-installation setting: integer seconds from 60 to 300, default 60. This amends M6 §A's 60-second low-traffic switch bound, which was root's recommendation. The owner's requirement is RPO ≤ 15 min (Q19). Staging uses 300 s. The 5-minute checkpoint still forces a switch, so RPO stays about 5 minutes while checkpoints succeed.
2. Full retention is `retentionFullDays` (default 35; staging 14). It must match across the writer, retention and reader files. A weekly expiry follows the Sunday full.
3. The checkpoint proof is bounded. It lists every segment from the latest valid full or differential base to the end, checking presence and size and fingerprinting the list. It fully reads back only the previous verified endpoint and new segments. Restore pins the same base and checks the chain before replay.
4. Accepted residual: the cached endpoint `wal-proof.json` is bound to a registered manifest digest but not checked against that manifest's contents. Tampering needs write access to the DB side's private status volume.
5. Addendum 2026-12-11 (RN-STG-08): the bounded proof waits for PostgreSQL to archive each segment before readback, within the same 240-second deadline. It follows `XLogArchiveIsBusy()`: `.done`, `.ready`, `.done` again, then the local WAL file. Markerless local WAL counts once the repository returns the exact segment size. Archiver retries are tolerated; `pg_stat_archiver` samples are advisory, capped at 5 seconds, and none start in the last 10 seconds. `capture()` strips the 40-byte long page header when `pg_switch_wal()` returns just past a segment boundary.
- **Approved by:** root under D-046. The owner chose no extra cost, no off-host copy and two weeks of retention on 2026-12-10.

## D-091 — Recovery roots as presence spans (2026-12-11, root)
**Context.** RN-STG-09: every verified checkpoint copied its full media root set (about 4,730 rows) into `kufang.m6_recovery_root`, deleted only at expiry. On staging that reached 2.5 million rows (about 660 MB), and its index inserts made about 94% of WAL (about 1.7 GB a day). The rows serve only as the union of media digests that cleanup must keep.
**Decision.**
1. Migration 000018 replaces the table with `m6_recovery_root_span (digest, from_cutoff, until_cutoff)`. Publication opens a span when a digest appears and closes it when a later publication lacks it. Expiry drops spans ending before the oldest surviving point. The reclaim guard and expiry read the spans.
2. Protection may err toward keeping a file longer (backfill bridges gaps; spans stay open after the newest point expires), never toward early deletion.
3. The migration takes the recovery admission lock and locks both tables before the backfill.
4. Image rollback across 000018 needs the matched pre-upgrade set (image, database, media).
5. Until the fix is live on staging, the checkpoint timer runs every 10 minutes; afterwards it returns to 5 minutes.
- **Approved by:** the owner approved the design and a temporary slower checkpoint on 2026-12-11; root chose 10 minutes over 15 to stay inside the 900-second staleness alerts.

## D-092 — M8 owner feedback round 1: scope and process (2026-12-12, owner and root)
**Context.** The owner's first review of the M7 app (2026-12-12) asked for 11 changes. Root confirmed each one in the code, Chrome and staging:
- the browse lightbox has no overlay layer, so the sticky toolbar (`--layer-chrome`) shows above it;
- display settings sit at the bottom of `/operations`, and text size has 2 steps where the original app had 5;
- there is no warehouse management page;
- the dashboard distribution is cut to 10 buckets without saying so (`OperatorDashboard.php` `array_slice($rows, 0, 10)`), and the empty places list too;
- the ERPNext root category came over as a real category (staging: 1 root "All Item Groups", 14 children, 24 categories, depth 3, no item filed on the root);
- drill-down links pin the page's sampled cutoff (D-093);
- browse covers open a cover-only modal with no paging;
- "凭证" is used about 50 times (D-094);
- the PWA is installable (Chrome `Page.getInstallabilityErrors` is empty on staging; service worker active), but unlike the original app there is no in-app install entry.

**Decision.** M8 carries these items under D-093..D-097.
1. Every modal, slideover and drawer renders on `--layer-overlay`, set once in the app's Nuxt UI config and not per component, with a test that every overlay covers the sticky toolbars.
2. One shared item image viewer opens from every cover (browse cards, table and list rows, the item page, the dashboard). It pages through all of the item's images the viewer may see, under the same permissions as the media, by arrow buttons, swipe and keyboard.
3. Dashboard distribution and empty-place panels show "前 10 个 · 共 N 个" and a 查看全部 link to the full list.
4. **Process (owner, 2026-12-12):**
   - the orchestrator's gate comes first, then an independent review;
   - if the review finds Blocker or Major items, the work goes back for a redo and a re-review before root spends a gate on it;
   - only then does root read the diff, run its fresh-clone gate and check the UI in a browser, and merge.
5. **Mockups before build:** the owner reviews Phase 0 mockups of the category system (D-095), the 库房 hub (D-096) and the default date range placement (D-097) before those slices are built.
- **Approved by:** the owner (items, process, mockups); root for items 1–3.

## D-093 — Live pages link live; only a chosen cutoff carries over (2026-12-12, owner)
**Context.** M4 §dashboard says to "carry the actual cutoff and period into each drill-down so its totals can be compared", and M7 (`contracts/M7.md` R-activity detail, M7SR-03) pins the sampled instant into historical links. Dashboard drill-downs, the item page's 查看库存 link and its stock sections (`OperatorResourceEndpoints` `stock.asOf`, `OperatorItem.vue` `stockScope`) and activity detail links therefore carry the moment the page loaded. Opened later, or revisited, they show the past without the user having chosen a time.
**Decision.**
- A link built from a **live** read (no `asOf`/`asOfDay` in the request) carries no cutoff, so its target reads live.
- A link built from a **historical** read (the user supplied `asOf` or `asOfDay`) keeps the cutoff as absolute `asOf`, as M7SR-03 says.
- Period bounds (`from`/`through`) still carry over, since the user chose them, or they are the page's visible default period.
- Exports, saved report manifests and print still record the instant they were made. Page-two echo of the original query is unchanged.
- This amends M4 §dashboard ("carry the actual cutoff") and the M7 activity-detail and item rules for live reads. `contracts/M8.md` states the amended rule, with allowed and denied tests for the dashboard, item detail, activity detail and the stock-family location links.
- **Accepted consequence:** a drill-down's totals can differ from the card the user clicked if a movement posts in between.
- **Approved by:** the owner ("if the user didn't specifically select a time, it should stay on the current time").

## D-094 — "单据" replaces "凭证" in the UI (2026-12-12, owner)
**Decision.** User-facing text says 单据 for a generic posted or draft record, or names the specific document (入库单, 出库单, 调拨单, 借出单 or 借用单, 归还结算单, 盘点单, 损坏登记单, 更正单 and so on). Examples: 原始凭证 → 原始单据, 凭证附件 → 单据附件, 打印凭证 → 打印单据. Phase 0 delivers the full glossary (every current string, its replacement, and one name per document kind used consistently in titles, print headers, links and labels). Root freezes the glossary. Only labels change: API field names, error codes, routes and stored data stay as they are. Print templates change their visible titles only.
- **Approved by:** the owner (option a).

## D-095 — Categories: no synthetic root, one picker everywhere (2026-12-12, owner and root)
**Decision.**
1. Categories form a forest. The ERPNext root "All Item Groups" is not a category. A migration promotes its children to top level and removes it. If it still has items at migration time, they become uncategorized (`category_id` null); staging has none. The migration identifies the root by the ERPNext fixed name on a parentless category and does nothing when there is none.
2. **未分类** (no category) is a first-class choice in filters and pickers.
3. **One shared category picker** serves the stock filters and category rail, dashboard 按类别, item create and edit, admin catalog, saved views and any other category control:
   - searchable tree with full-path labels (e.g. 服装 › 海青);
   - selecting a parent includes its descendants, and the UI says so;
   - the same chips and the same wording everywhere.
4. **Importer:** `tools/uploads-v2` maps the ERPNext root to "no parent" and "no category", so later uploads batches can't recreate it. Uploads reconciliation and replay stay exact (the snapshot comparison treats the root as absent on both sides).
5. **Owner review:** Phase 0 delivers the UI design and mockups. The owner reviews them before the build.
- **Approved by:** the owner (redesign; mockups first); root (data rules).

## D-096 — 库房 hub: rooms and place structure in one place (2026-12-12, owner and root)
**Decision.** A new 库房 page under the 库存 destination is the single place to see and manage places. The owner meant both of these:
- **Operations view (every operator, by readable scope):** every place grouped along the place tree (building → room → position), with:
  - its status (调试中 or 已启用);
  - item count and stock totals;
  - quick actions: 查看库存, 盘点, 启用 (go-live, by capability; moved off `/operations`).
- **Structure management (by admin capability):** create, rename, move and archive buildings, rooms and positions, with the existing M2 place rules and guards. The editor comes into the hub, and `/admin/places` either redirects to it or is reached from it (Phase 0 proposes which).

The existing 库位 stock-by-location browse stays. Phase 0 shows how the two relate in the navigation. The owner didn't pick a navigation placement; root chose the 库存 destination, and the owner can change it at the mockup review.
- **Approved by:** the owner (both scopes); root (placement, pending mockups).

## D-097 — 设置 page: text size, density, default date range, install (2026-12-12, owner and root)
**Decision.**
1. A 设置 page (更多 → 设置; `/settings`) replaces the display form on `/operations`. `/operations#display-preferences` links go to `/settings`.
2. **文字大小:** 100 / 125 / 150 / 175 / 200%, as in the original app, with a live sample. A migration maps stored `normal` → 100 and `large` → 125. The frozen native `PUT /preferences/display` keeps accepting `normal|large` and maps them; the operator endpoint takes the new scale (`contracts/M8.md`).
3. **列表间距:** unchanged (four stops).
4. **默认日期范围:** it returns. The owner said its placement needs more thought, so Phase 0 proposes where it is set and what it applies to (which date-filtered lists, the dashboard, explicit-versus-default display). The owner decides at the mockup review.
5. **安装应用:** an entry with per-browser guidance, adapted from the original app's `installGuidance.ts` and its `beforeinstallprompt` button. It shows an installed state in standalone display mode; the owner's Edge on Windows 10 already has the app installed, so no prompt appears there.
6. **No theme choice** (owner).
- **Approved by:** the owner (items 2, 4, 6); root (the rest).

## D-098 — Staging data is disposable (2026-12-12, owner)
**Decision.** The staging/sample site is for experiments only. Its data is ephemeral and need not be preserved across releases.
- When a change alters the app's structure, regenerate staging data to fit it (reset, then reseed through the uploads v2 path from the register). Don't add compatibility code, data exceptions or alias rows to keep old staging records working.
- Matched rollback sets (image, database, media) are no longer required before a staging release. Root may still take a database dump when convenient. Rollback means redeploying the previous image and reseeding.
- This applies to staging only. Production cutover and production data keep every existing rule (D-005, D-055).
- **Approved by:** the owner ("all data there is ephemeral ... regenerate to fit new app structure when needed"; prefer clean structure over embedded exceptions).

## D-099 — M8 Phase 0 freeze rulings (2026-12-12, owner and root)
Freezes `contracts/M8.md` at dea222c with these amendments:
1. **Categories (M8-03, CONTRACT ISSUE M8-01):** no category data migration, no `m8_erpnext_category_root` marker, no intake replay exception and no special case for the label "All Item Groups" in the native catalog. Normalization lives only in `tools/uploads-v2`: the planner and snapshot treat the ERPNext root as absent, so children have no parent and items filed on it have no category. Staging is reseeded under D-098. Tests prove a fresh uploads-v2 run on an empty database creates no root and reconciles exactly. Replay of pre-M8 saved envelopes is no longer required.
2. **Text size (M8-02, CONTRACT ISSUE M8-02):** one stored value, a smallint percent `100|125|150|175|200`. The migration converts the old column in place (`normal` → 100, `large` → 125) instead of keeping two projections. The frozen native `GET/PUT /preferences/display` maps at the boundary (`normal` ↔ 100, `large` ↔ 125, read 150–200 → `large`), so runner parity holds. No replay exception for old operator keys: an old enum payload gets 422 at `/textSize`.
3. **Saved views and exports (CONTRACT ISSUE M8-03):** staging has none referring to the root (checked 2026-12-12). No repair and no alias.
4. **Default date range: option A, made customizable (owner).**
   - One setting in 设置 covers the A set: the dashboard's movement panels, 货物流动, 借用, 盘点记录 and 活动.
   - It offers the original app's full preset list (`frontend/src/lib/browseQuery.ts` `periodLabels`): 全部时间, 今日, 本周, 本月, 本季度, 上季度, 本年, 去年, 第1–4季度, 近7/30/90/365天. It also offers 自定义: either 近 N 天 with N chosen by the user (relative, moves with time), or fixed start and end dates (labelled as not moving with time).
   - Page date filters offer the same presets and custom range.
   - The stored value is a typed object, not a free string. `contracts/M8.md` M8-02 amends its DTO accordingly.
5. **Category picker fixes (root):**
   - ticking a parent shows its descendants as included (ticked and dimmed, not separately toggleable) and says so;
   - the admin catalog gets a complete category management design (create, rename, move through the same picker in single mode with 顶级, archive, item count per category).

   The owner sees it at integration review; no second mockup round.
6. **库房 (D-096) confirmed** as mocked, with the 库位 tab kept. The structure editor must never create hidden storage leaves: rooms and shelves hold stock directly and can contain shelves (`PlaceMaintenance::validateTree`). Each row shows a room's own stock separately from its subtree total.
7. **Rollback sets:** none are needed for the staging release (D-098). Root reseeds staging after the release.
- **Approved by:** the owner (items 1, 4, 6, and the clean-structure principle); root (the rest).

## D-100 — DR1 domain research: owner rulings on sets, relationships and location records (2026-12-12, owner and root)
**Context.** Research milestone DR1 (`docs/investigation/dr1/`, brief `briefs/DR1-orchestrator.md`) investigated tracking modes, 空间档案 location records, dynamic equipment sets, item relationships and 纳入管理/退出管理 against v2, other inventory software and the real Capture data. It ran beside M8 under a second root. Independent review DR1R and recheck DR1R2 passed after fixes; root re-verified the dataset validator with its own mutation controls. Row-level data stays private in kufang-uploads `domain-research-dr1/`.
**Decision.** The owner's rulings DR1-OR-01..10 (`docs/investigation/dr1/11-decision-log.md`) are adopted:
1. **Location records (空间档案)** come first, inside the M8 库房 hub. Operators with the room's grant draft them, and a manager with access confirms and publishes. A location record needs no Item, code, quantity or stock event.
2. **No tracking states for untracked property.** 不统计 and 待盘点 are both stored as plain location records. "Will be counted later" is free text, since the owner uses 待盘点 only as a temporary marker.
3. **Tracking choices:** Stock, Batch and Asset stay the managed choices on the existing trace rules; Reference is a location record, not a fourth trace mode.
4. **Supply compatibility** links a printer (equipment) model to the supply code it accepts. Every stocked supply whose label carries that code is listed as a supply for it, OEM or third-party (e.g. TN-450). A manufacturer source backs printer → code. Every link passes the local review in kufang-uploads before import.
5. **Accessories** such as cables and power strips are managed stock Items (quantity-tracked unless serial-tracked), not free-text set lines.
6. **Equipment sets:** pilot a versioned set checklist with explicit add/remove/disband history, starting with one real desktop set. Checklist lines reference Items with a quantity and do not reserve stock. Sets may overlap. A manager may close a set during a loan, with a reason; the loan settles on its original lines. Assemblies staff count and lend whole stay one Item (D-011).
7. **Dedicated pairings** (e.g. a statue and its base, a counter and its bracket) are linked independently of storage and sets.
8. **Deferred:** stock reservation for sets, 纳入管理/退出管理 postings (after a single-cable trial; DR1-17 correction rules need a contract decision first), and one-step set lending or transfer.
9. **No production note changes** now; the offline note rehearsal stays on hold.
- **Approved by:** the owner (rulings on the owner brief, 2026-12-12); root (packaging). The next build milestone is planned after M8 and needs owner approval before work starts.
