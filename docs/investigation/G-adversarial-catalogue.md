# G · Adversarial test catalogue for the inventory engine

**Verified.** G-ADV precedes the prototype contract. P3 will bind and run the cases against the prototypes. This catalogue records source inspection and registry verification. The proposed scenarios have no runtime results. [Project state, lines 5–22](../project/PROJECT_STATE.md#current-milestone), [G-ADV brief](briefs/G-adversarial-catalogue.md), [investigation plan, lines 15–19](PLAN.md#phases).

**Verified.** The legacy audit records signed transfer legs, lock-protected source checks, replay at confirmation, queued permission rechecks and cancellation guards. The root findings show that some legacy reconciliation rows carry absolute balances and that lot allocations and running balances can use different precision. Legacy test references are relative to the `temple_inventory` checkout at `65efa5e`. [Existing audit, lines 26–45](A-existing-audit.md#stock-write-execution), [RN-01](ROOT-NOTES.md#rn-01-erpnext-reconciliation-rows-are-not-deltas-2026-12-04), [RN-02](ROOT-NOTES.md#rn-02-batch-allocations-vs-bins-disagree-in-dev-resolved-2026-12-04).

**Assumption.** Fixture data is synthetic. `A`, `B` and `C` denote physical storage leaves unless stated otherwise. Distinct temple scopes are granted in the authorization fixtures independently of who owns the goods. Quantities are in the item's stock unit unless specified. Balances below are usable physical stock unless a custody, condition or historical balance is named. An accepted replay may return the original authorized result or an intermediate pending status followed by that result. [Domain critique, lines 30–36](B-domain-critique.md#separations-to-keep-and-framework-seams-to-remove), [D-004 and D-009](../project/DECISIONS.md).

**Recommendation.** Apply each case through the normal posting or read entry point. At the first read after a committed posting, compare durable events, the stock projection, any applicable loan/serial views and the public operation status. For every rejection check that committed business state is identical to the state immediately before the rejected action, allowing a recorded denial or failed attempt. Each heading gives the primary test level used for the counts. The questionnaire-linked branches use the stated fixture policies until the owner decides. [Investigation plan, lines 17–18](PLAN.md#phases), [owner questionnaire, lines 3–5](OWNER-QUESTIONNAIRE.md).

## Candidate invariants

| ID | Candidate rule | Evidence |
| --- | --- | --- |
| INV-01 | **Recommendation.** For each canonical holding key `(item, position, lot-or-none, serial-or-none, approved ownership dimension if tracked)`, current balance equals the sum of committed signed deltas, including openings and compensations, starting from zero. Physical on-hand and usable stock sum only the positions and conditions in their respective scopes. Summing a serialized position includes its unit once. Rebuilding from the same events reproduces all balances. | [RN-01](ROOT-NOTES.md#rn-01-erpnext-reconciliation-rows-are-not-deltas-2026-12-04), [C, lines 43–49](C-domain-research.md#movement-availability-and-identity), [REQ-REP-02–03, lines 88–89](B-requirements.md#reports-export-and-imports). |
| INV-02 | **Recommendation.** Every committed physical holding and every affected prefix in effective order is nonnegative unless an approved, explicit exception covers that exact position and operation. Each command checks its combined demand against the exact source holdings, including lot/serial identity, so splitting an issue into rows never increases available stock. | [C, lines 70, 77](C-domain-research.md#invariants-and-edge-cases-for-p2), [existing audit, lines 30, 43–44](A-existing-audit.md#stock-write-execution). |
| INV-03 | **Recommendation.** Each active serial identifies one unit of one item and has exactly one effective position, including off-site or other custody when applicable. It belongs to at most one outstanding loan allocation. A disposed or lost serial has an auditable terminal state and zero active positions until a permitted recovery, if offered. A serial observation cannot create a second position or silently move the original one. | [REQ-SER-01–02, lines 66–67](B-requirements.md#physical-counting-opening-and-tracking), [C, lines 47, 79](C-domain-research.md#invariants-and-edge-cases-for-p2). |
| INV-04 | **Recommendation.** A posted command becomes visible atomically, with matching quantity effects, custody/loan changes and committed outcome. Each internal transfer stage has paired equal and opposite effects for the same units and identities. Every line of the approved command takes effect together, or all effects roll back. A combined report cannot observe a half transfer or a partially posted receipt. | [C, lines 43–45](C-domain-research.md#movement-availability-and-identity), [REQ-TRF-01, line 30](B-requirements.md#receipts-issues-transfers-and-special-handling). |
| INV-05 | **Recommendation.** A commit must be consistent with the eligibility of every affected endpoint in its serialization order. A disabled or non-storable destination cannot accept an ordinary transfer. Item identity and ownership are preserved unless an authorized operation explicitly changes ownership. A transit stage, if offered, holds each dispatched unit exactly once until acknowledged. | [REQ-LOC-02, REQ-LOC-04, lines 17, 19](B-requirements.md#catalog-stock-units-and-places), [C, lines 44–45, 61](C-domain-research.md#movement-availability-and-identity). |
| INV-06 | **Recommendation.** Within the declared scope and retention window of a request key, identical normalized commands produce at most one durable result and one business effect. Reusing a key for different business input is rejected. A committed result and its effect survive or roll back together. Returning an existing result requires current authorization to see it. | [Existing audit, lines 28–29, 38](A-existing-audit.md#stock-write-execution), [REQ-AUD-01 and REQ-AUD-03, lines 114–116](B-requirements.md#access-notifications-drafts-phone-use-and-history). |
| INV-07 | **Recommendation.** The effects, quantities, time and authenticated authorship of a posted original are immutable. A correction appends an authorized compensating effect with reason, actor and original reference. The same quantity cannot be compensated twice. A correction cannot orphan a dependent loan settlement, duplicate a serial or violate a quantity prefix. | [C, lines 68, 85](C-domain-research.md#invariants-and-edge-cases-for-p2), [existing audit, line 42](A-existing-audit.md#cancellation-backdating-and-negative-stock). |
| INV-08 | **Recommendation.** A count preserves the observation, covered positions, observation time and reviewed baseline independently of any stock effect. A confirmed adjustment covers only reviewed differences and its signed delta equals observation minus the validated effective baseline. A stale basis requires explicit review or exclusion under the chosen count policy. Matching reviewed stock produces no quantity effect. | [REQ-CNT-01–03, lines 55–57](B-requirements.md#physical-counting-opening-and-tracking), [RN-01](ROOT-NOTES.md#rn-01-erpnext-reconciliation-rows-are-not-deltas-2026-12-04). |
| INV-09 | **Recommendation.** A blank or out-of-scope row causes zero adjustment and confers no evidence that stock was present or absent. An explicit zero within scope is an observation and can remove the reviewed baseline. For serials the observation is a set, so equal counts can still differ in identity. | [Domain critique, line 36](B-domain-critique.md#separations-to-keep-and-framework-seams-to-remove), [C, lines 79, 82](C-domain-research.md#invariants-and-edge-cases-for-p2). |
| INV-10 | **Recommendation.** Effective time governs business history with a deterministic tie-breaker. Server-recorded time and any recorded-order tie-breaker preserve when events became known. Replaying the same events reproduces each effective prefix. If historical knowledge is reconstructed, a recorded cutoff excludes later-recorded events even when their effective time is earlier. | [C, line 69](C-domain-research.md#counts-corrections-and-governance), [existing audit, line 43](A-existing-audit.md#cancellation-backdating-and-negative-stock). |
| INV-11 | **Recommendation.** The authorized backdating window and latest confirmed count boundary are checked for every affected location at the time of posting. Candidate default rejects an effective order before the latest applicable confirmed count. A policy permitting that entry must preserve the count observation and atomically compensate any changed count effect or reject for review. | [C, lines 69, 83](C-domain-research.md#invariants-and-edge-cases-for-p2), [Q9 and Q26, lines 16, 19](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen). |
| INV-12 | **Recommendation.** Quantities obey the declared scale and whole-unit rules for both entered and stock units. An approved precision rule produces one canonical stock quantity before ledger, lot and balance effects are calculated. Historical lines retain the posted conversion factor and quantity through catalog edits and correction. | [RN-02](ROOT-NOTES.md#rn-02-batch-allocations-vs-bins-disagree-in-dev-resolved-2026-12-04), [REQ-CAT-04, line 14](B-requirements.md#catalog-stock-units-and-places). |
| INV-13 | **Recommendation.** Outstanding per original loan line and tracked allocation equals quantity lent minus effective returned, damaged and lost quantities. This remainder is nonnegative, and each settled unit has one outcome. Returned units enter available stock if fit, damaged units enter an unavailable position and lost units leave active stock. Corrections must preserve exact provenance. | [REQ-LOAN-02, line 43](B-requirements.md#lending-and-accountability), [domain critique, lines 44–46](B-domain-critique.md#costume-loan-damaged-return-and-repair). |
| INV-14 | **Recommendation.** Each lot belongs to its item and remains identifiable through each movement and correction. Eligibility for expired lots is evaluated for the explicit operation purpose and effective date in the applicable business timezone, using the approved cutoff and confirmation rules. Available aggregate stock cannot substitute for an ineligible or insufficient selected lot. | [REQ-BAT-01–04, lines 62–65](B-requirements.md#physical-counting-opening-and-tracking), [C, lines 46, 81](C-domain-research.md#invariants-and-edge-cases-for-p2). |
| INV-15 | **Recommendation.** Every server read, write, rendered view, job and delivery enforces current authorization for the actor, action, referenced records, locations and file associations. Aggregates and response metadata use the same scope. Queued work authorization and new deliveries are checked after a relevant permission change has committed. | [REQ-ACL-01–02, lines 103–104](B-requirements.md#access-notifications-drafts-phone-use-and-history), [REQ-REP-05, line 91](B-requirements.md#reports-export-and-imports), [existing audit, line 37](A-existing-audit.md#count-opening-and-queued-actions). |
| INV-16 | **Recommendation.** A ready attachment has complete bytes matching its recorded digest and a valid, authorized parent association. A recoverably pending file is explicitly pending and cannot be downloaded as ready. Recovery publishes each intended association at most once. An operation that requires a ready file cannot report completed while that evidence is unavailable. | [REQ-MED-01–02, lines 79–80](B-requirements.md#scanning-printing-images-and-attachments), [H, lines 35–42, 54](H-infrastructure.md#uploads-and-images). |
| INV-17 | **Recommendation.** A reviewed import version binds the source identity, approved content, mapping and relevant current-state preconditions. Replaying that version produces zero additional stock, catalog or attachment effects even with a fresh transport key. Changed content under the same reviewed version or changed live prerequisites require a newly approved plan. | [REQ-IMP-01–03, lines 94–96](B-requirements.md#reports-export-and-imports), [REQ-INTK-05, line 140](B-requirements.md#operational-intake-requirements). |
| INV-18 | **Recommendation.** At a declared recoverable watermark, restore recovers all committed effects and their request/import outcomes through that point plus every required file. Replaying surviving commands preserves those effects exactly once. Recovery identifies the post-watermark gap for reconciliation. | [H, lines 44–56](H-infrastructure.md#backups-recovery-and-monitoring). |
| INV-19 | **Recommendation.** A commissioning opening is authorized only for eligible positions and phases, with a current reviewed basis. Ordinary opening/replacement cannot erase subsequent posted history. A transition away from commissioning serializes with replacement and keeps the approved opening provenance. | [REQ-OPN-01–03, lines 59–61](B-requirements.md#physical-counting-opening-and-tracking), [REQ-INTK-06, line 141](B-requirements.md#operational-intake-requirements), [Q7 and Q27, lines 14, 20](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen). |
| INV-20 | **Recommendation.** Concurrent outcomes touching a shared constraint correspond to a legal serial order that respects completed-before-started operations. A losing attempt leaves no partial effects. In the harness, each invocation reaches a terminal response or a documented retryable outcome within the test deadline. | [D-009, lines 40–42](../project/DECISIONS.md#d-009-size-for-more-than-one-person-2026-12-04), [PostgreSQL 18 transaction isolation](https://www.postgresql.org/docs/18/transaction-iso.html), [PostgreSQL 18 serialization failure handling](https://www.postgresql.org/docs/18/mvcc-serialization-failure-handling.html). |

## Scenarios

### ADV-01 — Simultaneous double-submit · HTTP

**Recommendation.**

- **Setup** — A starts at 0. Two sessions for the same authorized actor hold the same confirmed receipt input `+4` and key `K`.
- **Schedule** — Pause S1 before the key and effect become durable. Start S2 with the same key and payload. Release S1, collect both outcomes and retry once more after both complete. Then change the quantity to `5` under `K`, and submit `+5` under a fresh key.
- **Expect** — The original and identical retries resolve to one receipt, A=`4`. Changed input under `K` is rejected. The fresh-key receipt is allowed, A=`9`.
- **Why it breaks** — A preflight lookup alone permits two writers, and key-only replay can acknowledge a changed request as though it posted. **Covers** INV-01, INV-04, INV-06, INV-20. [Existing audit, lines 28–29](A-existing-audit.md#movement-posting), `temple_inventory/tests/test_native_documents.py:359`.

### ADV-02 — Timeout with unknown commit outcome · Recovery

**Recommendation.**

- **Setup** — A=`6`. S1 issues `2` with key `K`. A test transport can suppress the response.
- **Schedule** — Run twice from clean fixtures. In one run, discard the response after the server commits but before S1 receives acknowledgment. In the other, interrupt the writer before commit and verify rollback from a separate session. Retry `K` from S2, then retry again after another reconnect.
- **Expect** — Before retry A=`4` in the commit run and `6` in the rollback run. Both finish at A=`4` with one issue and one durable result linked to it. The second retry has zero effect.
- **Why it breaks** — Response receipt is an unreliable commit signal, and a success marker committed separately can survive a rolled-back issue. **Covers** INV-01, INV-04, INV-06. [REQ-AUD-03, line 116](B-requirements.md#access-notifications-drafts-phone-use-and-history), `temple_inventory/tests/test_adversarial.py:204`.

### ADV-03 — Two issues drain the same stock · Concurrency

**Recommendation.**

- **Setup** — A has `5` of lot L and `10` of lot M for the same item. S1 requests `4` of L on two `2`-unit lines. S2 requests `4` of L. No negative-stock exception applies.
- **Schedule** — Pause S1 before commit after acquiring its write guard or validating its transactional basis. Start S2, observe database block or optimistic overlap, release S1 and let both settle. Repeat with start order reversed and with quantities `2` and `3`.
- **Expect** — For `4+4`, exactly one issue succeeds, L=`1`, M=`10`, item total=`11`, and the loser leaves no quantity effect. For `2+3`, both succeed, L=`0`, M=`10`.
- **Why it breaks** — Independent reads can both see `5`, and aggregate item stock can hide a lot shortage. **Covers** INV-01, INV-02, INV-04, INV-14, INV-20. [Existing audit, lines 30, 44](A-existing-audit.md#stock-write-execution), [C, line 77](C-domain-research.md#invariants-and-edge-cases-for-p2).

### ADV-04 — Destination disabled while a transfer is in flight · Concurrency

**Recommendation.**

- **Setup** — Same-site active leaves A=`8` and B=`0`. S1 prepares A→B `3`. S2 can disable an empty leaf.
- **Schedule** — Pause S1 after its initial preflight and before the transactional conflict point. Commit S2's disable, then resume S1. In a second run, pause S1 after its write guard or mutation, start the disable, then release S1 and let both settle. In a third run with B active, inject a transaction failure after effects are staged but before commit.
- **Expect** — The fault rolls back both legs, A=`8`, B=`0`, with no posted transfer. Disable-first rejects the transfer, A=`8`, B=`0` disabled. In the second run, a transfer-first outcome yields A=`5`, B=`3` through one paired transfer and the empty-leaf disable is denied. A disable-first outcome must match the first run.
- **Why it breaks** — Cached destination validity or a separately committed debit lets stock move into a disabled leaf or disappear. **Covers** INV-04, INV-05, INV-20. [REQ-LOC-02, line 17](B-requirements.md#catalog-stock-units-and-places), [REQ-TRF-01, line 30](B-requirements.md#receipts-issues-transfers-and-special-handling), `temple_inventory/tests/test_native_warehouses.py:273`.

### ADV-05 — Opposite-direction transfers · Concurrency

**Recommendation.**

- **Setup** — A=`8`, B=`7`. S1 transfers `3` A→B with `K1`. S2 transfers `2` B→A with `K2`.
- **Schedule** — Pause S1 after it acquires its first conflicting resource or stages its first write. Start S2 until it waits on the same resource, reaches its first conflicting write, or reaches the equivalent optimistic checkpoint. In a path with opposite lock acquisition, release both after their first locks so they contend for the second. With common lock order, release S1 once S2 is observed waiting. Include a third session observing both balances in one snapshot while the transfers overlap.
- **Expect** — With bounded retries of whole aborted commands where needed, both finish once, giving A=`7`, B=`8`. Combined stock is `15` at every report snapshot. A deadlock victim is interchangeable.
- **Why it breaks** — Source-first locking reverses lock order and statement-level retries can lose validation or apply a leg twice. **Covers** INV-01, INV-04, INV-06, INV-20. [Existing audit, line 30](A-existing-audit.md#movement-posting), [PostgreSQL 18 deadlocks](https://www.postgresql.org/docs/18/explicit-locking.html#LOCKING-DEADLOCKS).

### ADV-06 — Count confirmation races a movement · Concurrency

**Recommendation.**

- **Setup** — A=`10`, B=`0`. S1 reviews `8` at A with effective time `t20` and baseline `10`. S2 prepares A→B `3` with effective time `t15`.
- **Schedule** — Pause S1 before acquiring the final posting guard, commit S2, then resume S1. For the after-count control, post the reviewed count first and transfer `3` at `t25`. Add a movement-first variant with `3` moving out and `3` moving back before `t20`, with independently recorded evidence of movement through the count interval.
- **Expect** — Under no-freeze recheck, the first confirmation returns review required and leaves A=`7`, B=`3`. If a new review explicitly confirms `8` on the updated basis of `7`, post `+1`, ending A=`8`, B=`3`. With freeze, a conflicting transfer during the freeze is denied or deferred and the count can post `−2` to A=`8`, B=`0`. The after-count control ends A=`5`, B=`3`. The zero-net variant under a movement-sensitive basis requests review despite A=`10`, B=`0`.
- **Why it breaks** — Writing absolute `8` or comparing only a cached total can discard movement or certify a stale physical tally. **Covers** INV-01, INV-04, INV-08, INV-10, INV-11, INV-20. **Owner decision** — [Q6, line 13](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen) (freeze/recheck and scope drift). [C, line 82](C-domain-research.md#invariants-and-edge-cases-for-p2), `temple_inventory/tests/test_adversarial.py:989`.

### ADV-07 — Receipt backdated before a confirmed count · DB integration

**Recommendation.**

- **Setup** — A has `10` at `t10`. At `t20`, confirm observation `14`, producing `+4`. At `t30`, an authorized actor discovers that a `+4` receipt effective at `t15` was included in the count. Use a period otherwise open for backdating.
- **Steps** — Submit the late receipt. Try a distinct, genuine `+2` receipt effective at `t25` as the after-boundary control.
- **Expect** — Under the questionnaire default, deny the late receipt and retain the observation, `+4` adjustment and balance `14`. Record any needed provenance without re-adding stock already counted. Under an approved replaying policy, accept the `t15` receipt only with an atomic linked `−4` to the count effect at `t20`, leaving the original observation `14`, effective balances `10` at `t10`, `14` at `t15` and `t20`, and `14` today before the control. Either path ends at `16` after the valid control. A matched confirmed count with zero delta is still a boundary if matched counts are retained and the policy defines them as boundaries.
- **Why it breaks** — Appending both positive deltas produces `18` before the control, while rewriting the original count destroys evidence. **Covers** INV-01, INV-07, INV-08, INV-10, INV-11. **Owner decisions** — [Q6, Q9 and Q26, lines 13, 16, 19](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen). [RN-01](ROOT-NOTES.md#rn-01-erpnext-reconciliation-rows-are-not-deltas-2026-12-04), [C, line 83](C-domain-research.md#invariants-and-edge-cases-for-p2).

### ADV-08 — Reversal with a later dependency · DB integration

**Recommendation.**

- **Setup** — Receive `5` at A, transfer `4` to B, issue `3` from B. A=`1`, B=`1`.
- **Steps** — Request a standalone reversal of the transfer. Then compensate the issue before the transfer. Replay the transfer compensation with the same key and try a new correction of the already fully compensated transfer. In a loan variant, lend `4` from A=`4`, then return `2` before requesting a standalone loan reversal.
- **Expect** — Reject the first transfer reversal since B would be negative. Compensating the issue gives A=`1`, B=`4` and then compensating the transfer gives A=`5`, B=`0`. A replay has zero effect and a new duplicate correction is denied. Preserve original events and lineage. The loan variant rejects the standalone reversal with A=`2` and outstanding=`2`.
- **Why it breaks** — Inverting ledger signs without checking subsequent usage or exact loan lineage can yield invalid history. **Covers** INV-01, INV-02, INV-06, INV-07, INV-13. **Owner decision** — [Q9, line 16](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen) for any privileged historical rather than present-time correction variant. [Existing audit, lines 42–44](A-existing-audit.md#cancellation-backdating-and-negative-stock), `temple_inventory/tests/test_native_documents.py:621`.

### ADV-09 — Partial return, damage and loss on one loan line · DB integration

**Recommendation.**

- **Setup** — A lends `6` of lot L on one line, leaving A=`0`, outstanding=`6`. Another loan line exists independently for the same item and lot.
- **Steps** — Post a fit return of `2`, then `1` damaged and `2` lost against the original line. Try settling `2` more on that line. Try a `1`-unit settlement against a mismatched lot, then request one for the original borrower while referencing the independently seeded other borrower’s line. Finally return the last `1` fit.
- **Expect** — The mixed outcomes give A=`2`, damaged=`1`, lost=`2`, outstanding=`1`. Bad attempts are denied with those quantities preserved. Last return gives A=`3`, damaged=`1`, lost=`2`, outstanding=`0`. The independent line has zero change. If repair custody is enabled, handing the damaged unit to a repairer leaves it unavailable until repair completion.
- **Why it breaks** — Aggregating at item or borrower level can close the wrong line. Treating every settlement as a fit return overstates availability. **Covers** INV-01, INV-04, INV-13, INV-14. **Owner decisions** — [Q3 and Q5, lines 10, 12](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen) for borrower fixture and repair extension. [REQ-LOAN-02, line 43](B-requirements.md#lending-and-accountability), `temple_inventory/tests/test_native_documents.py:571,596,613`.

### ADV-10 — One serial lent to two borrowers at once · Concurrency

**Recommendation.**

- **Setup** — Serial X is available at A as exactly one unit. Two eligible borrowers and distinct request keys.
- **Schedule** — S1 starts checkout and pauses after its guarded read or first write. S2 starts checkout of X and attempts the same serial constraint. Release S1. Repeat with S2 first, then with S2 checking out a distinct available serial as the control.
- **Expect** — For X, one checkout is allowed and one rejected. A=`0` for X, X has one active custody position and one outstanding allocation. In the control both distinct serials can be lent.
- **Why it breaks** — A stock decrement alone does not protect serial custody or open loan identity across different borrowers. **Covers** INV-02, INV-03, INV-04, INV-13, INV-20. **Owner decision** — [Q3, line 10](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen) for eligible borrowers. `temple_inventory/tests/test_serial_tracking.py:360,769`, [C, lines 79–80](C-domain-research.md#invariants-and-edge-cases-for-p2).

### ADV-11 — Serial found at a different location during a count · DB integration

**Recommendation.**

- **Setup** — Serial X is recorded at A. B has zero for X. The counter is authorized for A and B.
- **Steps** — Observe X at B and request direct count adjustment. Resolve the discrepancy through an authorized transfer or linked correction A→B, then review a fresh B count with X present. Also try a B count that observes a different already-registered serial Y in place of X at equal total quantity, with Y recorded at C.
- **Expect** — The first adjustment is denied or held for review. A=`1`, B=`0` for X, whose position remains A. The authorized relocation produces A=`0`, B=`1` and the fresh matching count has zero delta. The X/Y substitution returns an identity discrepancy and no silent relocation of Y.
- **Why it breaks** — Upserting by location can clone X or silently move it, and comparing only quantities misses the X/Y discrepancy. **Covers** INV-01, INV-03, INV-04, INV-08, INV-09. **Owner decision** — [Q6, line 13](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen) for observation retention and discrepancy review workflow. `temple_inventory/tests/test_serial_tracking.py:696,715,724`, [domain critique, lines 54–58](B-domain-critique.md#room-count-finds-extra-items).

### ADV-12 — Issue from an expired lot · DB integration

**Recommendation.**

- **Setup** — At the operation's effective date, A has `4` in old lot L, expired yesterday in the business timezone, and `5` in eligible lot M.
- **Steps** — Issue `2` from L for ordinary distribution without an expiry confirmation. Run a fresh fixture for one approved exception or a permitted disposal, then issue `2` explicitly from M. Exercise local date rollover at the declared cutoff in separate fixtures, including an undated lot if eligible.
- **Expect** — Under the questionnaire default the unconfirmed issue is denied, L=`4`, M=`5`. A permitted confirmed issue or disposal removes only L's `2`, leaving L=`2`, M=`5`, with purpose and required confirmation recorded. If issue is prohibited outright, confirmation still fails and disposal remains the positive control. Ordinary issue from M then leaves M=`3`. Under a permissive issue policy, the first run instead issues `2` from L with the approved audit behavior and the default-denied probe becomes a separate forbidden-purpose fixture.
- **Why it breaks** — Generic stock checks ignore expiry or choose a different lot, and an absolute expiry ban also blocks approved disposal. **Covers** INV-01, INV-02, INV-14, INV-15. **Owner decision** — [Q8, line 15](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen) for issue/disposal, day boundary, undated lots and FEFO eligibility. [REQ-ISS-01 and REQ-BAT-01–04, lines 29, 62–65](B-requirements.md), [C, line 46](C-domain-research.md#movement-availability-and-identity).

### ADV-13 — Conversion rounding and frozen factors · Property-based

**Recommendation.**

- **Setup** — The stock unit has scale `2` and a whole-number package unit has factor `1.005`. Use decimal text inputs. Candidate precision fixture rejects a converted quantity outside scale.
- **Steps** — From A=`0`, attempt one package, two packages and `1.5` packages in separate clean fixtures. After the two-package receipt edit the factor to `1.10`, receive one new package as a control, and use a fresh branch to reverse the original receipt after the rate change while its original stock remains available. Generate boundary inputs such as ±one minor unit, values half a minor unit apart, nonfinite inputs and duplicated lot lines.
- **Expect** — One package is denied under exact scale, A=`0`. If approved rounding is half-up, it posts exactly `1.01` everywhere in that fixture. Two packages post `2.01` using conversion of the entered line before rounding. Fractional packages are denied. A new one-package receipt after the edit brings `2.01` to `3.11`. Reversal of the original in its independent branch removes exactly `2.01`, A=`0`. Every view and rebuilt lot balance uses the same exact quantity.
- **Why it breaks** — Floating point, rounding per constituent package, per-projection rounding, or reuse of the current conversion can create inconsistent stock. **Covers** INV-01, INV-02, INV-07, INV-12, INV-14. **P2 input needed** — Declare per-unit scales, conversion granularity and rounding rules. [RN-02](ROOT-NOTES.md#rn-02-batch-allocations-vs-bins-disagree-in-dev-resolved-2026-12-04), `temple_inventory/tests/test_adversarial.py:596,620,784`, `temple_inventory/tests/test_native_documents.py:664,712`.

### ADV-14 — A 1,000-line receipt is all-or-nothing · HTTP

**Recommendation.**

- **Setup** — Exactly 1,000 distinct incoming item/leaf keys, each starting at zero and set to receive `1`. Use line `1000` for the denied variant with a destination already disabled.
- **Schedule** — Submit the invalid operation and observe state from S2 while validation/posting is underway and at terminal failure. Correct and resubmit under a fresh command identity. Hold S1 near the commit boundary and sample the full report from S2 before releasing it, then retry the accepted command with the original successful key.
- **Expect** — Invalid variant ends with 0 of 1,000 quantity increases, including the first 999. The corrected run has one logical receipt, 1,000 persisted lines and 1,000 keys at `1`. S2 sees a coherent all-zero or all-one snapshot, and successful replay adds zero. If queued, wait for terminal completion before asserting successful posting.
- **Why it breaks** — Chunk commits, row limits or marking a queued job successful too early produce partial receipts. **Covers** INV-01, INV-04, INV-05, INV-06, INV-20. [REQ-RCV-01, line 25](B-requirements.md#receipts-issues-transfers-and-special-handling), [D-009](../project/DECISIONS.md#d-009-size-for-more-than-one-person-2026-12-04), `temple_inventory/tests/test_native_reports_exports.py:1514` (large export fixture).

### ADV-15 — Reviewed import replay after interrupted completion · Recovery

**Recommendation.**

- **Setup** — Approved package version P declares commissioning targets A=`8`, B=`3` for one catalog item and attaches one reviewed original. Both positions start at `0`.
- **Schedule** — Start the worker in S1, hold after the stock group is durable and before external job acknowledgment, and simulate interruption. In S2, retry the same package under both the original and a fresh transport key. From a clean fixture, edit one target under the same version and try applying it. Also test a valid original review whose stock basis became stale because an unrelated `+1` posted at B after preview.
- **Expect** — Recovery finishes with A=`8`, B=`3`, one catalog identity, one intended file association and one effective import for P, with zero new effects on replay. Each altered or stale plan is rejected. The altered clean fixture stays at A=`0`, B=`0`. The stale fixture retains A=`0`, B=`1`.
- **Why it breaks** — A transient job ID deduplicates only the worker attempt. Re-running a target import can override unrelated stock or duplicate media. **Covers** INV-04, INV-06, INV-16, INV-17, INV-19. **Owner decisions** — [Q7, Q27 and Q14, lines 14, 20, 26](OWNER-QUESTIONNAIRE.md) for commissioning eligibility and package sources. [REQ-IMP-02–03, lines 95–96](B-requirements.md#reports-export-and-imports), [REQ-INTK-05, line 140](B-requirements.md#operational-intake-requirements), `temple_inventory/tests/test_adversarial.py:204,1201,1237`.

### ADV-16 — Crash between DB commit and file write · Recovery

**Recommendation.**

- **Setup** — Submit receipt `+3` from A=`0` with a required synthetic attachment of known hash.
- **Schedule** — If the design records a durable file intent before final publication, stop the isolated process immediately after that commit and before the final file write. S2 checks status and private download, then recovery resumes twice while S1 retries the same receipt key. If bytes are finalized first, stop after bytes are durable before the DB commit, then separately stop after commit before acknowledgment. Delete/truncate the staged test fixture in a separate recovery run to exercise unrecoverable file input.
- **Expect** — Before finalization, status is pending or rejected and a missing object cannot be served as ready. In the bytes-first precommit case A=`0`, with at most an unassociated staged file. On successful recovery there is one ready attachment and one receipt, A=`3`, with checksum and authorization intact. If recovery cannot find valid staged bytes, the operation surfaces a failed or needs-file result for operator review. The contract must specify whether pending receipt stock stays staged at A=`0` or is already posted at A=`3`. Either branch preserves one stock effect and never publishes a completed receipt with missing required evidence.
- **Why it breaks** — A database commit and file publication can diverge. A blind retry can create another receipt or file association. **Covers** INV-01, INV-04, INV-06, INV-15, INV-16. **Owner decision** — [Q20, line 36](OWNER-QUESTIONNAIRE.md#3-technology-and-operations) for backend selection. **P2 input needed** — Identify required evidence and the allowed stock-visibility point while it is pending. [H, lines 35–42, 54–56](H-infrastructure.md#uploads-and-images), [REQ-MED-02, line 80](B-requirements.md#scanning-printing-images-and-attachments).

### ADV-17 — Restore to a known point, then replay · Recovery

**Recommendation.**

- **Setup** — Receipt `R` sets A=`5` and has one private original. Loan `L` takes `2`, leaving A=`3`, outstanding=`2`. Take a synthetic combined backup at this watermark, then post receipt `N` of `+3` with its own key. Keep the original commands in an independent synthetic replay manifest.
- **Steps** — Restore the chosen watermark in an isolated environment with deliveries paused. Check ledger, balance, custody, key outcomes, the digest of `R`'s file and an allowed/denied download. Replay `R` and `L` with original keys. Confirm `N` is outside the watermark and replay `N` twice from the reviewed manifest. In a separate drill choose a point after `N`. Also test a mismatched backup missing `R`'s required bytes.
- **Expect** — First restore starts at A=`3`, outstanding=`2`. Replaying `R` and `L` adds zero. Approved replay of missing `N` applies once, reaching A=`6`, outstanding=`2`. On the later restore `N` is already present and both replays add zero. The incomplete DB/file set fails recovery verification. Measure actual RPO and RTO.
- **Why it breaks** — A DB-only restore can lose files, a reset idempotency store can duplicate prior stock and a stale success cache can suppress a missing command. **Covers** INV-01, INV-06, INV-13, INV-15, INV-16, INV-18. **Owner decisions** — [Q19 and Q20, lines 35–36](OWNER-QUESTIONNAIRE.md#3-technology-and-operations) for recovery targets and media storage. [H, lines 44–56](H-infrastructure.md#backups-recovery-and-monitoring).

### ADV-18 — Object IDs from another temple · Security

**Recommendation.**

- **Setup** — A=`5` at Temple A and B=`7` at Temple B. Actor A is authorized only for A, and a separate actor is authorized for B. Seed synthetic IDs for a B operation, location, draft and loan line.
- **Steps** — In a role/operation permission matrix, verify Actor A can read one own record and issue `1` at A. Evaluate B record IDs against the same read, edit, confirm, cancel and settlement authorization checks for Actor A. Exercise report aggregates and exact scans of scoped and unscoped fixtures. An authorized Temple B principal reads the B record as an allowed control.
- **Expect** — B-specific requests from A are denied without record contents, existence-sensitive details or foreign totals. A=`4`, B=`7` and foreign loan state is untouched. If multi-scope documents are available, use the approved whole-document denial or authorized scoped projection, with no foreign details.
- **Why it breaks** — Role-only checks or checking the first visible line can omit reference-level scope. **Covers** INV-05, INV-13, INV-15. **Owner decisions** — [Q1, Q2 and Q28, lines 8–9, 28](OWNER-QUESTIONNAIRE.md) for cross-site governance and admin surface. **P2 input needed** — Declare mixed-scope document visibility. [REQ-ACL-02, line 104](B-requirements.md#access-notifications-drafts-phone-use-and-history), `temple_inventory/tests/test_adversarial.py:1406,1575`.

### ADV-19 — Private file URLs enforce parent access · Security

**Recommendation.**

- **Setup** — A synthetic original and thumbnail are associated with a B-only parent. A separate A-only association may share the original bytes. An authorized B reader has a fixture-generated download reference.
- **Steps** — Verify the B reader receives the expected bytes. Exercise scope-denied and anonymous cases using the same B association for original, thumbnail and private delivery routes. Check these again after an authorized request warms the cache. Check that an actor authorized for the A association can read it without gaining access to the B association.
- **Expect** — Unauthorized cases receive no bytes or hidden metadata. Allowed responses match the expected fixture digest, and inventory balances are unchanged. A new fetch following permission removal follows the declared revocation contract, including the supported file delivery path.
- **Why it breaks** — Byte deduplication or cached delivery can treat reference possession as permission and skip the association check. **Covers** INV-15, INV-16. **Owner decisions** — [Q20 and Q28, lines 36, 28](OWNER-QUESTIONNAIRE.md) for file backend and archive reach. **P2 input needed** — Declare the revocation behavior for previously issued private download references. [REQ-MED-02, line 80](B-requirements.md#scanning-printing-images-and-attachments), `temple_inventory/tests/test_native_documents.py:1125,1228`, `temple_inventory/tests/test_catalog_images.py:16,48`.

### ADV-20 — Export scope at request, generation and download · Security

**Recommendation.**

- **Setup** — A-only and A+B viewers share an allowed export format. A has `4` and B has `7` in separate synthetic rows. B has a private attachment.
- **Schedule** — Request an unfiltered export as the A-only viewer. Verify the full-scope viewer's export as a positive control and check access to that export artifact under the A-only role. In independent runs pause the full-scope job before generation or before download. Use S2 to remove B access before releasing S1.
- **Expect** — A-only exports contain authorized rows with total `4`, without B values, totals, metadata or files. The full-scope control totals `11`. A newly generated job after restriction may fail or be regenerated for A, and a previously generated artifact containing B is denied after restriction. Balances remain A=`4`, B=`7`.
- **Why it breaks** — An export worker can use broader scope than browse, and a queued or cached snapshot can outlive its authorized access. **Covers** INV-15, INV-16. **Owner decision** — [Q28, line 28](OWNER-QUESTIONNAIRE.md#2-scope-of-the-first-release) for any legacy archive export surface. [REQ-REP-04–05, lines 90–91](B-requirements.md#reports-export-and-imports), `temple_inventory/tests/test_native_reports_exports.py:1567,1586`.

### ADV-21 — Stale session after operator role removal · Security

**Recommendation.**

- **Setup** — A=`5`. S1 has an authenticated operator session, a draft issue of `2` and a queued, unposted issue of `1`. The operator can still read if downgraded to viewer.
- **Schedule** — Hold the worker before execution authorization. In S2 commit the downgrade, then release the worker and use the same S1 session to confirm the draft and repeat a previously completed write request. Test a new sensitive read after a full access revocation. Run a positive control from the same baseline with no revocation.
- **Expect** — The queued and new write are denied and A=`5`. Replayed success may be visible only to the extent current read rules permit and has zero effect. Viewer read remains permitted until full revocation takes effect, after which reads are denied. The positive control posts `1` and `2`, leaving A=`2`.
- **Why it breaks** — Cached roles tied to login or copied into a job grant privileges after revocation. **Covers** INV-04, INV-06, INV-15, INV-20. [D-007, lines 32–34](../project/DECISIONS.md#d-007-login-2026-12-04), [existing audit, line 37](A-existing-audit.md#count-opening-and-queued-actions), `temple_inventory/tests/test_adversarial.py:446`.

### ADV-22 — Blank, explicit zero and matching count rows · DB integration

**Recommendation.**

- **Setup** — In one count, X=`5` is left blank, Y=`4` is explicitly counted as `0`, W=`3` is reviewed as `3`, and Z=`2` is outside the declared scope.
- **Steps** — Confirm the count. Retry the same confirmation and in a separate session review a new matching-only W count.
- **Expect** — Post only `−4` for Y. X=`5`, Y=`0`, W=`3`, Z=`2`. If observations are stored, they record Y's explicit zero and W's match while X is unreviewed and Z is outside scope. Replay and matching-only confirmation yield zero stock effects.
- **Why it breaks** — Default coercion of blank to zero can wipe X, and dropping every zero-net observation erases reviewed evidence if the chosen policy retains it. **Covers** INV-01, INV-06, INV-08, INV-09. **Owner decision** — [Q6, line 13](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen) for matching-only count persistence and scope. [Existing audit, line 35](A-existing-audit.md#count-opening-and-queued-actions), `temple_inventory/tests/test_adversarial.py:888,925`.

### ADV-23 — Report effective time and recorded time independently · DB integration

**Recommendation.**

- **Setup** — No count boundary applies. Opening `+5` is effective and recorded at `t10`. Issue `−2` is effective and recorded at `t20`. Another authorized receipt `+3` is recorded at `t30` with effective time `t15`.
- **Steps** — Query effective cutoffs `t14`, `t17`, `t20` before and after the late receipt becomes known. Replay events in a shuffled enumeration order while preserving their ordering metadata. For a tie control, from an empty fixture post a `+2` receipt and a `−2` issue at the same effective timestamp, with the receipt first in the approved tie order.
- **Expect** — Before the late receipt, `t14/t17/t20` balances are `5/5/3`. After it they are `5/8/6`. A recorded cutoff from `t20` up to but excluding `t30`, if exposed, still yields `5/5/3`. The tie consistently has a `2` prefix then `0` and one committed order.
- **Why it breaks** — Insertion-order replay or ambiguous timestamp ties can change historical balances or reject a valid dependent issue on rebuild. **Covers** INV-01, INV-02, INV-10, INV-11. **Owner decision** — [Q9, line 16](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen) for the late receipt window/role. **P2 input needed** — Define timezone, equal-effective-time tie order and whether to expose as-known-then reports. [Existing audit, line 43](A-existing-audit.md#cancellation-backdating-and-negative-stock), [C, line 69](C-domain-research.md#counts-corrections-and-governance).

### ADV-24 — Model equivalence across generated histories · Property-based

**Recommendation.**

- **Setup** — Empty model and implementation with the same synthetic catalog, fixed clock, scoped actors and declared policies.
- **Steps** — Run generated accepted and denied commands against both. After each command compare its canonical outcome, current positions and loans, and replayed effective prefixes. Insert the fixed smoke trace `receive 7 into A → transfer 3 to B → issue 4 from B (denied) → replay the transfer → count A as 3`.
- **Expect** — Smoke trace yields A=`3`, B=`3` with one transfer and one `−1` adjustment. Every generated terminal state and denial agrees with the oracle. Rebuilding from posted events reproduces balances, history and serial/custody views.
- **Why it breaks** — Isolated example tests can miss discrepancies that emerge only after replay, failed commands, correction or projection rebuild. **Covers** INV-01–INV-17, INV-19 through commands and observables listed below. [C, lines 75–87](C-domain-research.md#invariants-and-edge-cases-for-p2), [RN-01 and RN-02](ROOT-NOTES.md).

### ADV-25 — Opening replacement races commissioning closure · Concurrency

**Recommendation.**

- **Setup** — A is commissioning with a reviewed opening of `4`, B=`9`, and an A replacement prepared to target `6`. Ordinary issues are enabled after commissioning closes.
- **Schedule** — S1 holds a reviewed replacement before posting. S2 closes commissioning for A and posts a valid issue of `1`. Resume S1. Reverse the order in a second run with replacement committed before closure, and retry the resulting replacement request after closure.
- **Expect** — With closure first, reject the stale replacement, preserve A=`3`, B=`9` and retain the issue. With replacement first, allow it, close commissioning and issue `1`, leaving A=`5`, B=`9`. Replaying that successful replacement after closure returns the authorized existing outcome without effects. Under global commissioning use the same order at the organization boundary.
- **Why it breaks** — Rechecking only a preview token or substituting a new absolute opening can erase the live issue. **Covers** INV-01, INV-04, INV-06, INV-07, INV-17, INV-19, INV-20. **Owner decisions** — [Q7 and Q27, lines 14, 20](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen). [REQ-OPN-03, line 61](B-requirements.md#physical-counting-opening-and-tracking), `temple_inventory/tests/test_initial_count.py:544,620,640`.

### ADV-26 — Competing settlements on one loan remainder · Concurrency

**Recommendation.**

- **Setup** — A=`0`, one loan line has `2` of lot L outstanding. S1 returns `2` fit. S2 reports `2` lost with a distinct request key.
- **Schedule** — Pause S1 after its guarded loan remainder validation or first write. Start S2, release S1 once S2 waits or reaches the equivalent optimistic checkpoint, then wait for both outcomes. Reverse the winner in a fresh fixture. Run a compatible pair of `1` fit and `1` lost.
- **Expect** — Exactly one `2`-unit outcome succeeds. The outstanding quantity is `0`. Fit-first gives A=`2` and loss=`0`. Lost-first gives A=`0` and loss=`2`. Compatible settlements both succeed with A=`1`, loss=`1` and remaining=`0`.
- **Why it breaks** — Locking only returned physical stock does not serialize a second settlement that never writes that stock position. **Covers** INV-01, INV-04, INV-13, INV-20. [C, line 80](C-domain-research.md#invariants-and-edge-cases-for-p2), [existing audit, line 30](A-existing-audit.md#movement-posting), `temple_inventory/tests/test_native_documents.py:613`.

### ADV-27 — Cross-temple transfer with ownership and custody · DB integration

**Recommendation.**

- **Setup** — Temple A holds `3` of traced lot L, Temple B holds `0`. Use one principal allowed on both sides and a separate principal whose permission is limited to A.
- **Steps** — Try to move `2` under the A-only principal using an operation requiring both scopes. Then use the fully authorized flow. In the acknowledgement variant, repeat dispatch using its key, try to acknowledge more than the dispatched quantity and acknowledge exactly `2` once using the recipient's authorized operation.
- **Expect** — A-only attempt is denied for the two-scope operation, A=`3`, B=`0`. Direct transfer gives A=`1`, B=`2`, same lot and total `3`. With transit, after dispatch A=`1`, transit=`2`, B=`0`. Over-acknowledgement is denied, and valid receipt gives A=`1`, transit=`0`, B=`2`. Shared ownership remains shared. Explicit temple ownership, if chosen, remains the source owner's unless acknowledged business policy separately authorizes an ownership change.
- **Why it breaks** — Confusing a place change with an owner change or counting transit at both sites distorts stock and custody. **Covers** INV-01, INV-03, INV-04, INV-05, INV-06, INV-14, INV-15. Repeat with two distinct serials in place of the two moved units for INV-03. **Owner decisions** — [Q1 and Q2, lines 8–9](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen). [Domain critique, line 32](B-domain-critique.md#separations-to-keep-and-framework-seams-to-remove), [C, lines 44–45, 61](C-domain-research.md#movement-availability-and-identity).

### ADV-28 — A positive current balance hides a negative historical prefix · DB integration

**Recommendation.**

- **Setup** — A has lot L=`5` at `t10`, issues `4` at `t20`, then receives `5` at `t30`, giving L=`6`. Lot M has `9` throughout. The actor may backdate in this period and no count boundary applies.
- **Steps** — Try issuing `2` from L effective at `t15`. Then attempt a present-time request whose two L lines issue `4` and `3`. Finally issue a valid `2` from L effective at `t40`.
- **Expect** — The late issue is rejected because L would reach `−1` at `t20` although current stock would still be positive. The two-line request is denied because combined demand `7` exceeds L=`6`. Both leave L=`6`, M=`9`. The valid control leaves L=`4`, M=`9` and preserves previous history.
- **Why it breaks** — Checking only the command timestamp, current aggregate, or each row on its own misses different forms of over-allocation. **Covers** INV-01, INV-02, INV-04, INV-10, INV-11, INV-14. **Owner decision** — [Q9, line 16](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen) for which windows may be tested. [C, lines 70, 77](C-domain-research.md#invariants-and-edge-cases-for-p2), [existing audit, lines 43–44](A-existing-audit.md#cancellation-backdating-and-negative-stock).

### ADV-29 — A stale draft races confirmation · HTTP

**Recommendation.**

- **Setup** — A=`10`. Two tabs S1 and S2 hold version V of a draft issue of `2`.
- **Schedule** — Pause S1 after reading V before confirming. S2 saves `3` as a new draft version and completes. Resume S1 with the old review. Then confirm the new version and attempt a delayed autosave or delete from the old tab. Repeat with confirmation first and the delayed save arriving while it commits.
- **Expect** — Edit-first denies stale confirmation, A=`10`, then updated confirmation succeeds and A=`7`. Confirm-first leaves A=`8` and denies the stale update/cleanup. Each path posts only the reviewed quantity and retains the exact posted original.
- **Why it breaks** — Auto-saving and confirming from separate tabs can race past a client-side single-flight guard or mutate business history. **Covers** INV-04, INV-07, INV-15, INV-20. [REQ-DRF-01 and REQ-AUD-01, lines 108, 114](B-requirements.md#access-notifications-drafts-phone-use-and-history), `temple_inventory/tests/test_native_documents.py:359,504`.

### ADV-30 — Import, stock posting and reports at a concurrent peak · Concurrency

**Recommendation.**

- **Setup** — A=`5`, B=`3` for one item. A reviewed import will post a 1,000-key group of `+1` per key in C, for synthetic distinct items in the same unit. S2 transfers `2` A→B and S3 can read both sites and C.
- **Schedule** — Hold S1 before publishing the import group and S2 before transfer commit. S3 requests a consistent browse or export snapshot. Release S2, observe again, then release S1 and observe again. Repeat with commit order swapped and collect timings.
- **Expect** — Stock at A/B is `5/3` or `3/5`, with total `8`. C's imported group is entirely absent or complete with all 1,000 new keys. Combined stock in this unit is `8` or `1,008` at a report watermark. Both writes reach terminal success and final A=`3`, B=`5`, C=`1,000` in aggregate.
- **Why it breaks** — Independent report queries can mix snapshots and broad write lock sets can starve unrelated work. **Covers** INV-01, INV-04, INV-17, INV-20. [D-009, lines 40–42](../project/DECISIONS.md#d-009-size-for-more-than-one-person-2026-12-04), [REQ-REP-03–05, lines 89–91](B-requirements.md#reports-export-and-imports), [REQ-IMP-02–04, lines 95–97](B-requirements.md#reports-export-and-imports).

## Property-based and model-based tests

**Recommendation.** Implement a pure in-memory reference evaluator with a fixed clock, synthetic identity allocator and explicit policy inputs. State includes an append-only sequence of accepted domain events with both times and a stable ordering key, observations with reviewed baselines, item/lot/unit definitions, location and role history, loan allocations, key-to-result bindings, reviewed imports, and attachment states/digests. Represent quantities as integer minor units with an exact rational for conversion until the declared scale rule applies. Compute balances, serial positions and loan remainders by replaying events from the beginning. Use this independent fold for projections and denial decisions. Each transition takes a state and command and returns a new state and canonical outcome or a denied result leaving business state unchanged. Supply approved policy values as explicit fixture inputs. [RN-01 and RN-02](ROOT-NOTES.md), [C, lines 75–87](C-domain-research.md#invariants-and-edge-cases-for-p2).

**Recommendation.** Generate one to four leaves across two fixture scopes, actors with overlapping and disjoint grants, and a mix of untracked, lot-tracked and serial-tracked catalog entries. Generate receipts, issues, transfers, donations, checkout, mixed settlement, repair, disposal, corrections, observation/review/confirmation, opening/import, permission changes, file readiness transitions and scoped reads. Use state to select existing references for valid commands. Bias invalid commands toward boundary cases such as empty versus absent position, duplicate keys with modified payloads, repeated use of a lot or serial, overdraw by one minor unit, impossible loan provenance, expired and undated lots, unauthorized associations, stale baselines, clock ties and effective dates just before or after a count. Generate multi-step sequences such as receipt → transfer → issue → reverse, and count preview → concurrent movement → confirmation. Parametrize policy branches in distinct runs so one expected policy governs each history. [C, lines 75–87, 99](C-domain-research.md#invariants-and-edge-cases-for-p2), [owner questionnaire](OWNER-QUESTIONNAIRE.md).

**Recommendation.** After each step compare the operation result and event identity, current position sums and relevant effective prefixes (INV-01–INV-02, INV-04, INV-10–INV-12, INV-14), serial/custody and exact loan allocations (INV-03, INV-13), location eligibility, request identity, originals, correction links and count observations (INV-05–INV-09), and authorization, attachment state, import identity and commissioning phase when affected (INV-15–INV-17, INV-19). Probe representative allowed and denied reads after permission or attachment changes. At every denial verify the preceding committed business view. Periodically remove/rebuild the test projection using the supported rebuild path or derive another projection from the committed history, then compare results to the oracle. Drive restore/watermark checks and observable concurrent histories through the dedicated harnesses for INV-18 and INV-20. [C, lines 75–87](C-domain-research.md#invariants-and-edge-cases-for-p2), [H, lines 44–56](H-infrastructure.md#backups-recovery-and-monitoring), [D-009](../project/DECISIONS.md#d-009-size-for-more-than-one-person-2026-12-04).

**Recommendation.** Start shrinking by removing suffixes and irrelevant command groups, remove unused identities/positions and request fields, reduce quantities toward the failing boundary, then simplify times while preserving their order or tie. Keep provenance dependencies such as an item's creation, the loan underlying its settlement and the count defining its boundary. For schedules retain both actors and the minimum barriers that reproduce the failure. Record the seed, generator and policy versions, pinned clock and timezone, canonical minimized command list, barrier schedule if any, observed outcomes and engine/build versions. Save synthetic minimized failures as fixtures and run them before random cases. Stable initial smoke seeds can be `101`, `206`, `313` and `1017`. The canonical minimized trace also survives generator changes. [ADV-06](#adv-06--count-confirmation-races-a-movement--concurrency), [ADV-13](#adv-13--conversion-rounding-and-frozen-factors--property-based), [ADV-24](#adv-24--model-equivalence-across-generated-histories--property-based), [proptest 1.12.0 registry](https://crates.io/crates/proptest/1.12.0).

| Runtime | Verified registry result | Recommendation |
| --- | --- | --- |
| PHP | **Verified.** Packagist lists `giorgiosironi/eris` **1.3.0** with PHP `^8.1`. [Packagist 1.3.0 metadata](https://packagist.org/packages/giorgiosironi/eris#1.3.0), [Packagist registry JSON](https://packagist.org/packages/giorgiosironi/eris.json). | **Recommendation.** Use Eris to generate and shrink scenarios around a custom pure-PHP state machine and shared command fixtures. [Eris package documentation](https://packagist.org/packages/giorgiosironi/eris#1.3.0). |
| Rust | **Verified.** crates.io lists non-yanked `proptest` **1.12.0** and `proptest-state-machine` **0.9.0**. [proptest 1.12.0 registry](https://crates.io/crates/proptest/1.12.0), [proptest-state-machine 0.9.0 registry](https://crates.io/crates/proptest-state-machine/0.9.0). | **Recommendation.** Use `proptest` for decimal/quantity generators and `proptest-state-machine` or an explicit reference transition runner for sequential histories. Use the PostgreSQL harness below for interleavings. [proptest-state-machine 0.9.0 docs](https://docs.rs/proptest-state-machine/0.9.0/proptest_state_machine/). |

## Deterministic PostgreSQL concurrency harness

1. **Recommendation.** Run against a real disposable PostgreSQL instance for P3 using the contract's selected major, isolation settings and application build. Give S1 and S2 independent pinned connections and transactions over committed synthetic seed data. A third control connection owns barriers and can use a fresh read transaction to inspect outcomes. Assert the two writers use distinct backend PIDs and exercise the normal application entry points through test-only synchronization hooks. Record the chosen isolation level and timeouts. [AGENTS.md, environment and quality bar](../../AGENTS.md), [PostgreSQL 18 transaction isolation](https://www.postgresql.org/docs/18/transaction-iso.html).
2. **Recommendation.** Place barriers at defined business boundaries such as before conflict validation, after the first relevant guard or write, just before commit and after commit before response or job acknowledgment. The controller takes separate session-level advisory locks for each gate before starting the actors. Each actor signals arrival through the test controller, then waits on its own transaction-level advisory gate. Use separate keys per case, actor and checkpoint, reserved for the harness. Release only the specified gate after confirmed arrival, or after observing that the second actor is blocked on the first. Keep the gates out of production paths. A `pg_sleep` hook can prolong a diagnostic window with a hard timeout while gate release controls the schedule. [PostgreSQL 18 advisory locks](https://www.postgresql.org/docs/18/explicit-locking.html#ADVISORY-LOCKS), [PostgreSQL 18 locking functions](https://www.postgresql.org/docs/18/functions-admin.html#FUNCTIONS-ADVISORY-LOCKS), [PostgreSQL 18 delay functions](https://www.postgresql.org/docs/18/functions-datetime.html#FUNCTIONS-DATETIME-DELAY).
3. **Recommendation.** Observe `pg_locks`, `pg_stat_activity` and `pg_blocking_pids()` on the control connection, distinguishing harness advisory waits from application resource waits. With consistent lock order, S2 may block before the post-acquisition checkpoint. In an optimistic implementation, both can reach the precommit barrier, then one waits or retries. Make both cases explicit schedules. Release all controller locks and dispose of open transactions on timeout so a failed case leaves no blocked sessions. Add a separate case for database-detected deadlock or serialization abort so restart handling is verified even when ordinary transfer lock order prevents the cycle. Use the complete transaction for a retry and preserve the original request key. [PostgreSQL 18 lock view](https://www.postgresql.org/docs/18/view-pg-locks.html), [PostgreSQL 18 session information functions](https://www.postgresql.org/docs/18/functions-info.html), [PostgreSQL 18 serialization failure handling](https://www.postgresql.org/docs/18/mvcc-serialization-failure-handling.html).
4. **Recommendation.** Record the scenario, schedule, backend PIDs, actual block graph, outcomes, failures such as `40001` or `40P01`, retry counts, lock-wait duration, and deadline breaches. Compare terminal state and each report snapshot to legal serial executions consistent with observed completion order. Check reject/rollback by reading fresh committed state. Separately measure operation and report latency percentiles, completed commands per second, peak resource use and retry rate under the D-009 workload without barrier dwell. That run measures budget adherence once P3 fixes dataset sizes and latency thresholds. For restore drills record selected watermark, recovered command and media coverage, measured RPO/RTO and checksums. [D-009](../project/DECISIONS.md#d-009-size-for-more-than-one-person-2026-12-04), [H, lines 44–56](H-infrastructure.md#backups-recovery-and-monitoring), [PostgreSQL 18 error codes](https://www.postgresql.org/docs/18/errcodes-appendix.html).

## Coverage and open decisions

**Verified.** This document specifies 20 candidate invariants and 30 scenarios. The primary levels are 9 DB integration, 3 HTTP, 2 property-based, 8 concurrency, 4 recovery and 4 security. [Invariant list](#candidate-invariants), [scenario list](#scenarios).

| Owner choice or unresolved contract input | Scenarios affected |
| --- | --- |
| **Recommendation.** Confirm ownership, authorized handoff and direct versus acknowledged cross-site transfer. [Q1–Q2, lines 8–9](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen). | ADV-18, ADV-27 |
| **Recommendation.** Confirm eligible borrower fixtures and any repair custody. [Q3 and Q5, lines 10, 12](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen). | ADV-09, ADV-10 |
| **Recommendation.** Resolve freeze versus review, scope drift, matching count retention and whether a matching count establishes a boundary. Confirm backdating authority, cross-count treatment and permitted correction dates. [Q6, Q9 and Q26, lines 13, 16, 19](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen). | ADV-06–08, ADV-11, ADV-22, ADV-23, ADV-28 |
| **Recommendation.** Confirm commissioning scope and replacement eligibility, and choose reviewed intake sources. [Q7, Q27 and Q14, lines 14, 20, 26](OWNER-QUESTIONNAIRE.md). | ADV-15, ADV-25 |
| **Recommendation.** Resolve expired issue/disposal permissions, applicable cutoff, FEFO and undated lot treatment. [Q8, line 15](OWNER-QUESTIONNAIRE.md#1-real-world-workflows-how-things-actually-happen). | ADV-12 |
| **Recommendation.** Confirm file storage and restore targets, and whether legacy admin/archive surfaces also supply files and exports. [Q19, Q20 and Q28, lines 35–36, 28](OWNER-QUESTIONNAIRE.md). | ADV-16–20 |
| **Recommendation.** P2 needs a request-key namespace, normalization and retention policy, unit scales and rounding, count tie order/timezone, mixed-scope visibility, private reference revocation, required-evidence completion semantics and any explicit negative-stock exceptions. Use approved policies in the model and PostgreSQL bindings. [INV-02, INV-06, INV-10, INV-12, INV-15–INV-18](#candidate-invariants), [project state, lines 20–23](../project/PROJECT_STATE.md#next). | ADV-01–03, ADV-07, ADV-12–13, ADV-15–21, ADV-23–24, ADV-28 |
