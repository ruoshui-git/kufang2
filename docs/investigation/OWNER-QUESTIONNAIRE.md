# Owner questionnaire (answered 2026-12-04 → D-011..D-014)

**All questions answered.** The decisions are authoritative: see `docs/project/DECISIONS.md` D-007, D-009, D-011–D-014. Text below is the original questionnaire for context.

Consolidated from P1 reports (A, B, C, D, F, H, I). Production evidence (RN-04): valuation is unused, so Q10 defaults to quantities only. Each question has a **proposed default**
(root's recommendation) so "accept default" is a valid answer. Answers become `D-NNN` decisions and
feed the P2 domain model. Source report in brackets.

## 1. Real-world workflows (how things actually happen)
1. **Ownership.** Does each item belong to a specific temple (with an explicit "change owner" operation), or does one organization own everything and temples are just places? *Default: one organization owns; record "home temple" as an optional attribute.* [B, C]
2. **Cross-site transfers.** When goods move between temples, is a one-step transfer enough, or must the receiving side confirm (in-transit state)? *Default: one-step now; in-transit designed for later.* [C]
3. **Lending.** Who borrows (other temples, members, outside groups)? Immediate checkout, checkout with due date, or date-window reservations? Free-text borrower or managed borrower list? *Default: managed borrower list, checkout with optional due date, no reservations yet.* [B, C]
4. **Sets and kits.** Are costume sets lent/counted as one unit, as independent pieces, or as kits whose pieces are checked on return? *Default: independent pieces; kits deferred.* [C]
5. **Repairs.** When something goes out for repair, do you need to track who has it and when it is due back? *Default (revised after P1R1-17): record damage and repair outcomes; off-site custody "at repairer" only if you have real off-site repair cases.* [B]
6. **Counting.** During a count, can other movements continue (with a recheck before confirming), or should counted locations be frozen? Record a count where everything matched? *Default: no freeze, baseline recheck (current behavior); record matched counts as a count session with no adjustment.* [C]
7. **Initial counting.** Do rooms switch from initial counting to normal transactions individually, or all together? *Default: per room.* [B]
8. **Expiry.** Suggest earliest-expiring batch first (FEFO), enforce it for some categories, or leave manual? Which operations may handle expired stock (receive donated expired goods, dispose)? *Default: suggest FEFO; expired stock may be received (flagged) and disposed, not issued without confirmation.* [C]
9. **Backdating.** How far back may an operation be dated, and by whom? Do disposals or count adjustments need a second approver? *Default: you may backdate within the current month; no second approver while you are the sole operator.* [C, D-006]
10. **Donations and value.** Record donor identity at intake? Need monetary values (insurance, donor receipts, accounting), or quantities only? *Default: optional donor reference; quantities only, optional declared value field.* [C]

26. **Backdating across counts.** May an operation be dated before the latest count of that location (requires a defined rule, see C §backdating), only within an open period after it, or must late discoveries be entered as current-time corrections? *Default: no backdating before the latest confirmed count of that location; correct with a current-time adjustment instead.* Also: may an event dated before a later count be **cancelled or amended**? *Default: no — post a dated correction after the count instead, linked to the original.* [A, C, P1R1-02]
27. **Initial-count replacement.** After commissioning, is "replace a room's opening counts" still needed, or is it a one-time commissioning tool that is then switched off? *Default: commissioning-only; afterwards counts post adjustments.* [A]

## 2. Scope of the first release
11. **Phone workflows.** Which tasks must be completable on a phone at launch (lookup, scan, count, receive, issue, transfer, lend/return, photo)? *Default: all except bulk import and exports.* [B]
12. **Printing.** Keep record/report printing only, or add barcode/QR label printing (which printer and label stock)? *Default: records/reports at launch; labels designed for later.* [B, F]
13. **Image capture.** Standard file/image picker, or a dedicated in-app camera? Which phone model(s) to test? *Default: standard picker; test on your iPhone.* [F]
14. **Capture.** Keep Kufang Capture separate with a reviewed ZIP import, or also an authorized pull from Capture? *Default: ZIP import first.* [B]

28. **Admin surface.** ERPNext Desk lets you edit any record generically. Do you need a generic admin editor, a focused admin area (items, locations, users, settings), or nothing beyond the app plus a read-only legacy archive? Which history (versions, comments, attachments) must stay searchable? *Default: focused admin area; legacy history read-only.* [A]

## 3. Technology and operations
15. ✅ **Answered → D-008: allow a pre-1.0 beta if it passes every prototype test.** ~~**Framework maturity.** Production only on a framework with a published stable support policy (Laravel PHP), or allow a pre-1.0 beta (Laravel Rust) if it passes every prototype test? *Default: stable policy required; Rust still prototyped.* [D]~~
16. ✅ **Answered → D-007: password + optional TOTP; passkeys optional.** ~~**Login.** Password sessions with optional TOTP at launch, or passkeys required? *Default: password + optional TOTP.* [D]~~
17. ✅ **Answered → D-009: include peaks and multiple users; don't plan only for one person.** ~~**Performance budget.** Size for normal single-operator use only, or also an import + report peak at the same time? *Default: include the peak.* [D]~~
18. **Component licensing.** MIT-only libraries, or would you consider a renewable paid license (PrimeVue 5)? *Default: MIT-only.* [F]
19. **Recovery targets.** Accept ≤15 min data loss and ≤2 h recovery? *Default: accept.* [H]
20. **File storage.** Local volume with off-host backups, or private object storage (S3/B2) from launch? *Default: local volume + off-host backup.* [H]

## 4. Migration and cutover
21. **Cutover host.** Temporary VPS for cutover, or run v2 beside ERPNext on the current production VPS after measuring headroom? *Default: beside ERPNext if measured headroom allows.* [H]
22. **History.** Opening balances + open loans + read-only archive (searchable export plus sealed ERPNext backup), or a live read-only ERPNext? *Default: export + sealed backup.* [I]
23. **Old costume loans.** Keep pre-furniture loans as history only, or verify selected ones against current physical custody and import as open? *Default: you tell us which are still out.* [I]
24. **Labels and codes.** Which identifiers are physically printed on items/locations and must scan unchanged? Should old item codes/barcodes keep working as aliases after a code change? Have you ever needed to merge two catalog items into one? *Default: aliases yes; merge deferred.* [I, P1R1-08]
25. **Freeze window.** How long can inventory writes pause during cutover? *Default: one day.* [I]
