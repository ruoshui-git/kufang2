# Independent review P1R-2: challenge the backend stack and infrastructure verdicts (D, H)

**Role:** independent reviewer. Follow `/home/ruoshui/code/kufang2/AGENTS.md` (public repo). **Don't edit** any file except your owned output. Don't commit. Disposable containers named `kufang2-p1r2-*` are allowed (cap memory ≤1 GB, remove when done); scratch under `/home/ruoshui/code/kufang2/scratch/p1r2/` (git-ignored).

## Under review
- `docs/investigation/D-backend-tech.md` (preliminary: Laravel PHP 13.45 + PostgreSQL 18.7; Laravel Rust 0.2.0 gets an equal P3 prototype), `H-infrastructure.md`, `F-frontend-research.md` (Inertia/Vue parts only).
- **New owner decisions since D was written:** D-007 (password + optional TOTP, optional passkeys), D-008 (a pre-1.0 beta such as Laravel Rust may go to production if it passes every P3 test), D-009 (size for multiple users and peaks, not one person).

## Goal
Try to overturn or sharpen the stack recommendation with evidence, and make sure P3 tests the things that actually decide it.

## Look for
1. **Laravel Rust reality check (0.2.0):** install it in a container if feasible and verify, with commands and output, the claims D relies on: PostgreSQL driver/transactions/savepoints/`lockForUpdate`-equivalent, migration API, validation, auth (session, TOTP feasibility, passkeys), authorization policies, queue/scheduler on database, file storage, Inertia v3 adapter, test harness with real PostgreSQL. Note anything documented but missing/broken. Check recent issues/commits for correctness bugs in transactions, decimals, timezones, connection pooling.
2. **Laravel PHP claims:** verify the packages D proposes exist at the stated versions and support Laravel 13 (Fortify TOTP + passkeys, Inertia 3 adapter, Boost, Larastan, Wayfinder, spatie packages for permission/activitylog/media/backup, an Excel library). Flag abandoned or non-L13 packages.
3. **Missed alternatives or dimensions:** is there a credible option D dismissed too quickly for *our* priorities (correctness > maintainability > UX > productivity > performance)? Is AI-agent productivity evidence-based?
4. **Infrastructure (H):** is the 2 vCPU / 4 GiB sizing, PostgreSQL tuning, backup/PITR plan, and coexistence-with-ERPNext plan sound? What breaks first under D-009 peaks?
5. **P3 test plan gaps:** what decisive experiment is missing from D's P3 list?

## Output
`docs/investigation/reviews/P1R-2.md`: findings `P1R2-NN` with severity, evidence (commands + output, URLs with versions), consequence, suggested disposition. End with your own stack verdict (may agree), confidence, and what you did not check. Final message: summary.
