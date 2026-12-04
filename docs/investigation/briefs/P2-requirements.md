# P2-R: Consolidated requirements baseline for Kufang v2

**Role:** requirements editor. Follow `/home/ruoshui/code/kufang2/AGENTS.md` (public repo). Don't commit.

## Read
`docs/investigation/B-requirements.md` (84 REQ IDs), `docs/project/REVIEW_FINDINGS.md` (proposed new REQ IDs from P1R-1: REQ-LOAN-06, REQ-TIME-01, REQ-CNT-05, REQ-AUD-05, REQ-AUD-06, REQ-MED-04, REQ-ACL-04, REQ-REP-08, REQ-IMP-05, REQ-INTK-08, REQ-LOC-02 extension), `reviews/P1R-1.md`, `C-domain-research.md` (feature verdicts), and **binding decisions D-001…D-014** in `docs/project/DECISIONS.md` (esp. D-011–D-014).

## Owned output
`docs/project/REQUIREMENTS.md`.

## Produce
One table per area: `ID | Requirement (one testable sentence, v2 terms, not ERPNext terms) | Release (R1 = first release / R1.x near-term e.g. labels / Later / Rejected) | Source (B REQ, P1R1, decision) | Acceptance test idea`.
- Restate each B requirement in v2 terms; apply each decision (e.g. D-011 ownership → reject per-temple ownership; D-012 → agent import API replaces ZIP/UI import; D-014 → no ERPNext data migration, repopulate via kufang-uploads; pre-furniture loans not imported).
- Add the P1R-1 proposed IDs with full wording.
- Mark ERPNext-only workarounds as Rejected with reason. Keep IDs stable (reuse B's IDs; new IDs continue the area numbering).
- A short "Release R1 scope" summary at the top (≤15 bullets) and an "Explicitly out of scope" list.
- Flag contradictions between decisions and requirements as `DECISION NEEDED` instead of resolving them yourself.
Final message: counts per release bucket, contradictions found.
