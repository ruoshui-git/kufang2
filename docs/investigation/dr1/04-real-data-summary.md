# 04 · Real inventory synthesis

**Verified.** This is the public aggregate part of deliverable 4. The complete source-linked reports, dataset, and owner review queue are in the private uploads branch `research/dr1`, under `domain-research-dr1/`. See the [preservation plan](09-migration-and-preservation.md) and [owner research brief](00-owner-request.md#phase-4--investigate-actual-inventory-data).

## Source denominators

| Source | Verified counts and grain |
|---|---|
| Pinned Capture mirror | 68 collection JSON files (66 with entries), 797 item JSON files, and 1,054 distinct entry IDs. The 879 entries with no deletion marker include 20 in archived collections. Of 63 collections with undeleted entries, 60 are active and three archived. Of the 879 entries, 105 have null quantity. Evidence: enumerate capture collection and item JSON files, distinguish collection status from entry deletion, and count unique entry IDs and null quantities. |
| Uploads register | 895 rows, including 809 distinct Capture entry IDs and 86 “no Capture source” rows. Status counts are 671 imported, 70 excluded, 63 deferred, five photo supplements and 86 without Capture source. The 640 distinct populated Item codes match the latest catalog code set with zero differences. Evidence: count `状态`, distinct nonempty `entry_id` and `Item 编号` in private `register/kufang-register.csv` and compare to catalog `items[].item_code`. |
| Restored production copies | November 11: 138 item masters, 145 positive item/warehouse Bins, three batch-enabled items and seven lot records. December 4: 559 item masters, 655 positive bins, four batch-enabled items and six lot records. Every item was stock-enabled. Both copies returned zero serial-enabled Items, fixed-asset Items, Serial No, Asset, Product Bundle and Item Alternative documents. Evidence: aggregate `SELECT COUNT(*)` on `tabItem` (with `is_stock_item`, `has_batch_no`, `has_serial_no`, `is_fixed_asset` flags), `tabBin WHERE actual_qty > 0`, `tabBatch`, `tabSerial No`, `tabAsset`, `tabProduct Bundle` and `tabItem Alternative`. Both were queried on the local restored copy with read-only SQL. [Prior root comparison](../ROOT-NOTES.md#rn-03-current-production-shape-2026-12-04). |
| Catalog before and after the December 7 batch | 559 → 640 Item codes, 538 → 620 with at least one positive balance, and 655 → 737 positive Item/warehouse rows. 81 new codes and zero removed. The new electronics category contains 15 Items, eight new and seven moved from an existing category. The 81 additions span six categories. Evidence: compare `items[].item_code`, category and `balances[].qty > 0` in the private 2026-12-07 and 2026-12-08 catalog exports, and read the private December 7 batch report, lines 4–14. |

**Recommendation.** Use these denominators for their distinct grains. A Capture entry may be uncounted, archived, deleted, newly edited or repeated as an observation in the same room. A blank cannot establish deliberate reference treatment. An Item count can cover several physical objects and places. In particular, the absence of native serial records in the restored DB says how equipment was recorded there. It gives no evidence that any equipment lacks a label or manufacturer serial. [Capture audit](03-existing-audit.md#capture-and-uploads-handoff), [migration](09-migration-and-preservation.md#legacy-to-v2-mappings).

## Patterns and implications

**Verified.** The electronics slice inspected all 54 active entries in the three primary Capture collections. Forty-four entries carried explicit labels for eight collection-local sets. The slice made a cross-temple text sweep and hash-verified 315 distinct in-scope originals across 355 photo references. It found documented computer/projector configurations, several exact equipment-model and refill relationships, and incomplete mappings from those documented models to current catalog Items. One published holder product groups fixtures from multiple makers, so its aggregate stock does not establish a common compatible refill. The label-printer sweep produced no positive exact model match in the reviewed text/OCR evidence. Evidence: private `electronics.md` sections “Pinned evidence and coverage,” “All three electronics collections,” “Printer equipment, toner and drum” and “Dispensers and supplies across both temples.”

**Verified.** The focused dispenser subset totals 29 fixtures across nine enabled published Items. An additional previously managed Item is disabled at zero. The source distinguishes observed installed or opened refills, published quantities, and manufacturer-listed options. A family-level match still needs the device SKU where variants differ. Evidence: private `electronics.md` section “Dispensers and supplies across both temples.”

**Verified.** The non-electronics slice found seven current statue/base associations backed by reviewed legacy links, plus evidence for a historical pairing after separation and an uncertain reassignment. Several counted-as-one products have documented components or packaging without independent holdings, including fixed connected assemblies and a physical set with surplus parts counted separately. The source facts establish those product-level and historical claims. Exact new unit identities remain open. Evidence: private `other.md` sections “Sacred objects and physical identity” and “Accessories, sets and replacement evidence.”

**Verified.** The archive records a historical management withdrawal submitted as a 22-line Material Issue with an explicit no-longer-tracked reason. The dataset preserves 21 of the 22 source lines. The non-electronics slice contributes 20 of those, including expiry allocation and count/unit discrepancies. These are lines of one historical operation. The current catalog and prior production copy each reflect their own later state. Evidence: private `other.md` section “Quantity, provenance and scope rules,” and its exact archive links.

**Verified.** The non-electronics section distinguishes deliberately untracked, awaiting-count and undetermined dossiers. Shared observations include room or shelf photography and survey notes without a complete physical count. Scope-out notes and later product reuse can both be true without identifying the same physical instance. Evidence: private `other.md` sections “Location documentation and count intent” and “Quantity, provenance and scope rules.”

**Recommendation.** Review exact manufacturer models and supply variants in the electronics slice, watch for a prior Item reuse or mismapped label, and record model compatibility separately from a particular device's serial or purchase. A model inventory count and location are a join to current scoped holdings. Mixed-use stock descriptions and stale Camera/Caption evidence should stay unresolved until there is authoritative support. [Owner relationships](00-owner-request.md#d-structured-item-relationships), [private electronics report](#private-package).

**Recommendation.** Keep set composition, physical pairing and room placement independent. A computer configuration can describe replaced cords without inventing a unit for each one. A documented statue/base association needs identity evidence at the correct grain in order to preserve it across separate storage. Historical notes can be structured as reviewed assertions with their original source and limitations. [Audit of historical pairing decisions](03-existing-audit.md#capture-and-uploads-handoff), [domain rules](08-domain-model.md#proposed-schema-and-constraints).

**Recommendation.** Use an explicit review status for whether miscellaneous objects are intentionally untracked or still awaiting counting. Promote a selected physical object to managed inventory with a separately approved scope record and exact origin. Preserve the other uncounted objects in their dossier. [Owner location and scope proposals](00-owner-request.md#b-location-documentation), [workflow and roles](07-ui-ux.md), [scope architecture](08-domain-model.md#transactions-history-and-availability).

## Private package

**Verified.** The offline validator reports 170 records with zero errors across the two research slices. The status describes each claim at its cited grain. A confirmed configuration can be a documented whole-unit product or observed assembly, so the set count does not measure active v2 sets. Confirmed historical scope effects are evidence records. The queue contains 136 records with an open question or identity mapping to review, including proposed and confirmed-at-source findings. Nine confirmed-at-source note relations map to three equipment Items and stay on hold for model/variant or duplicate review. The dry run returns zero eligible edits and two clearly labelled hypothetical notes. The integration merged three overlapping location records with identical Capture anchors and intent, retaining both slices’ evidence and a draft-ID crosswalk. See the private `REAL-DATA.md`, `validation.tsv`, `REVIEW-QUEUE.md` and `note-proposals.diff`.

| Record kind | Confirmed by source | Proposed | Rejected | Total |
|---|---:|---:|---:|---:|
| Location records | 22 | 18 | 0 | 40 |
| Model facts | 21 | 1 | 0 | 22 |
| Relationships | 33 | 24 | 3 | 60 |
| Scope changes | 21 | 8 | 0 | 29 |
| Sets | 18 | 1 | 0 | 19 |
| **Total** | **115** | **52** | **3** | **170** |

| Deliverable | Private path within `domain-research-dr1/` |
|---|---|
| Owner decisions for the pilot | `OWNER-BRIEF.md` |
| 4 · Full field report and withdrawal dispositions | `REAL-DATA.md`, `electronics.md`, `other.md`, `historical-withdrawal-dispositions.json` |
| 5 · Structured dataset | `README.md`, `dataset.schema.json`, `electronics.json`, `other.json`, `alias-manifest.json`, `validate_dataset.py`, `test_validate_dataset.py`, `validation.tsv` |
| 6 · Review queue | `REVIEW-QUEUE.md` |
| 9 · Import rehearsal | `import-dry-run.py`, `import-dry-run.json` |
| Optional · Note proposals and diff | `propose_notes.py`, `note-proposals.json`, `note-proposals.diff` |
| 7 · Workflow prototype | `mockups/index.html` |

**Verified.** The design implications and metadata above use local reads. Model/identity confirmations remain source claims until reviewed at their stated grain. Manufacturer sources can establish what equipment accepts, and current operations require an authorized current basis. [Evidence limits](03-existing-audit.md), [public and private boundary](../../project/briefs/DR1-orchestrator.md#deliverables-file-layout-adjust-names-if-needed-keep-the-numbering).
