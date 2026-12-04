# C · Inventory and asset feature comparison

**Verified.** Product cells with source links describe the cited feature for the reference version. A dash indicates that coverage was outside this comparison. Spectrum is a documentation standard. Sortly and Cheqroom are rolling services. Versions and access dates are in the [source record](C-domain-research.md#evidence-and-versions). The rightmost column contains **Recommendations** based on [Kufang's evidence and business implications](C-domain-research.md#pattern-decisions-for-kufang-v2).

## Stock model and identity

| Feature · problem | ERPNext 16.50 | Odoo 19 | Snipe-IT 8.6 | InvenTree 1.7 | Sortly | GLPI 11 | Cheqroom | Spectrum 5.1 | Kufang v2 recommendation |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| History + balance · answer what was held and when | [Signed ledger and current Bin][erp-ledger] | [Moves and current quants][od-quant] | — | [Quantity on Stock Item, audit history][it-history] | [Catalog identity and per-location stock][so-catalog] | [Per-asset change history][gl-history] | — | [Object movement record][sp-move] | **Implement now** authoritative quantity events plus rebuildable current positions. |
| Balanced transfer · keep combined total constant | [Negative source and positive target][erp-transfer] | [Source/target move with quant updates][od-ml] | — | [Move selected stock, including a partial quantity][it-adjust] | — | — | — | [Record new location and movement][sp-move] | **Implement now** one atomic internal move with paired quantity effects. |
| Virtual locations and routing · express boundaries or delayed receipt | [Explicit outgoing stock entry for transit][erp-transit] | [Internal, grouping, transit, counterpart and loss locations][od-loc], [push/pull rules][od-route] | [Location assignment][sn-manage] | [Stock Locations][it-stock] | [Folders as locations][so-folders] and [stock/job locations][so-catalog] | [Location field separate from status][gl-assets] | [Check-in at a different location][ch-location] | [Normal and current location control][sp-move] | **Implement now** endpoint and scope semantics. **Design-for-later** for dispatch/acknowledgment. **Reject** generic routing rules. |
| Lot / batch and expiry · identify quantity with shared dates | [Item-linked batches and expiry][erp-batch] | [Lot numbers and expiry information][od-lot] | — | [Batch codes persist across splits][it-trace], [stock expiry][it-expiry] | — | — | — | — | **Implement now** batch identity, dates and explicit unknown date. |
| FEFO · reduce loss through pick order | [Expiry-based automatic pick option][erp-pick] | [Earliest removal date drives FEFO][od-fefo] | — | [Expiry flags and allocation rules][it-expiry] | — | — | — | — | **Design-for-later** as an optional suggestion. Confirm issue and expired/disposal policy first. |
| Serial vs. quantity · identify one piece when needed | [Item tracking and serial/batch bundle][erp-track] | [Product lots or individual serials][od-lot] | [Unique asset tags and model][sn-model], [reusable/consumed classes][sn-basic] | [Part and Stock Item, optional serial and batch][it-trace] | [Catalog vs. per-location stock quantity][so-catalog] | [Asset records][gl-assets] | [Equipment item][ch-checkout] | [Object identifier and receipt record][sp-entry] | **Implement now** fungible, batch or individually tracked Item with a stable unit ID. |
| Kits and components · issue the right set and inspect it on return | [Repack and disassembly flows][erp-kit] | [Kit BoM fulfilled through components][od-kit] | [Installed components assigned to asset][sn-basic] | — | — | — | [Book a locked kit as a group][ch-kit] | — | **Design-for-later** for independent lines or a parent asset. Keep one quantity scope per representation. |
| Units and conversion · normalize entered packaging quantities | [Converted quantity drives posting][erp-transfer] | [Conversion to inventory UOM][od-uom] | — | — | [UOM on Catalog and Count][so-catalog] | — | — | — | **Implement now** precise stock units, item factors and line snapshots. |
| Variants · prevent substituting the wrong size | [Item links to variant template][erp-variant] | [Separate stock per product variant][od-var] | [Shared asset model][sn-model] | [Part master][it-stock] | [Shared catalog fields][so-catalog] | [Model metadata][gl-assets] | — | — | **Implement now** own Item for a size that changes substitution. **Design-for-later** style grouping. |

## Custody, lifecycle and field operations

| Feature · problem | ERPNext 16.50 | Odoo 19 | Snipe-IT 8.6 | InvenTree 1.7 | Sortly | GLPI 11 | Cheqroom | Spectrum 5.1 | Kufang v2 recommendation |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Checkout / check-in · keep an outstanding obligation | [Fixed asset movement updates custodian and location][erp-assetmove] | — | [Checkout to user, asset or location; check-in clears assignment][sn-basic] | — | — | — | [Checkout and partial check-in][ch-in] | [Object exit][sp-exit] and [inbound loans][sp-loanin] | **Implement now** originating outbound loan link and partial outcomes. |
| Reservations · avoid conflicting commitments | [Stock Reservation Entry][erp-reserve] | [Quant allocations and reservation timing methods][od-reserve] | — | — | [In stock includes reserved stock in Catalog help][so-catalog] | — | [Reservation can convert to checkout][ch-checkout] | — | **Design-for-later** for date windows, stock allocation, due dates and idempotent conversion. |
| Location, custody and ownership · distinguish physical and accountability facts | [Asset Movement handles custodian separately][erp-assetmove] | [Consignment tracks stock owner][od-consign] | [Separate assignable targets and default location][sn-manage] | [Stock owner denotes editing control][it-owner] | [Stock by location][so-folders] | [Administrative entity and location][gl-entity] | [Checkout and different return location][ch-location] | [Location changes and inbound loan agreements][sp-loanin] | **Implement now** for physical/operational position plus borrower. **Design-for-later** for title. |
| Asset lifecycle · control deployability and retirement | [Asset states including Scrapped][erp-asset] | [Inventory loss and scrap locations][od-loc] | [Deployable, undeployable, pending, archived][sn-status] | [Stock statuses affect available use][it-status] | — | [Lifecycle dates and configurable statuses][gl-fin] | [Equipment availability and condition flags][ch-flags] | [Deaccession procedure][sp-dispose] | **Implement now** for operational lifecycle and traceable transitions. |
| Condition and repair · manage unserviceable goods | — | — | [Maintenance actions][sn-basic] | [Stock status][it-status] | — | [Administrative lifecycle dates][gl-fin] | [Condition flags][ch-flags] | [Dated condition assessment][sp-cond] | **Implement now** damage and repair-release flows. **Design-for-later** for inspections. **Defer** work orders. |
| Disposal / write-off · remove unusable or lost inventory | [Separate asset scrap and stock issue][erp-asset] | [Scrap/inventory-loss endpoint][od-loc] | [Archived asset status][sn-status] | [Remove stock action][it-adjust] | — | [Decommission date][gl-fin] | — | [Approval, documentation and disposal][sp-dispose] | **Implement now** permanent operational disposal and reason. **Defer** financial write-off. |
| Consignment / inbound loans · prevent assigning title by receipt | — | [Owner retained on consigned holding][od-consign] | — | [Editing ownership has a separate meaning][it-owner] | — | — | — | [Document temporary incoming custody][sp-loanin] | **Design-for-later**. Establish external ownership before co-mingling fungible stock. |
| Donation provenance · preserve acquisition evidence | [Stock receipt ledger][erp-ledger] | [Vendor/external receipts][od-loc] | [Supplier and asset import data][sn-import] | — | — | [Supplier in administrative details][gl-fin] | — | [Temporary entry receipt separate from acquiring title][sp-entry] | **Design-for-later** receipt/attachment links and optional provenance. **Defer** donor CRM. |
| Labels and mobile scans · identify the right object rapidly | [Item and serial fields][erp-track] | [Location barcode and inventory identification][od-loc] | [Unique tags and asset labels][sn-label] | [Serial identifier on stock][it-trace] | [QR/barcode labels][so-label], [scan-to-count][so-count] | — | [Scan to check in][ch-in] | [Object entry and identification][sp-entry] | **Implement now** typed lookup and aliases. **Design-for-later** for print and reissue. |
| Site and organization scope · share stock with correct permissions | [Warehouse dimension in ledger][erp-ledger] | [Warehouses, transit and location company context][od-inv] | [Parent locations][sn-basic] | [Nested location ownership control][it-owner] | [Location folders][so-folders] | [Entities and scoped authorizations][gl-entity] | [Check-in location][ch-location] | [Location hierarchy and controls][sp-move] | **Implement now** multi-site and leaf access. **Defer** multi-org tenancy and accounting. |
| Offline operation · collect observations away from a network | — | — | — | — | [Mobile local edits, sync on reconnect][so-offline] | — | — | — | **Design-for-later** local count/draft observations and idempotent submission. |

## Counts, time and governance

| Feature · problem | ERPNext 16.50 | Odoo 19 | Snipe-IT 8.6 | InvenTree 1.7 | Sortly | GLPI 11 | Cheqroom | Spectrum 5.1 | Kufang v2 recommendation |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Full / cycle count · measure scope and observation | [Stock Reconciliation][erp-count] | [Full count and location frequency][od-cycle] | [Per-asset audit and next-audit date][sn-audit] | [Count Stock notes the number at a point in time][it-adjust] | [Collaborative staged stock counts][so-count] | [Last physical inventory date][gl-fin] | — | [Location and movement control, condition procedure][sp-move] | **Implement now** full authorized scope with explicit observation and variance. **Design-for-later** for scoped cycles. |
| Freeze / stale count · account for intervening movement | [Stock Closing Entry date restriction][erp-freeze] | [Conflict on movement after counting][od-count] | — | — | [Quantity or UOM drift flagged, review locks entries][so-count] | — | — | — | **Implement now** baseline recheck and posting lock. **Design-for-later** for a temporary operational freeze. |
| Adjustment reasons and approvals · establish a decision trail | [Reconciliation submit/cancel][erp-count] | [Adjustment reason and count assignment][od-count] | [Audit notes and audit date][sn-audit] | [Adjustment actor and notes in audit log][it-history] | [Review before completion][so-count] | — | — | [Records disposal decision and authority][sp-dispose] | **Implement now** reason/note and role checks. **Design-for-later** for a distinct approver. |
| Audit · explain event history | [Voucher-linked posting and cancellation rows][erp-ledger] | [Count creates move history][od-count] | [Asset audit event][sn-audit] | [Global audit log includes stock changes][it-history] | [Recent item activity][so-catalog] and [count export][so-count] | [Actor and changed fields][gl-history] | — | [Object movement record][sp-move] | **Implement now** posted quantity history, recorded actor/time and correction links. |
| Effective date and backdating · handle late records correctly | [Posting datetime, creation and future reposting][erp-ledger] | [Count scheduling and separate accounting date][od-count] | [Historical checkout/check-in dates accepted on import][sn-import] | [Count at a point in time][it-adjust] | — | [Dated asset milestones][gl-fin] | [Due dates on checkout][ch-checkout] | [Date of each movement or custody change][sp-move] | **Implement now** effective plus recorded time and bounded privileged backdating. |
| Reversal / cancel · restore state and preserve history | [Mark cancelled and apply inverse stock rows][erp-ledger] | [Revert an inventory adjustment][od-count] | — | — | [Count session can be voided][so-count] | — | — | — | **Implement now** linked compensation with downstream checks. |
| Negative stock · protect physical and tracked positions | [Configurable setting and ledger validation][erp-neg] | [Negative on-hand visible and optional availability clamp][od-quant] | — | — | — | — | — | — | **Reject** permissive negative physical stock. |
| Valuation · preserve finance information when required | [Rates and stock value on ledger][erp-ledger] | [Valuation behaviors by location and move][od-value] | [Purchase cost on assets][sn-import] | — | [Cost on catalog and stock][so-catalog] | [Optional finance, depreciation and warranty][gl-fin] | — | [Separate acquisition and historical records][sp-entry] | **Defer** valuation engine. **Design-for-later** for dated external values and preservation of legacy data. |

[erp-ledger]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/stock/stock_ledger.py:109
[erp-kit]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/stock/doctype/stock_entry/stock_entry.py:2880
[erp-transfer]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/stock/doctype/stock_entry/stock_entry.py:2331
[erp-transit]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/stock/doctype/stock_entry/stock_entry.py:4252
[erp-batch]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/stock/doctype/batch/batch.json:99
[erp-pick]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/stock/doctype/stock_settings/stock_settings.json:366
[erp-track]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/stock/doctype/item/item.json:470
[erp-variant]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/stock/doctype/item/item.json:170
[erp-assetmove]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/assets/doctype/asset_movement/asset_movement.py:122
[erp-asset]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/assets/doctype/asset/asset.py:779
[erp-reserve]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/stock/doctype/stock_reservation_entry/stock_reservation_entry.py:77
[erp-count]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/stock/doctype/stock_reconciliation/stock_reconciliation.py:136
[erp-freeze]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/stock/stock_ledger.py:83
[erp-neg]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/stock/stock_ledger.py:1393
[od-inv]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/warehouses_storage/inventory_management.html
[od-quant]: https://github.com/odoo/odoo/blob/19.0/addons/stock/models/stock_quant.py#L741-L780
[od-ml]: https://github.com/odoo/odoo/blob/19.0/addons/stock/models/stock_move_line.py#L650-L662
[od-loc]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/management/warehouses/use_locations.html
[od-route]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/shipping_receiving/daily_operations/use_routes.html
[od-count]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/warehouses_storage/inventory_management/count_products.html
[od-cycle]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/warehouses_storage/inventory_management/cycle_counts.html
[od-lot]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/product_management/product_tracking/expiration_dates.html
[od-fefo]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/shipping_receiving/removal_strategies/fefo.html
[od-consign]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/shipping_receiving/daily_operations/owned_stock.html
[od-reserve]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/shipping_receiving/reservation_methods.html
[od-uom]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/product_management/configure/uom.html
[od-var]: https://www.odoo.com/documentation/19.0/applications/sales/sales/products_prices/products/variants.html
[od-kit]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/manufacturing/advanced_configuration/kit_shipping.html
[od-value]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/inventory_valuation/operations_valuation.html
[sn-basic]: https://snipe-it.readme.io/v8.6.0/docs/overview
[sn-model]: https://snipe-it.readme.io/v8.6.0/docs/asset-models
[sn-manage]: https://snipe-it.readme.io/v8.6.0/docs/managing-assets
[sn-status]: https://snipe-it.readme.io/v8.6.0/reference/statuslabels
[sn-import]: https://snipe-it.readme.io/v8.6.0/docs/importing-assets
[sn-audit]: https://snipe-it.readme.io/v8.6.0/reference/hardwareaudit
[sn-label]: https://snipe-it.readme.io/v8.6.0/docs/asset-labels
[it-stock]: https://docs.inventree.org/en/1.7.x/stock/
[it-adjust]: https://docs.inventree.org/en/1.7.x/stock/adjust/
[it-history]: https://docs.inventree.org/en/1.7.x/stock/tracking/
[it-trace]: https://docs.inventree.org/en/1.7.x/stock/traceability/
[it-expiry]: https://docs.inventree.org/en/1.7.x/stock/expiry/
[it-status]: https://docs.inventree.org/en/1.7.x/stock/status/
[it-owner]: https://docs.inventree.org/en/1.7.x/stock/owner/
[so-catalog]: https://help.sortly.com/sb/items-stock-and-catalog
[so-folders]: https://help.sortly.com/view-item-locations-in-sortly
[so-label]: https://help.sortly.com/sb/creating-labels
[so-count]: https://help.sortly.com/stock-counts
[so-offline]: https://help.sortly.com/can-i-use-sortly-in-offline-mode
[gl-assets]: https://help.glpi-project.org/documentation/modules/assets/unmanaged_assets
[gl-entity]: https://help.glpi-project.org/documentation/modules/administration/entities
[gl-history]: https://help.glpi-project.org/documentation/modules/tabs/historical
[gl-fin]: https://help.glpi-project.org/faq/glpi/financial_and_administrative_information
[ch-checkout]: https://knowledge.cheqroom.com/helpcenter/how-to-create-and-manage-check-outs-and-check-ins
[ch-in]: https://knowledge.cheqroom.com/helpcenter/quick-check-in
[ch-location]: https://knowledge.cheqroom.com/helpcenter/checking-equipment-in-at-another-location
[ch-kit]: https://knowledge.cheqroom.com/helpcenter/kits-overview
[ch-flags]: https://knowledge.cheqroom.com/helpcenter/keeping-track-of-equipment-state-with-flags
[sp-exit]: https://collectionstrust.org.uk/wp-content/uploads/2017/09/5-1-EN-06-Object-exit-print.pdf
[sp-entry]: https://collectionstrust.org.uk/wp-content/uploads/2017/09/5-1-EN-01-Object-entry-print.pdf
[sp-move]: https://collectionstrust.org.uk/wp-content/uploads/2017/09/5-1-EN-03-Location-and-movement-control-print.pdf
[sp-loanin]: https://collectionstrust.org.uk/wp-content/uploads/2017/09/5-1-EN-07-Loans-in-print.pdf
[sp-cond]: https://collectionstrust.org.uk/wp-content/uploads/2017/09/5-1-EN-11-Condition-checking-and-technical-assessment-print.pdf
[sp-dispose]: https://collectionstrust.org.uk/spectrum/procedures/deaccessioning-and-disposal-spectrum-5-0/
