# Kufang v2 owner handoff draft

**Verified.** D-046 delegated the R1 build and implementation decisions to root for owner review at handoff. D-055 expanded staging authority and kept production paused. This is the review index through D-073. The decision log is authoritative. The build and test baseline is recorded in [Project state](PROJECT_STATE.md) and [Results](../../kufang/RESULTS.md). [D-046](DECISIONS.md#L314) · [D-055](DECISIONS.md#L401) · [D-072](DECISIONS.md#L639)

| Verified decision | Owner review |
| --- | --- |
| [D-047](DECISIONS.md#L325) | Baseline replay visibility and conflict rules, JSON media type, count/worker precedence, custody filtering and read-side item visibility. Read with D-049, D-051 and D-057. |
| [D-048](DECISIONS.md#L338) | Laravel/PHP modular monolith, PostgreSQL queue/session/cache, Vue/Inertia/Nuxt UI, frozen API and milestone gates. |
| [D-049](DECISIONS.md#L351) | Count-confirm stage 5 checks pending status, scope revision and submitted digest in that order. |
| [D-050](DECISIONS.md#L362) | Initial custody-only visibility correction. D-051 superseded its details. |
| [D-051](DECISIONS.md#L368) | One D-028 tracked-unit predicate for custody, open loan origin, last custody for terminal units and catalog access for never-stocked units. |
| [D-052](DECISIONS.md#L381) | Exact-version MPL-2.0 build/test exceptions for axe and lightningcss with no served implementation, plus the exact vaul-vue MIT metadata override. |
| [D-053](DECISIONS.md#L391) | Explicit unit filters are scoped at request or replay. Report generation and downloads keep the frozen leaf rechecks. |
| [D-054](DECISIONS.md#L397) | Unexpected failures use the generic private `INTERNAL` envelope and request ID. |
| [D-055](DECISIONS.md#L401) | Owner grants staging authority. Root chooses separate Compose behind shared Traefik, retains the ERPNext staging route, adds the parallel uploads path and moves intake ahead of operations. |
| [D-056](DECISIONS.md#L416) | Composer, Pint, Larastan and Pest stay. Mago remains under review. |
| [D-057](DECISIONS.md#L435) | A lost captured session ends queued work with `UNAUTHENTICATED`. Stale source remains first and lost scope or grants gives `FORBIDDEN`. |
| [D-058](DECISIONS.md#L441) | M2 live opening, scoped scan candidates, scoped place and global people grants, safe deletion, attribution, operator-only account lifecycle, query names and authorization after place moves. |
| [D-059](DECISIONS.md#L454) | First-admin creation is atomic, audited and restricted to an empty account table. |
| [D-060](DECISIONS.md#L467) | Whole-grant document visibility, concrete saved destinations, legacy place code refusal and M2 scan/picker fixes. |
| [D-061](DECISIONS.md#L474) | Receipt item/serial scans stage a separate base-unit line. Scans bind stable targets and destination modes. Undo, manual lot merge and pending-save rules apply. |
| [D-062](DECISIONS.md#L490) | Editor lock through navigation, revision-bound async work, visible camera lifecycle, explicit merges and cancellation messages. M2 review loop bound. |
| [D-063](DECISIONS.md#L501) | Commissioning serials and source timing, offline legacy projection, bounded intake WebP/PDF and retained evidence, and the staging attestation model with a pre-cutover reviewer revisit. |
| [D-064](DECISIONS.md#L523) | Explicit reviewed commissioning flag resolution and separate local rehearsal and staging approval authority. |
| [D-065](DECISIONS.md#L535) | Repopulate the current register snapshot, keep older batches as provenance, approve explained gaps, reconcile and prove zero-write exact replay. |
| [D-066](DECISIONS.md#L557) | M5 review boundary and transfer of fail-closed snapshot-builder edges to M6. |
| [D-067](DECISIONS.md#L565) | Native count clock, draft versioning, retained receipt signed copies, native distinct approval for adjustment, and live-room flags left pending. |
| [D-068](DECISIONS.md#L580) | M3 review loop boundary and conditions for blocking versus M6 triage. |
| [D-069](DECISIONS.md#L588) | Indefinite evidence pins, limited detach and guarded reclamation, XLSX decimal precision, optional M4 PDF/text, inbox suppression for own postings and opt-in event push. |
| [D-070](DECISIONS.md#L596) | M4 to M3 after M4 writes needs the matching pre-M4 image, database and media set. |
| [D-071](DECISIONS.md#L601) | M4 review fixes, export time/memory budgets, safer downgrade guard and backlog boundary. |
| [D-072](DECISIONS.md#L610) | M6 release scope, deferred drills, staging plan, off-host target owner decision and handoff. |
| [D-073](DECISIONS.md#L645) | Provisional load thresholds adopted as gates, guarded 35-day reclamation, actual V1/V2 transition, checkpoint/scale bounds, internal status and required edge network. |

## Owner decisions and verification still needed

- **Recommendation · D-063 M5-04 revisit.** Before production cutover, choose an independently authenticated uploads reviewer or a signed approval artifact binding the exact normalized review digest, skips and source. Define its authorization, issuance and verification and record the decision before enabling production intake. Keep native second approval for operations that require it. Assign the decision its eventual ID in the owner-maintained log. [D-063](DECISIONS.md#L501) · [D-067](DECISIONS.md#L565)
- **Recommendation.** Name an off-host backup target and provision its credentials privately. Ask root to verify restore of matched DB and private media from that target and record host-loss recovery timing against REQ-OPS-02/03. [D-072](DECISIONS.md#L628) · [M6 §A](contracts/M6.md#a--backup-watermark-and-recovery)
- **Verified.** Project state records real closed-app Web Push and the iPhone photo picker as owner-device checks. [Project state](PROJECT_STATE.md#L58)
- **Recommendation.** Review integrated M6 evidence before root deploys and performs the scratch recovery check. Review and separately resume cutover only when the production prerequisites are met. [M6 exit gate](briefs/M6-orchestrator.md#exit-gate) · [Paused cutover draft](../ops/cutover-runbook.md)
