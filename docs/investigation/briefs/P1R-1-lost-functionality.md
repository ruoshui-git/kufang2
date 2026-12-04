# Independent review P1R-1: what would we lose? (challenge A, B, C)

**Role:** independent reviewer. Follow `/home/ruoshui/code/kufang2/AGENTS.md` (public repo: no personal data). **Don't edit** any file except your owned output. Don't commit.

## Under review
- `docs/investigation/A-existing-audit.md`, `A-contribution-matrix.md` (ERPNext/Frappe contribution), `B-requirements.md` (84 REQ IDs), `B-domain-critique.md`, `C-domain-research.md`, `ROOT-NOTES.md`, `OWNER-QUESTIONNAIRE.md`.
- Reference systems (read-only): existing app, ERPNext/Frappe source, Capture, kufang-uploads docs (paths in AGENTS.md).
- Decisions D-001…D-009 in `docs/project/DECISIONS.md`.

## Goal
Find what these reports **missed or got wrong** before we design v2 from them. Assume the authors were competent but optimistic. Work from the source code, tests, git history and ERPNext internals independently — don't just re-read the reports.

## Look for
1. **Lost functionality:** behaviors the current app gets *implicitly* from ERPNext/Frappe that no report lists (e.g. naming series uniqueness, link validation on delete, docstatus immutability, user-permission propagation to reports, File dedup, Version diffs, rate limiting, CSRF, session expiry, email/notification plumbing, timezone handling, print formats, translations, scheduler jobs, data import tool, report builder, background job retries). For each: is it actually used (evidence), and does v2 need it?
2. **Requirements gaps:** behaviors encoded in tests (`temple_inventory/tests/`, `frontend/tests/`) or fixed in git history that have no REQ ID in B. List them with evidence and a proposed REQ ID.
3. **Wrong or weak claims:** any "Verified" claim you can falsify, any number you can't reproduce, any recommendation that contradicts evidence or D-decisions.
4. **Edge cases** for stock correctness that neither A nor C lists (cancellation chains, amend after settlement, timezone/day boundaries at America/New_York, decimal scale, unit conversion rounding, concurrent count + movement, deleted/disabled locations holding stock, item merge/rename with history).
5. **Over-scoping:** requirements or recommendations that exist only because of ERPNext, or that a single-operator-today / multi-user-tomorrow org (D-006, D-009) doesn't need.

## Output
`docs/investigation/reviews/P1R-1.md`: findings with IDs `P1R1-NN`, severity (Critical/High/Medium/Low), evidence (`path:line`, upstream path, command output), concrete consequence for v2, and suggested disposition (add REQ / correct report / add invariant / add owner question / no action). End with a verdict on whether A+B+C are a sufficient basis for P2 domain design, and what you did not check. Your final message: summary of top findings.
