# DR1 owner request (verbatim, 2026-12-12)

This is the owner's request that started milestone DR1, kept verbatim as the source of truth for scope.
The owner also authorized a fresh pull of Capture data for this investigation (root pulled it:
kufang-uploads tag `capture-20261212T181824Z`).

---

# Kufang v2 — Product, Architecture and Real-World Data Investigation

## Objective

Conduct a comprehensive investigation to inform the design and implementation of Kufang v2, a custom inventory, property and equipment management application for our two temples.

The current production application uses ERPNext/Frappe as its backend. Kufang v2 is under development as a custom application. Kufang Capture is used for physical inventory collection, and the local `kufang-uploads` project contains inventory exports, photographs, processing instructions, historical decisions and import preparation work.

We have recently developed several new product and architecture proposals based on actual physical inventory work. These proposals are not finalized. Your responsibility is to independently investigate, challenge, validate and refine them using existing software, current implementations and real inventory data.

Do not assume that our proposed architecture is necessarily correct.

## Phase 1 — Discover the existing ecosystem

Locate and inspect all relevant local projects and available documentation:

- Current Kufang production application and frontend.
- Existing ERPNext/Frappe integration and customizations.
- Kufang v2 source code, schema, dependencies and development status.
- Kufang Capture source code, data structures and export mechanisms.
- `kufang-uploads`, including historical processing instructions, raw data, decisions, import packages and item mappings.
- Existing architecture documents, specifications and agent instructions.

Determine which functionality is implemented by Kufang itself and which is provided by ERPNext.

Investigate actual production data using existing authorized access mechanisms where available. Prefer read-only access during the investigation. Do not expose credentials, copy secrets into reports or modify production data.

Produce an inventory of existing functionality, dependencies, reusable components, architectural limitations, migration risks and unfinished v2 work.

## Phase 2 — External software investigation

Investigate relevant existing inventory, asset and equipment management solutions.

Potential starting points include ERPNext, Odoo, Rentman, Cheqroom, GLPI, Snipe-IT, InvenTree, Part-DB, Sortly and Homebox. Expand or narrow this list according to relevance.

Prefer official documentation, actual demonstrations, public source code, database migrations, tests and implementation details over marketing descriptions.

Investigate:

- Item master versus individual asset identity.
- Quantity, batch, serial and reference-based tracking.
- Physical location hierarchy and organizational ownership.
- Inventory ledgers, reconciliation, reversal and correction mechanisms.
- Dynamic equipment sets, physical combinations and kits.
- Set creation, membership adjustment, disbanding and historical accountability.
- Stock allocation, reservations and availability.
- Group lending and transfer operations.
- Equipment compatibility, replacement parts and consumables.
- Model-level and individual-object relationships.
- Lightweight documentation of untracked property.
- Mobile inventory collection and efficient editing workflows.
- Search, photographs, permissions and operation history.

Distinguish verified functionality from assumptions. Record source URLs, relevant software versions and evidence. Where feasible, inspect implementation details.

Do not merely confirm our existing research. Identify better alternatives, contradictions and relevant shortcomings.

## Phase 3 — Evaluate our current design proposals

### A. Item tracking

We currently envision four user-facing tracking methods:

1. Stock — quantity-based inventory.
2. Batch — quantity-based inventory with lot and expiration information.
3. Asset — individually identifiable physical objects.
4. Reference — recognizable items with known locations but no maintained quantities.

Investigate whether these should be mutually exclusive tracking modes or different combinations of underlying tracking dimensions.

### B. Location documentation

Not all physical objects warrant item master entries.

We want to support location records (空间档案) that contain photographs, descriptions and placement information for miscellaneous objects, entire shelves, cabinets and other collections of untracked property.

These records should share the same physical location hierarchy as tracked inventory and assets.

A location record should not require an item master entry, item code, quantity or stock transaction.

Distinguish deliberately untracked property from property awaiting physical counting.

### C. Dynamic equipment sets

Our equipment sets are generally unique configurations rather than standardized kits.

Examples include a desktop computer, monitor, power cables, video cable and peripherals; or a projector, remote control, cables and carrying case.

Each set may have a different composition. Sets may be created, modified or disbanded frequently.

Proposed requirements:

- No mandatory set templates.
- Existing assets and quantity-tracked items retain independent identities.
- Sets must not duplicate inventory balances.
- Support allocation of quantities to sets without treating allocation as consumption.
- Investigate how inexpensive or untracked accessories should be represented.
- Explicit composition adjustment workflow rather than unrestricted inline editing.
- Preserve meaningful history of additions, removals, replacements and quantity changes.
- Creating or disbanding a set must not itself create or destroy inventory.
- Support future group transfer, lending and verification workflows.
- Investigate exclusive membership versus non-exclusive grouping.
- Avoid unnecessary operator workload.

Determine the most appropriate transaction, allocation and history model.

### D. Structured item relationships

Support relationships independently from set membership.

Examples:

- Printer models and compatible toner cartridges or drums.
- Paper towel dispensers and compatible paper products.
- Label printers and compatible ribbons or labels.
- 佛像 and their dedicated 佛像底座.
- Equipment and compatible replacement parts.

Investigate model-level versus individual-object relationships, directional and reciprocal display labels, many-to-many compatibility, dedicated pairing constraints and relationship history.

For equipment consumables, users should be able to see compatible items, current available stock and storage locations.

Compatibility information should be recordable even for supplies that are not currently owned.

A dedicated relationship should remain valid when the two objects are stored separately or when an associated equipment set is disbanded.

### E. Changes in management scope

Previously untracked property may become formally tracked.

For example, one HDMI cable may be removed from a box of miscellaneous uncounted cables, registered as managed stock and assigned to a computer set.

Proposed operations:

- 纳入管理: register existing property without incorrectly reporting it as a new acquisition.
- 退出管理: deliberately remove property from active tracking without reporting it as disposed of or lost.
- Preserve historical identity and operation records where appropriate.
- Support combining registration and set assignment into a single user-facing workflow.
- Prevent duplicate registration of the same physical property.

Investigate how these operations should interact with inventory accounting, physical locations, asset identity and historical records.

### F. Accountability and transactions

One of the important advantages of ERPNext over simpler inventory software is that meaningful quantity changes cannot simply be made by editing an item's displayed quantity.

Preserve this principle in v2.

However, not every operation needs to become a stock transaction.

Investigate the separation between:

- Stock movements.
- Lending and custody changes.
- Condition changes.
- Reconciliation.
- Management scope changes.
- Set adjustments.
- Relationship changes.
- Ordinary metadata edits and audit logs.

The desired principle is to make changes easy to perform but impossible to make silently.

## Phase 4 — Investigate actual inventory data

Use local `kufang-uploads` data and, where needed, authorized access to current Kufang Capture exports.

Pay particular attention to the 第1寺院 electronic equipment collection (电子产品), as well as existing inventory from both temples.

Analyze photographs, original notes, collection entries, existing item mappings and historical decisions.

Identify actual examples of:

- Equipment sets and their component items.
- Printer and cartridge/drum compatibility.
- Other equipment and compatible supplies.
- 佛像 and corresponding 佛像底座.
- Dedicated accessories and replacement parts.
- Recognizable uncounted items.
- Miscellaneous groups suitable for location documentation.
- Items that challenge the proposed tracking model.
- Existing notes that encode relationships which should become structured data.

Do not infer confirmed set membership solely from proximity in photographs. Do not infer compatibility solely from appearance or storage location.

Verify exact equipment and consumable models against authoritative manufacturer documentation when necessary.

Preserve original Capture records and evidence. Reuse existing item definitions and identifiers where appropriate.

Produce a structured dataset of confirmed and proposed relationships, dynamic sets, location records and unresolved questions.

Where a physical object cannot yet be mapped to a production item or specific asset, preserve a stable source reference rather than inventing an item code.

Avoid duplicating records across repeated investigation runs.

## Phase 5 — Preserve data before v2 deployment

The current production application remains ERPNext-based, and v2 may not yet support the new relationship features.

Maintain newly discovered sets, relationships and location documentation in a version-controlled structured local dataset, preferably integrated into the existing `kufang-uploads` workflow.

Inspect existing project conventions before choosing the directory structure and file format.

Each record should preserve sufficient information for future migration, including:

- Stable local identifier.
- Original Capture collection and entry identifiers.
- Existing production item codes and physical asset identifiers where available.
- Relationship type or set membership.
- Relevant quantity and location information.
- Evidence and provenance.
- Verification status.
- Outstanding questions.
- Mapping and import status.

The dataset must remain usable even if the final v2 database design changes.

Consider preparing human-readable note updates for the current production application where confirmed information would be immediately useful to coworkers.

These updates should be optional, reviewable, non-destructive and reproducible from the structured dataset.

Do not directly write to production during this research phase. Generate a proposed update package or dry run instead.

Plan an idempotent future migration into v2, including identifier mapping, duplicate detection, validation and reporting of unresolved records.

## Phase 6 — UI/UX investigation

Investigate the current Kufang frontend, Capture interface and v2 implementation.

Identify which existing UI patterns should be retained, simplified or replaced.

Design around actual workflows rather than exposing the database schema directly.

Pay particular attention to:

- Mobile-first use.
- Room detail pages combining tracked inventory, assets, references and location documentation.
- Global search across different record types.
- Item and asset detail pages displaying related items and compatible supplies.
- Equipment set detail pages and explicit composition adjustment flows.
- Registering previously untracked property and adding it to a set.
- Group transfer and lending.
- Physical inventory collection, counting sessions and reconciliation.
- Reviewing AI-assisted data transformations before committing them.
- Permissions for viewers, operators, managers and administrators.
- Clear distinction between current state, operation history and historical photographs.

Propose concrete workflows and interface designs. Use real examples from our inventory where possible.

Investigate existing UI component libraries and reusable components already available in the current v2 stack. Avoid unnecessary custom implementation.

## Phase 7 — Integrated architecture recommendation

Reconcile findings from all investigations.

Produce recommendations for:

- Overall domain model.
- Database design and integrity constraints.
- Transaction and audit architecture.
- Stock allocation and availability.
- Set membership and adjustment history.
- Relationship representation.
- Location and ownership modeling.
- Capture integration.
- API and application architecture.
- UI/UX workflows.
- Permission model.
- Migration from the current production system.
- Automated tests using real inventory scenarios.
- Implementation priorities and dependencies.

Prefer a simple, maintainable architecture appropriate for our actual operational scale.

Do not introduce enterprise-level complexity without a demonstrated need.

Where competing designs are reasonable, explain their advantages, disadvantages, operational costs and migration implications.

## Required deliverables

Produce an organized investigation package containing:

1. Executive summary.
2. External software comparative research with sources.
3. Existing Kufang architecture and dependency audit.
4. Real inventory data investigation report.
5. Structured sets and relationships dataset.
6. Review queue of uncertain findings.
7. UI/UX recommendations and workflow designs.
8. Revised conceptual domain model and proposed database architecture.
9. Migration and temporary data preservation strategy.
10. Proposed implementation roadmap.
11. Decision log identifying confirmed decisions, recommendations, disagreements and outstanding questions.

Delegate independent investigations to subagents where supported. Have a separate integration or review agent challenge the conclusions and reconcile conflicting findings.

Keep original data and existing project files intact. Do not undertake major implementation or destructive migrations until the investigation and proposed design have been reviewed.

Perform as much investigation as possible autonomously. Use existing documentation and source data before asking questions. Collect genuinely unresolved questions into a consolidated review queue rather than interrupting the investigation repeatedly.
