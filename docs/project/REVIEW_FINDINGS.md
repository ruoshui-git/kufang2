# Review Findings Register

Every finding is recorded with its severity, its disposition and the change that resolves it. "Accepted" means root checked the reasoning, not just that a reviewer said so. "Declined" must give a reason.

## Review P1R-1: what would we lose — challenge of A/B/C (`2eea191`)

**Reviewer:** codex_ws3 / gpt-6.2-sol high, task `7dbda7a6`, 2026-12-04. Report: `docs/investigation/reviews/P1R-1.md`. **Verdict:** A+B+C sufficient to start P2 model comparison; freeze contract only after the listed rules are decided.
Root check: reasoning read in full; headline dev counts it re-ran match root's own runs (RN-01/02); new REQ IDs below are proposals to be merged into the P2 requirement baseline.

| ID | Sev | Finding (short) | Disposition | Resolution |
|---|---|---|---|---|
| P1R1-01 | High | Count anchors ≠ deltas; C's ledger description wrong; migration must reproduce running qty | Accepted | Migration invariant in G-invariants (P2); RN-01 already covers v2 signed deltas |
| P1R1-02 | High | Cancellation/amendment across a later count unspecified | Accepted | P2 invariant; Q26 extended to cancellation/amendment |
| P1R1-03 | High | Settlement chronology per loan line; stale settlement after amend | Accepted | REQ-LOAN-06 (proposed); P2 invariant + G-ADV scenarios |
| P1R1-04 | High | Location retirement vs concurrent first receipt | Accepted | REQ-LOC-02 extension; P2 invariant (serialize subtree eligibility) |
| P1R1-05 | High | Site civil time, DST, tie ordering | Accepted | REQ-TIME-01 (proposed): instants + stable event sequence + site zone for business dates |
| P1R1-06 | High | Count validity: baseline binding beyond equal book balance | Accepted | REQ-CNT-05 (proposed); P2 count model |
| P1R1-07 | High | Rounding point, exact reversals, allocation conservation | Accepted | P2 invariant: one exact base quantity per line = Σ allocations = both legs; reject unrepresentable by default (RN-02) |
| P1R1-08 | Medium | Item code change vs merge | Accepted | Q24 extended (aliases, merges ever needed?); merge deferred |
| P1R1-09 | High | Reference integrity under concurrent delete/assign | Accepted | REQ-AUD-05 (proposed); FK constraints + transactional guards in P2 |
| P1R1-10 | High | Attachment authorization vs shared storage dedup | Accepted | REQ-MED-04 (proposed); auth via attachment+parent, dedup independent |
| P1R1-11 | Medium | Login throttling, recovery | Accepted | REQ-ACL-04 (proposed) with D-007 |
| P1R1-12 | Medium | Named views without Report Builder | Accepted | REQ-REP-08 (proposed); no generic report builder |
| P1R1-13 | Medium | Spreadsheet injection/size limits | Accepted | REQ-IMP-05 (proposed) |
| P1R1-14 | Medium | Commissioning timestamps, rollback evidence | Accepted | REQ-INTK-08 (proposed) |
| P1R1-15 | High | Retry key must bind operation + canonical input | Accepted | REQ-AUD-06 (proposed); P2 idempotency invariant (key scoped by actor+command, bound to input digest) |
| P1R1-16 | Medium | Specify which posted metadata stays editable; parity only at chosen entry points | Accepted | P2 domain model § mutability; Q28 |
| P1R1-17 | Medium | Keep P2 proportional; Q5 default too heavy | Accepted | Q5 default changed to damage/repair outcomes with optional custody seam |
