# P3a contract results

**Verified.** PostgreSQL server version 180007.

| Passed | Failed | Skipped | Allowed | Denied | Assertions | Retries | Reconciliation failures |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 53 | 0 | 3 | 4615 | 795 | 34162 | 5 | 0 |

| Requirement | Passed cases | Failed cases | Skipped cases |
| --- | --- | --- | --- |
| INV-01 | split-lot-concurrent-issue, opposite-transfer, matched-blank-and-zero-counts, effective-and-recorded-history, current-read-server-cutoff, fixed-model-trace, seeded-model-histories, seeded-custody-and-count-histories, historical-and-gross-prefixes, database-detected-deadlock, projection-rebuild |  |  |
| INV-02 | split-lot-concurrent-issue, reversal-dependencies, fixed-model-trace, seeded-model-histories, historical-and-gross-prefixes, projection-rebuild |  |  |
| INV-03 | serial-checkout-race, serial-count-identity, confirm-count-custody-conflict, scan-catalog-and-custody, seeded-custody-and-count-histories, commissioning-complete-target, open-loan-recovery, recovery-unit-visibility, concurrent-return-recovery, recorded-loss-recovery, reversed-physical-loss-rediscovery, projection-rebuild |  |  |
| INV-04 | nul-and-same-place-wire, receipt-identity, interrupted-ledger-effect, retry-exhaustion-and-terminated-writer, retirement-and-rollback, opposite-transfer, multi-borrower-and-damage, serial-checkout-race, retired-item-line-precedence, atomic-thousand-line-receipt, fixed-model-trace, seeded-model-histories, commissioning-complete-target, commissioning-closure-race, settlement-remainder-race, bulk-and-transfer-overlap, database-detected-deadlock, projection-rebuild |  |  |
| INV-05 | nul-and-same-place-wire, retirement-and-rollback, atomic-thousand-line-receipt, scope-and-cross-temple-traces, commissioning-active-history, commissioning-closure-race, projection-rebuild |  |  |
| INV-06 | frozen-digests, wire-goldens, transport-and-bindings, site-instant-floor, nul-and-same-place-wire, receipt-identity, interrupted-ledger-effect, retry-exhaustion-and-terminated-writer, opposite-transfer, reversal-dependencies, unconfigured-entry-unit, retired-item-line-precedence, atomic-thousand-line-receipt, fixed-model-trace, commissioning-complete-target, commissioning-closure-race, bulk-and-transfer-overlap, database-detected-deadlock, open-loan-recovery, recorded-loss-recovery, reversed-physical-loss-rediscovery |  |  |
| INV-07 | count-boundary-and-provenance, count-correction-immutability, loan-only-inverse-authorization, reversal-dependencies, multi-borrower-and-damage, conversion-and-aliases, seeded-custody-and-count-histories, empty-opening-provenance-scope, nonstorable-opening-provenance-scope, reversed-physical-loss-rediscovery, projection-rebuild |  |  |
| INV-08 | frozen-digests, wire-goldens, site-instant-floor, count-with-movement, count-boundary-and-provenance, count-correction-immutability, serial-count-identity, confirm-count-custody-conflict, count-clock-clamp, matched-blank-and-zero-counts, fixed-model-trace, seeded-custody-and-count-histories, reversed-physical-loss-rediscovery, projection-rebuild |  |  |
| INV-09 | wire-goldens, count-correction-immutability, serial-count-identity, confirm-count-custody-conflict, matched-blank-and-zero-counts, fixed-model-trace, seeded-custody-and-count-histories, projection-rebuild |  |  |
| INV-10 | transport-and-bindings, site-instant-floor, count-with-movement, count-boundary-and-provenance, expiry-and-fefo, catalog-lot-and-serial-wire, count-clock-clamp, effective-and-recorded-history, current-read-server-cutoff, seeded-model-histories, seeded-custody-and-count-histories, historical-and-gross-prefixes, projection-rebuild |  |  |
| INV-11 | wire-goldens, site-instant-floor, count-with-movement, count-boundary-and-provenance, count-clock-clamp, matched-blank-and-zero-counts, effective-and-recorded-history, current-read-server-cutoff, seeded-model-histories, seeded-custody-and-count-histories, historical-and-gross-prefixes, open-loan-recovery, recorded-loss-recovery, reversed-physical-loss-rediscovery, projection-rebuild |  |  |
| INV-12 | transport-and-bindings, nul-and-same-place-wire, conversion-and-aliases, unconfigured-entry-unit, retired-item-line-precedence, seeded-model-histories, projection-rebuild |  |  |
| INV-13 | loan-only-inverse-authorization, reversal-dependencies, multi-borrower-and-damage, borrower-and-donor-eligibility, serial-checkout-race, scope-and-cross-temple-traces, seeded-custody-and-count-histories, settlement-remainder-race, open-loan-recovery, recovery-unit-visibility, concurrent-return-recovery, recorded-loss-recovery, reversed-physical-loss-rediscovery, projection-rebuild |  |  |
| INV-14 | split-lot-concurrent-issue, multi-borrower-and-damage, expiry-and-fefo, catalog-lot-and-serial-wire, effective-and-recorded-history, historical-and-gross-prefixes, projection-rebuild |  |  |
| INV-15 | frozen-digests, wire-goldens, transport-and-bindings, site-instant-floor, nul-and-same-place-wire, receipt-identity, count-correction-immutability, loan-only-inverse-authorization, borrower-and-donor-eligibility, catalog-lot-and-serial-wire, conversion-and-aliases, scope-and-cross-temple-traces, scan-catalog-and-custody, closest-grant-and-global-fallback, empty-opening-provenance-scope, nonstorable-opening-provenance-scope, open-loan-recovery, recovery-unit-visibility, recorded-loss-recovery, reversed-physical-loss-rediscovery |  |  |
| INV-18 | interrupted-ledger-effect |  | durable-media-and-WAL-restore |
| INV-20 | receipt-identity, interrupted-ledger-effect, retry-exhaustion-and-terminated-writer, split-lot-concurrent-issue, retirement-and-rollback, opposite-transfer, count-with-movement, serial-checkout-race, atomic-thousand-line-receipt, commissioning-closure-race, settlement-remainder-race, bulk-and-transfer-overlap, database-detected-deadlock, concurrent-return-recovery |  |  |
| INV-21 | wire-goldens, commissioning-complete-target, commissioning-active-history, empty-opening-provenance-scope, nonstorable-opening-provenance-scope, commissioning-closure-race, legacy-running-balance |  |  |
| INV-22 | retirement-and-rollback, serial-count-identity, catalog-lot-and-serial-wire, conversion-and-aliases, retired-item-line-precedence, scope-and-cross-temple-traces, scan-catalog-and-custody |  |  |
| ADV-01 | receipt-identity |  |  |
| ADV-02 | interrupted-ledger-effect, retry-exhaustion-and-terminated-writer |  | durable-media-and-WAL-restore |
| ADV-03 | split-lot-concurrent-issue |  |  |
| ADV-04 | retirement-and-rollback |  |  |
| ADV-05 | opposite-transfer |  |  |
| ADV-06 | count-with-movement |  |  |
| ADV-07 | count-boundary-and-provenance, count-correction-immutability |  |  |
| ADV-08 | loan-only-inverse-authorization, reversal-dependencies |  |  |
| ADV-09 | multi-borrower-and-damage, borrower-and-donor-eligibility |  |  |
| ADV-10 | serial-checkout-race |  |  |
| ADV-11 | serial-count-identity, confirm-count-custody-conflict |  |  |
| ADV-12 | expiry-and-fefo |  |  |
| ADV-13 | conversion-and-aliases, unconfigured-entry-unit, retired-item-line-precedence |  |  |
| ADV-14 | atomic-thousand-line-receipt |  |  |
| ADV-15 | wire-goldens, commissioning-complete-target |  | durable-media-and-WAL-restore |
| ADV-18 | loan-only-inverse-authorization, scope-and-cross-temple-traces, scan-catalog-and-custody |  | draft-report-and-private-file-branches |
| ADV-22 | matched-blank-and-zero-counts |  |  |
| ADV-23 | effective-and-recorded-history, current-read-server-cutoff |  | draft-report-and-private-file-branches |
| ADV-24 | fixed-model-trace, seeded-model-histories, seeded-custody-and-count-histories |  |  |
| ADV-25 | commissioning-complete-target, commissioning-active-history, empty-opening-provenance-scope, nonstorable-opening-provenance-scope, commissioning-closure-race |  |  |
| ADV-26 | settlement-remainder-race |  |  |
| ADV-27 | scope-and-cross-temple-traces |  |  |
| ADV-28 | historical-and-gross-prefixes |  |  |
| ADV-30 | bulk-and-transfer-overlap, database-detected-deadlock |  | draft-report-and-private-file-branches |
| ADV-31 | open-loan-recovery, recovery-unit-visibility, concurrent-return-recovery |  |  |
| ADV-32 | recorded-loss-recovery, reversed-physical-loss-rediscovery |  |  |

## Case details

- **Passed** frozen-digests — 88 assertions, 0 allowed, 0 denied (0.007 s)
- **Passed** wire-goldens — 87 assertions, 9 allowed, 5 denied (0.683 s)
- **Passed** transport-and-bindings — 184 assertions, 5 allowed, 22 denied (0.916 s)
- **Passed** site-instant-floor — 114 assertions, 5 allowed, 11 denied (0.494 s)
- **Passed** nul-and-same-place-wire — 81 assertions, 4 allowed, 7 denied (0.406 s)
- **Passed** receipt-identity — 72 assertions, 7 allowed, 5 denied (0.482 s)
- **Passed** interrupted-ledger-effect — 24 assertions, 3 allowed, 1 denied (0.274 s)
- **Passed** retry-exhaustion-and-terminated-writer — 96 assertions, 10 allowed, 2 denied (0.667 s)
- **Passed** split-lot-concurrent-issue — 59 assertions, 10 allowed, 2 denied (0.497 s)
- **Passed** retirement-and-rollback — 71 assertions, 10 allowed, 4 denied (0.559 s)
- **Passed** opposite-transfer — 75 assertions, 15 allowed, 0 denied (0.627 s)
- **Passed** count-with-movement — 111 assertions, 21 allowed, 3 denied (1.225 s)
- **Passed** count-boundary-and-provenance — 64 assertions, 7 allowed, 2 denied (0.475 s)
- **Passed** count-correction-immutability — 157 assertions, 10 allowed, 12 denied (1.074 s)
- **Passed** loan-only-inverse-authorization — 76 assertions, 9 allowed, 2 denied (0.476 s)
- **Passed** reversal-dependencies — 87 assertions, 11 allowed, 3 denied (0.627 s)
- **Passed** multi-borrower-and-damage — 110 assertions, 14 allowed, 8 denied (1.099 s)
- **Passed** borrower-and-donor-eligibility — 48 assertions, 4 allowed, 5 denied (0.461 s)
- **Passed** serial-checkout-race — 62 assertions, 11 allowed, 2 denied (0.643 s)
- **Passed** serial-count-identity — 101 assertions, 11 allowed, 5 denied (0.853 s)
- **Passed** confirm-count-custody-conflict — 49 assertions, 6 allowed, 1 denied (0.358 s)
- **Passed** expiry-and-fefo — 88 assertions, 15 allowed, 4 denied (0.885 s)
- **Passed** catalog-lot-and-serial-wire — 56 assertions, 9 allowed, 3 denied (0.473 s)
- **Passed** conversion-and-aliases — 155 assertions, 19 allowed, 8 denied (1.164 s)
- **Passed** unconfigured-entry-unit — 28 assertions, 1 allowed, 2 denied (0.198 s)
- **Passed** retired-item-line-precedence — 95 assertions, 6 allowed, 6 denied (0.764 s)
- **Passed** atomic-thousand-line-receipt — 63 assertions, 9 allowed, 2 denied (6.977 s)
- **Passed** scope-and-cross-temple-traces — 120 assertions, 15 allowed, 11 denied (1.044 s)
- **Passed** scan-catalog-and-custody — 68 assertions, 9 allowed, 6 denied (0.353 s)
- **Passed** closest-grant-and-global-fallback — 25 assertions, 6 allowed, 1 denied (0.174 s)
- **Passed** count-clock-clamp — 27 assertions, 3 allowed, 1 denied (0.305 s)
- **Passed** matched-blank-and-zero-counts — 119 assertions, 16 allowed, 6 denied (1.549 s)
- **Passed** effective-and-recorded-history — 98 assertions, 16 allowed, 2 denied (0.770 s)
- **Passed** current-read-server-cutoff — 51 assertions, 10 allowed, 0 denied (0.234 s)
- **Passed** fixed-model-trace — 44 assertions, 7 allowed, 1 denied (0.661 s)
- **Passed** seeded-model-histories — 23187 assertions, 2794 allowed, 571 denied (165.039 s)
- **Passed** seeded-custody-and-count-histories — 6937 assertions, 1352 allowed, 16 denied (37.620 s)
- **Passed** commissioning-complete-target — 101 assertions, 8 allowed, 5 denied (1.694 s)
- **Passed** commissioning-active-history — 8 assertions, 0 allowed, 1 denied (0.241 s)
- **Passed** empty-opening-provenance-scope — 64 assertions, 6 allowed, 2 denied (0.750 s)
- **Passed** nonstorable-opening-provenance-scope — 55 assertions, 4 allowed, 3 denied (0.645 s)
- **Passed** commissioning-closure-race — 77 assertions, 14 allowed, 3 denied (1.014 s)
- **Passed** settlement-remainder-race — 80 assertions, 16 allowed, 2 denied (0.836 s)
- **Passed** historical-and-gross-prefixes — 33 assertions, 6 allowed, 2 denied (0.719 s)
- **Passed** bulk-and-transfer-overlap — 80 assertions, 12 allowed, 0 denied (10.889 s)
- **Passed** database-detected-deadlock — 46 assertions, 5 allowed, 0 denied (2.364 s)
- **Passed** open-loan-recovery — 186 assertions, 21 allowed, 13 denied (7.104 s)
- **Passed** recovery-unit-visibility — 41 assertions, 5 allowed, 2 denied (1.010 s)
- **Passed** concurrent-return-recovery — 56 assertions, 10 allowed, 2 denied (0.544 s)
- **Passed** recorded-loss-recovery — 186 assertions, 22 allowed, 12 denied (6.690 s)
- **Passed** reversed-physical-loss-rediscovery — 166 assertions, 17 allowed, 6 denied (3.834 s)
- **Passed** legacy-running-balance — 5 assertions, 0 allowed, 0 denied (0.000 s)
- **Passed** projection-rebuild — 1 assertions, 0 allowed, 0 denied (0.170 s)
- **Skipped** durable-media-and-WAL-restore — P3b/P3c publish required evidence and verify physical WAL/media cutoffs. P3a covers the ledger checkpoints.
- **Skipped** draft-report-and-private-file-branches — P3b owns draft authorization, saved reports, and private files. P3c owns the timed backup/receipt peak.
- **Skipped** approval-upload-draft-report-http-vectors — P3b HTTP scope. P3a hashes the frozen request and basis vectors offline.

## Commissioning evidence digests

| Fixture | Basis revision | Before SHA-256 | Target SHA-256 |
| --- | ---: | --- | --- |
| wire-goldens | 0 | 4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945 | 4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945 |
| commissioning-complete-target | 0 | 4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945 | 018dd998b7b8e56448b6f4e333e2a89c8bbac10bc000b5988699528e62ec3c31 |
| commissioning-complete-target | 1 | 018dd998b7b8e56448b6f4e333e2a89c8bbac10bc000b5988699528e62ec3c31 | 3840543196a7646faeed643edeb8a349fa7b0712d53206d6954d3eb2ac15b3de |
| commissioning-complete-target | 2 | 3840543196a7646faeed643edeb8a349fa7b0712d53206d6954d3eb2ac15b3de | 4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945 |
| commissioning-complete-target | 3 | 4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945 | 3840543196a7646faeed643edeb8a349fa7b0712d53206d6954d3eb2ac15b3de |
| empty-opening-provenance-scope | 0 | 4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945 | 4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945 |
| empty-opening-provenance-scope | 0 | 4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945 | 4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945 |
| nonstorable-opening-provenance-scope | 0 | 4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945 | 4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945 |
