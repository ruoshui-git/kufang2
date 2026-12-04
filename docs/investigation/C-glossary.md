# C · English–Chinese domain glossary

**Verified.** Existing Chinese labels below follow the Temple Inventory UI and reports. **Recommendation.** Proposed Simplified Chinese terms are marked in the tables. Existing codes and enum keys remain separate from display labels. [TI language rules](/home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:5), [TI Chinese feature overview](/home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/docs/feature-overview.zh-CN.md:11).

## Items, units and places

| English | 简体中文 | Meaning in Kufang |
| --- | --- | --- |
| Item / item code | 物品 / 物品编号 | **Verified.** Catalog identity for a kind or style. Several physical pieces can share one code. [Item code rule][ti-item] |
| Item category | 物品类别 | **Verified.** Grouping for browse and reports. [Feature overview][ti-overview] |
| Item variant / size | 物品款型 / 尺码 | **Recommendation.** Size describes the Item. When size changes interchangeability, give it a separate 物品编号. [Current naming rule][ti-name], [Odoo variants][od-var] |
| Quantity-tracked stock | 按数量管理 | **Recommendation.** Fungible stock measured in the stock unit. The existing tracking selector calls ordinary untracked Items 不追踪. [Tracking rule][ti-tracking] |
| Batch / lot | 批次 / 批次编号 | **Verified.** Group of stock with a shared tracking identity. One batch's goods can be held at multiple locations. [Batch reporting][ti-batch-report] |
| Expiry / expiry date | 效期 / 到期日期 | **Verified.** 效期 is the general concept. 到期日期 is the date, with 到期状态 and 剩余天数 conveying status and days remaining. [Expiry terms][ti-expiry] |
| First-expiry, first-out (FEFO) | 先到期先出库 | **Recommendation.** Prioritize eligible stock by impending expiry or a defined removal date. [Odoo FEFO][od-fefo] |
| Serialized unit / serial number | 按序列号管理的物品 / 序列号 | **Verified.** A specific piece is selected, moved or counted through its serial. Document quantity equals the count of serials. [Serial movements][ti-serial] |
| Asset tag / scan code | 资产标签 / 扫码标识 | **Recommendation.** Printed identifier resolved to an Item, unit or location. 条码 is the existing label for item barcode. [Scanner behavior][ti-scan], [Snipe-IT labels][sn-label] |
| Kit / set | 成套物资 / 套 | **Recommendation.** Use 成套物资 when membership must be tracked. **Verified.** 套 is already the unit display label for Set. [Unit labels][ti-unit], [Kit example][ch-kit] |
| Stock unit / conversion factor | 库存单位 / 换算系数 | **Verified.** Standard unit in which stock is posted and the multiplier that converts the entered quantity to it. [Conversion validation][ti-uom] |
| Physical site | 场所（如寺院） | **Recommendation.** A physical place with one or more storerooms. Model its administrative scope separately when required. [Current area hierarchy][ti-loc], [Reference entity model][gl-entity] |
| Warehouse hierarchy / storage location | 仓库层级 / 库位 | **Verified.** 区域 → 房间 → 货架 organizes places. A storage leaf holds an inventory position. [Location hierarchy][ti-loc] |
| Boundary endpoint / transit | 库存边界 / 在途 | **Recommendation.** A typed stock endpoint represents outside, loss or transit where relevant. **Verified.** 外部 is the current display for outside stock. [Endpoint semantics][ti-endpoint], [Odoo locations][od-loc] |

## Movement, custody and condition

| English | 简体中文 | Meaning in Kufang |
| --- | --- | --- |
| Goods movement | 货物流动 | **Verified.** Stock-changing operation with line quantities and relevant endpoints. [Movement report][ti-movement] |
| Receive / issue / transfer | 入库 / 出库 / 调拨 | **Verified.** Add stock from an external source, remove stock, or move stock between storage positions. [Feature overview][ti-overview] |
| On hand / available | 实际在库量 / 可用数量 | **Recommendation.** 实际在库量 describes physical presence under a stated scope. **Verified.** 可用数量 is a Kufang report quantity shown separately from 借出 and 损坏. [Stock report][ti-stock-report] |
| Reserved quantity | 预留数量 | **Recommendation.** Stock allocated to a commitment and unavailable to competing allocations. It remains physically on hand until checkout or issue. [Odoo availability][od-quant] |
| Loan / check-out / check-in | 借用 / 借出 / 归还 | **Verified.** 借用 is the workflow. 借出 opens a loan line, and 归还 settles all or part of it. [Loan overview][ti-overview], [Loan settlement][ti-loan] |
| Borrower / custodian / owner | 借用方 / 保管责任人 / 所有权人 | **Verified.** 借用方 is reported for an outbound loan. **Recommendation.** Use separate terms for whoever is accountable and whoever holds title when those roles differ. [Loan listing][ti-loan-report], [ERP asset movement][erp-assetmove], [Spectrum loans in][sp-loanin] |
| Outstanding / settled | 未结清 / 已结清 | **Verified.** A loan is outstanding when any lent quantity or serial still needs a settlement. Return, damage and loss are settlement outcomes. [Loan statuses][ti-status], [Settlement projection][ti-loan] |
| Original loan / original storage | 原借出 / 原存放 | **Verified.** Source obligation and previous storage location. A settlement has its own destination. [Loan report][ti-loan-report], [Original location validation][ti-loan] |
| Reservation / due date | 借用预约 / 应还日期 | **Recommendation.** Future booking and promised return date. A booking and checkout have distinct lifecycle events. [Cheqroom checkout][ch-checkout] |
| Event or activity | 活动 | **Verified.** Operational context such as a ceremony. It is metadata on the transaction. [Existing app invariants][ti-invariants] |
| Condition check / damage / loss | 状况检查 / 损坏 / 遗失 | **Recommendation.** 状况检查 records what staff saw and when. **Verified.** 损坏 and 遗失 are existing outcomes. [Feature overview][ti-overview], [Spectrum condition][sp-cond] |
| Repair and return to stock / disposal | 修复归库 / 报废 | **Verified.** Return repaired goods from damaged to usable physical stock or remove damaged goods operationally. [Damage workflow][ti-overview], [Endpoint rules][ti-rules] |
| Donation provenance / borrowed-in goods | 捐赠来源 / 借入物品 | **Recommendation.** Record acquisition source and evidence when required. Temporarily held goods may be physically present while title remains external. [Donation import context][ti-donations], [Spectrum loans in][sp-loanin] |

## Counting and assurance

| English | 简体中文 | Meaning in Kufang |
| --- | --- | --- |
| Stocktake / cycle count | 盘点 / 循环盘点 | **Verified.** 盘点 is physical verification against a stated scope and time. **Recommendation.** 循环盘点 denotes repeating verification of a subset, such as one room. [Current counting][ti-count], [Odoo cycle counts][od-cycle] |
| Book quantity / observed count / variance | 账面 / 实点 / 差异 | **Verified.** Expected quantity, physical observation and their difference. Blank means uncounted. Zero is an explicit observation. [Count editor][ti-count] |
| Count adjustment / reason | 盘点调整 / 差异原因 | **Verified.** Quantity correction after reviewing a discrepancy. Current policy allows optional reason and notes. [Count editor][ti-count] |
| Stocktake freeze | 盘点期间暂停货物流动 | **Recommendation.** Operational pause on movements in the counted scope for a defined time. Review may also lock count entries with a separate effect. [Sortly review][so-count], [TI recheck rules][ti-count] |
| Opening stock | 期初库存 | **Verified.** First quantity recorded for an Item and location under opening rules. [Opening stock][ti-opening] |
| Stock ledger / balance | 库存流水 / 库存结存 | **Verified.** 库存流水 is transaction history. **Recommendation.** Use 库存结存 for resulting quantity at a stated scope/time. [Existing stock model][ti-invariants], [Historical inventory][ti-history] |
| Effective time / recorded time | 入账生效时间 / 系统记录时间 | **Recommendation.** Time an event affects inventory history, and server time the system accepted it. The current historical report uses 截至 for the as-of time. [Historical cutoff][ti-asof], [ERP posting code][erp-ledger] |
| Draft / submitted / cancelled | 草稿 / 已提交 / 已取消 | **Verified.** Current document states. 草稿单据 can resume on another device. 浏览器暂存 is device-bound recovery. [Draft states][ti-draft] |
| Amendment / reversal | 修订 / 冲回 | **Verified.** Current native flow cancels and then amends via a new draft. **Recommendation.** In the proposed domain, use 冲回 for a compensating posted event tied to the original. [Current entry rules][ti-cancel], [ERP cancellation code][erp-ledger] |
| Audit trail / approval | 审计记录 / 审批 | **Recommendation.** Durable actor, action, timestamps and evidence, plus any required authorization decision. 复核 denotes checking. [Current permissions][ti-permissions], [GLPI history][gl-history] |
| Stock valuation / financial write-off | 库存估值 / 财务核销 | **Verified.** 估值单价 is an opening-stock input. **Recommendation.** 财务核销 names an accounting action distinct from operational 报废. [Opening stock][ti-opening], [Odoo valuation][od-value] |

[ti-overview]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/docs/feature-overview.zh-CN.md:11
[ti-stock-report]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/docs/feature-overview.zh-CN.md:49
[ti-batch-report]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/docs/feature-overview.zh-CN.md:55
[ti-loan-report]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/docs/feature-overview.zh-CN.md:86
[ti-movement]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/docs/feature-overview.zh-CN.md:108
[ti-cancel]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/docs/feature-overview.zh-CN.md:164
[ti-asof]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:9
[ti-expiry]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:11
[ti-permissions]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:19
[ti-loc]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:45
[ti-name]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:52
[ti-serial]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:53
[ti-tracking]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:57
[ti-unit]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:59
[ti-endpoint]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:60
[ti-count]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:73
[ti-opening]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:74
[ti-item]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:75
[ti-draft]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:77
[ti-status]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:79
[ti-history]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:93
[ti-scan]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/UI_UX_DECISIONS.md:102
[ti-uom]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/temple_inventory/native_stock.py:76
[ti-rules]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/temple_inventory/native_stock.py:349
[ti-loan]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/temple_inventory/native_stock.py:496
[ti-invariants]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/AGENTS.md:29
[ti-donations]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/temple_inventory/docs/imports.zh-CN.md:55
[erp-ledger]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/stock/stock_ledger.py:125
[erp-assetmove]: /home/ruoshui/code/frappe_docker_wsl/development/frappe-bench/apps/erpnext/erpnext/assets/doctype/asset_movement/asset_movement.py:122
[od-var]: https://www.odoo.com/documentation/19.0/applications/sales/sales/products_prices/products/variants.html
[od-fefo]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/shipping_receiving/removal_strategies/fefo.html
[od-loc]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/management/warehouses/use_locations.html
[od-quant]: https://github.com/odoo/odoo/blob/19.0/addons/stock/models/stock_quant.py#L741-L780
[od-cycle]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/warehouses_storage/inventory_management/cycle_counts.html
[od-value]: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/inventory_valuation/operations_valuation.html
[sn-label]: https://snipe-it.readme.io/v8.6.0/docs/asset-labels
[ch-kit]: https://knowledge.cheqroom.com/helpcenter/kits-overview
[ch-checkout]: https://knowledge.cheqroom.com/helpcenter/how-to-create-and-manage-check-outs-and-check-ins
[gl-entity]: https://help.glpi-project.org/documentation/modules/administration/entities
[gl-history]: https://help.glpi-project.org/documentation/modules/tabs/historical
[so-count]: https://help.sortly.com/stock-counts
[sp-loanin]: https://collectionstrust.org.uk/wp-content/uploads/2017/09/5-1-EN-07-Loans-in-print.pdf
[sp-cond]: https://collectionstrust.org.uk/wp-content/uploads/2017/09/5-1-EN-11-Condition-checking-and-technical-assessment-print.pdf
