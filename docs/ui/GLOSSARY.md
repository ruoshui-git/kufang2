# 单据用语 · M8 freeze draft

**Verified · Inventory at `9add8d6`.** The source sweep was `rg -n '凭证' kufang/app kufang/resources kufang/routes`; locations below include visible controls, titles, table captions, status text, accessibility labels, server-provided captions and PDF-renderer text. [D-094](../project/DECISIONS.md#L926)

**Recommendation.** Use the kind-specific name for one typed document, including its detail heading, link and print title. Use 单据 for a generic draft or posted business document, and use 记录 for history, logs, and observations of actions over time. Keep operation verbs such as 借出 and 盘点 for actions. Translate only declared presentation labels and captions. Do not run a substring replacement over notes, names, replayed DTOs, stored job data or operator input. In browser and PDF output, resolve type names from the document's machine kind. For legacy queued PDF payloads translate the known labels at render time, including the legacy 原始凭证 caption, and respect existing print headings, data, watermarks, layout and signatures. [Print DTO](../../kufang/app/Domain/Print/PrintRecords.php#L106) · [PDF template](../../kufang/app/Domain/Print/render.py#L127) · [Event kinds](../../kufang/database/migrations/sql/000006_inventory_master_data.sql#L184) · [Current action names](../../kufang/resources/js/locale.ts#L62)

| Document kind | Name to display |
| --- | --- |
| `receipt` | 入库单 |
| `issue`, including distribution purpose | 出库单 |
| `transfer` | 调拨单 |
| `checkout` | 借出单 |
| `settle` / `settlement` | 归还结算单 |
| `count` | 盘点单 |
| `damage` | 损坏登记单 |
| `repair` | 修复单 |
| `dispose` | 处置单 |
| `loss` / `stock_loss` | 盘亏单 |
| `reverse` | 撤销单 |
| `correction` | 更正单 |
| `provenance` | 补充说明单 |
| `custody_recovery` | 收回单 |
| `opening` / `opening_declaration` | 期初单 |
| Unknown/generic | 业务单据 in standalone title, 单据 in controls/labels |

**Recommendation · Replace by occurrence.** Source links identify the exact string or the first line of a repeated group.

| Current display string | Replacement | Verified occurrences |
| --- | --- | --- |
| 业务凭证 `{id}` | `{单据名称} {id}` | [PDF template](../../kufang/app/Domain/Print/render.py#L130) · [browser print](../../kufang/resources/js/pages/PrintableRecord.vue#L75) |
| 原始凭证 | 原始单据 | [print detail caption](../../kufang/app/Domain/Print/PrintRecords.php#L88) · [relationship label](../../kufang/resources/js/pages/EventDetail.vue#L28) |
| 入库凭证 | 入库单 for a document title, 单据附件 for the receipt attachment field | [print kind](../../kufang/app/Domain/Print/PrintRecords.php#L206) · [receipt field](../../kufang/resources/js/components/ReceiptEditor.vue#L838) |
| 出库凭证 / 调拨凭证 / 借用凭证 | 出库单 / 调拨单 / 借出单 | [print kinds](../../kufang/app/Domain/Print/PrintRecords.php#L206) |
| 结算凭证 / 报损凭证 / 修复凭证 / 盘点凭证 | 归还结算单 / 损坏登记单 / 修复单 / 盘点单 | [print kinds](../../kufang/app/Domain/Print/PrintRecords.php#L207) · [history link](../../kufang/resources/js/components/LoanHistory.vue#L32) |
| 撤销凭证 / 更正凭证 | 撤销单 / 更正单 in print; 更正单据 for the action | [print kinds](../../kufang/app/Domain/Print/PrintRecords.php#L208) · [event action](../../kufang/resources/js/pages/EventDetail.vue#L79) |
| 期初凭证 / 业务凭证 | 期初单 / 业务单据 | [print kinds](../../kufang/app/Domain/Print/PrintRecords.php#L209) · [intake link](../../kufang/resources/js/components/IntakeEvidenceList.vue#L16) |
| 来源凭证 `{id}` / 作业凭证 `{id}` | 来源单据 `{id}` / 作业单据 `{id}` | [item provenance](../../kufang/app/Http/OperatorResourceEndpoints.php#L70) · [intake evidence](../../kufang/resources/js/components/IntakeEvidenceList.vue#L16) |
| 凭证更正 | 单据更正 for the correction action; 补充说明单 for kind `provenance` | [approval command](../../kufang/resources/js/movement.ts#L59) · [kind text](../../kufang/resources/js/locale.ts#L67) |
| 查看盘点凭证 | 查看盘点单 | [count review](../../kufang/resources/js/pages/CountReview.vue#L214) |
| 已入账凭证仍保留原路径。 | 已入账单据仍保留原路径。 | [place move notice](../../kufang/resources/js/pages/AdminPlaces.vue#L181) |
| 打印凭证 / 查看打印凭证 | 打印单据 / 查看打印单据 | [movement editor](../../kufang/resources/js/pages/MovementDraft.vue#L327) · [event action](../../kufang/resources/js/pages/EventDetail.vue#L78) · [draft summary](../../kufang/resources/js/pages/DraftReview.vue#L313) · [print action](../../kufang/resources/js/pages/PrintableRecord.vue#L98) |
| 暂存凭证 / 移除凭证 | 暂存附件 / 移除附件 | [receipt attachment controls](../../kufang/resources/js/components/ReceiptEditor.vue#L843) |
| 替代凭证 / 前一份期初凭证 / 后一份期初凭证 | 替代单据 / 前一份期初单 / 后一份期初单 | [event relations](../../kufang/resources/js/pages/EventDetail.vue#L29) |
| `{kindName}凭证 {eventId}` | `{单据名称} {eventId}` | [event title](../../kufang/resources/js/pages/EventDetail.vue#L57) |
| 凭证 | 单据 for record column headers, 单据附件 for the draft list aria-label | [event link column](../../kufang/resources/js/pages/EventDetail.vue#L70) · [trace column](../../kufang/resources/js/pages/OperatorTrace.vue#L28) · [loan history column](../../kufang/resources/js/components/LoanHistory.vue#L19) · [receipt draft attachments](../../kufang/resources/js/pages/DraftReview.vue#L340) |
| 借出凭证 / 查看借出凭证 | 借出单 / 查看借出单 | [event allocation](../../kufang/resources/js/pages/EventDetail.vue#L124) · [loan detail](../../kufang/resources/js/pages/LoanDetail.vue#L18) |
| 关联凭证 | 关联单据 in heading, caption, accessible name and fallback link | [event relations table](../../kufang/resources/js/pages/EventDetail.vue#L162) |
| 凭证附件 / 移除此凭证附件？ | 单据附件 / 移除此单据附件？ | [event attachments panel](../../kufang/resources/js/pages/EventDetail.vue#L173) · [media heading and confirmation](../../kufang/resources/js/components/media/EventMedia.vue#L18) |
| 按原始凭证选择更正方式并填写原因。 | 按原始单据选择更正方式并填写原因。 | [draft introduction](../../kufang/resources/js/pages/DraftReview.vue#L74) |
| 查看原始凭证 / 重试载入原始凭证 / 正在载入原始凭证… | 查看原始单据 / 重试载入原始单据 / 正在载入原始单据… | [draft correction states](../../kufang/resources/js/pages/DraftReview.vue#L264) · [draft result](../../kufang/resources/js/pages/DraftReview.vue#L307) |
| 凭证明细 | 单据明细 | [print region label](../../kufang/resources/js/pages/PrintableRecord.vue#L84) |
| 查看入账凭证 / 继续打开凭证 | 查看入账单据 / 继续打开单据 | [approval result](../../kufang/resources/js/pages/ApprovalReview.vue#L46) · [navigation retry](../../kufang/resources/js/pages/ApprovalReview.vue#L78) |
| 此凭证没有当前可用的更正方式。 | 此单据当前无法更正。 | [correction editor](../../kufang/resources/js/components/CorrectionEditor.vue#L62) |

**Recommendation · Normalize other mixed usages.**

| Usage | Treatment | Verified examples |
| --- | --- | --- |
| One checkout called 借出记录, 借用记录 and 借出凭证 | Use 借出单 on the title and linked source, and 此借出单已全部结算 for the status. History/list labels such as 返回借用记录 and 结算与找回记录 describe histories. Link settlement and recovery IDs with the actual kind name. | [loan title](../../kufang/resources/js/pages/LoanDetail.vue#L17) · [settlement context](../../kufang/resources/js/pages/LoanSettlement.vue#L35) · [loan history](../../kufang/resources/js/components/LoanHistory.vue#L29) |
| One count called 盘点记录 or 盘点凭证 | Use 盘点单 for the current count document and its explicit posted link. Keep 盘点记录 for the history destination. | [draft result](../../kufang/resources/js/pages/DraftReview.vue#L300) · [count history navigation](../../kufang/resources/js/operatorRoutes.ts#L20) |
| Successful move opens 记录 while other results open 凭证 or 单据 | Use 继续打开单据 for the retry. Keep historical record-list labels, timestamps such as 记录时间, supplement entry fields and narrative verbs (记录损坏数量). | [movement retry](../../kufang/resources/js/pages/MovementDraft.vue#L413) · [event timestamp](../../kufang/resources/js/pages/EventDetail.vue#L85) |
| Generic event heading 业务记录 and 单据/明细 layout switches | Use 业务单据 for a generic document heading, keep 记录 when the back link targets the operation history. Keep 单据 for document grain and 明细 for line/allocation grain. | [event navigation](../../kufang/resources/js/pages/EventDetail.vue#L77) · [report labels](../../kufang/resources/js/reportBrowse.ts#L88) |

**Recommendation · Verification.** Match each source occurrence to a new rendered assertion or a static display-string check, including accessible names and dynamic titles. Render a new browser print and a queued PDF with a legacy presentation label to verify the visible text. Keep tests for stable stored bytes, request/response keys, print grids and routes. Refresh synthetic fixtures and browser selectors that assert changed captions. [M8 exit gate](../project/briefs/M8-orchestrator.md#exit-gate)
