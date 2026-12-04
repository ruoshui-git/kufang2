# Kufang v2 frontend component matrix

**Verified** · This inventory uses the read-only `temple_inventory` checkout at `65efa5e` on 2026-12-04. Paths starting with `src/` are relative to its `frontend/`; other evidence paths are relative to the reference app. Counts include blanks and comments, with line 1 as the file anchor. Appendix A covers every tracked source file. The [frontend research](F-frontend-research.md) gives the upstream evidence and P3 checks.

**Recommendation** · Prototype Nuxt UI 4.13.1 and Element Plus 2.14.9 with Vue and Inertia. PrimeVue 4.5.5 is a third comparison at its last verified MIT release. Fit covers the whole interaction: **full** = the component provides the UI primitive, **partial** = a presenter or workflow adapter remains, **none** = the suite has no workflow implementation. Keep authorization and storage independent of the UI suite. [Nuxt UI catalogue](https://ui.nuxt.com/docs/components), [Element Plus catalogue](https://element-plus.org/en-US/component/overview), [PrimeVue v4 catalogue](https://v4.primevue.org/).

| Interaction | Current implementation · **Verified** | Nuxt UI 4 · **Recommendation** | Element Plus 2 · **Recommendation** | PrimeVue 4 · **Recommendation** | Application glue · **Recommendation** |
|---|---|---|---|---|---|
| Desktop table, typed cells, pinning, horizontal overflow | `src/components/ui/DataTable.vue:1` (1124 LOC); `src/components/ui/DataCell.vue:1` (26 LOC); `src/components/ui/FloatingTableScrollbar.vue:1` (88 LOC); `src/styles/data-table.css:1` (1601 LOC). | UTable · partial | ElTable / ElTableColumn · partial | DataTable / Column · partial | One column schema for typed cells, stable identities and export metadata. Test dense pinned columns, keyboard and overflow across browsers. |
| Server filters, search and active chips | `src/components/ui/BrowseToolbar.vue:1` (354 LOC); `src/components/filters/BrowseFilters.vue:1` (323 LOC); `src/components/ui/FilterPanel.vue:1` (298 LOC); `src/components/ui/SearchField.vue:1` (28 LOC); `src/lib/reportQuery.ts:1` (387 LOC); `src/lib/filterPanelSession.ts:1` (8 LOC). | UInput / UPopover / UDrawer / UBadge · partial | ElInput / ElPopover / ElDrawer / ElTag · partial | InputText / Popover / Drawer / Chip · partial | Debounce, stage dates until Apply, show default restrictions as removable chips, normalize the URL and reject late requests. `UI_UX_DECISIONS.md:30–46`. |
| Sort controls | `src/components/ui/SortControl.vue:1` (112 LOC); `src/components/ui/DataTable.vue:1` (1124 LOC); `src/composables/useArrayTableSort.ts:1` (60 LOC). | UTable sort state/header slots + USelect · partial | ElTable custom sort / ElSelect · partial | Lazy DataTable / Select · partial | Whitelist sort keys and direction, round-trip via URL, use header sort in tables and a separate control in card/list view. `UI_UX_DECISIONS.md:38`. |
| Server pagination and 加载更多 (load more) | `src/components/ui/BrowseLoadMore.vue:1` (26 LOC); `src/components/ui/DataTable.vue:1` (1124 LOC); `src/features/inventory/useStockBrowseController.ts:1` (570 LOC). | UPagination + manual UTable / UButton · partial | ElPagination / ElButton · partial | Lazy DataTable / Paginator + Button · partial | Server supplies totals and page/cursor. Reset fetch on query change, preserve admitted selection and deduplicate appended rows. |
| Bulk 选择 (select) and action bar | `src/composables/useBrowseSelection.ts:1` (78 LOC); `src/components/ui/BrowseCard.vue:1` (80 LOC); `src/features/inventory/StockBrowseView.vue:1` (1237 LOC). | UCheckbox + row selection · partial | ElCheckbox + selection column · partial | Checkbox + controlled selection · partial | Keep permission-driven entry, stable keys, loaded-row scope, action eligibility, row/card keyboard toggles, sticky phone cancel. `UI_UX_DECISIONS.md:21,32`. |
| Nested grouping, totals and sticky context | `src/components/filters/GroupByFilter.vue:1` (64 LOC); `src/components/ui/GroupTotals.vue:1` (153 LOC); `src/composables/useReportGroups.ts:1` (496 LOC); `src/composables/useStickyGroupRows.ts:1` (284 LOC); `src/components/ui/DataTable.vue:1` (1124 LOC). | UTable slots + UCollapsible · partial | ElTable expansion or grouped presenter · partial | DataTable row-group / expansion slots · partial | Keep server group semantics, per-unit totals, independent group paging and sticky row order. Test those independently from virtualization. `UI_UX_DECISIONS.md:28,37,108`. |
| Virtual rows and long pickers | `src/components/ui/VirtualList.vue:1` (237 LOC); `src/components/ui/DataTable.vue:1` (1124 LOC); `src/features/items/ItemPicker.vue:1` (1365 LOC). | UTable / UInputMenu / UTree virtualization · partial | ElTableV2 / ElSelectV2 · partial | VirtualScroller / DataTable virtualScrollerOptions · partial | Use server paging first. Check fixed/variable heights, focus, pinning and zoom with measured large flat lists. |
| List/card/table switch, visible columns, overflow details | `src/components/ui/ViewModeToggle.vue:1` (29 LOC); `src/components/ui/ColumnSettings.vue:1` (228 LOC); `src/components/ui/CardFields.vue:1` (202 LOC); `src/components/ui/BrowseCard.vue:1` (80 LOC); `src/components/ui/ItemCard.vue:1` (90 LOC); `src/components/ui/RowFieldsSheet.vue:1` (40 LOC); `src/composables/useColumnPreferences.ts:1` (366 LOC); `src/composables/useBrowseViewMode.ts:1` (126 LOC). | UTabs / UCheckboxGroup / UCard / UDrawer · partial | ElSegmented / ElCheckboxGroup / ElCard / ElDrawer · partial | SelectButton / CheckboxGroup / Card / Drawer · partial | One 1024px controller, account/form-factor preference, role-based card fields, extra-fields reveal and export parity. `DESIGN_SYSTEM.md:27–28`. |
| Warehouse/category hierarchy and warehouse manager | `src/components/ui/HierarchyFilter.vue:1` (392 LOC); `src/features/warehouses/NativeWarehousesView.vue:1` (589 LOC); `src/features/warehouses/useNativeWarehouses.ts:1` (739 LOC); `src/lib/hierarchySelection.ts:1` (53 LOC); `src/pages/WarehouseDetail.vue:1` (4 LOC). | UTree + UInput · partial | ElTree / ElTreeV2 · partial | Tree · partial | Project hidden direct leaves and allowed subtrees, manage expansion and node actions. Keep desktop detail pane and phone detail route. `UI_UX_DECISIONS.md:45,62`. |
| Location picker, paths and chips | `src/components/ui/SearchSelect.vue:1` (524 LOC); `src/features/documents/OperationEditorView.vue:1` (1561 LOC); `src/components/ui/LocationLabel.vue:1` (57 LOC); `src/components/ui/LocationEndpoint.vue:1` (126 LOC); `src/components/ui/MultiLocationEndpoint.vue:1` (68 LOC); `src/lib/warehouseLabel.ts:1` (138 LOC). | UTree + search in popover/sheet, or UInputMenu · partial | Filterable ElTreeSelect · partial | Filterable TreeSelect · partial | Search code/name in any order, preserve full code path and accessible names. Only allow writes to authorized physical leaves. `UI_UX_DECISIONS.md:12–13,45,60`. |
| Searchable choices, remote people/activity, Item picker | `src/components/ui/SearchSelect.vue:1` (524 LOC); `src/components/ui/RemoteSelect.vue:1` (134 LOC); `src/features/items/ItemPicker.vue:1` (1365 LOC); `src/features/items/useItemPicker.ts:1` (261 LOC); `src/features/references/CategoryField.vue:1` (141 LOC); `src/features/references/UnitField.vue:1` (154 LOC). | UInputMenu / USelectMenu / UModal · partial | ElAutocomplete / remote ElSelect / ElDialog · partial | AutoComplete / Select / Dialog · partial | Permission-scoped suggestions, cancel stale requests, exact-match ordering, item×leaf choices, scan/create stages and return focus. `UI_UX_DECISIONS.md:61,71`. |
| Dialogs, confirmation, menus and popovers | `src/components/ui/Overlay.vue:1` (446 LOC); `src/components/ui/ConfirmDialog.vue:1` (42 LOC); `src/components/ui/PopupMenu.vue:1` (191 LOC); `src/components/ui/DetailPopover.vue:1` (149 LOC); `src/lib/overlayLayers.ts:1` (41 LOC); `src/lib/overlayHistory.ts:1` (143 LOC). | UModal / UDropdownMenu / UPopover · partial | ElDialog / ElMessageBox / ElDropdown / ElPopover · partial | Dialog / ConfirmDialog / Menu / Popover · partial | Integrate system Back with Inertia history, verify nested close order, out-of-order dismissal, lock and focus return. `DESIGN_SYSTEM.md:21–23,32`. |
| Mobile bottom sheets and action menus | `src/components/ui/Overlay.vue:1` (446 LOC); `src/components/ui/RowFieldsSheet.vue:1` (40 LOC); `src/components/ui/BrowseOverflowMenu.vue:1` (7 LOC); `src/components/ui/BrowseSplitButton.vue:1` (85 LOC); `src/composables/useVirtualKeyboard.ts:1` (26 LOC). | UDrawer · partial | ElDrawer bottom direction · partial | Drawer bottom position · partial | Safe areas, reachable footer, ≥44 px controls, keyboard-aware height and Back precedence. `DESIGN_SYSTEM.md:58–71`. |
| Image gallery, thumbnail and lightbox | `src/components/ItemGallery.vue:1` (183 LOC); `src/components/ItemLightbox.vue:1` (208 LOC); `src/components/ItemImage.vue:1` (230 LOC); `src/components/ui/AsyncImage.vue:1` (211 LOC); `src/features/items/ProductDetailView.vue:1` (627 LOC). | UCarousel + UModal · partial | ElCarousel / ElImageViewer · partial | Galleria / Image · partial | Server-authorized URLs, main first, stable frame, fallbacks, swipe/arrows and independent item link. `UI_UX_DECISIONS.md:50–51,58`. |
| File uploads and camera capture | `src/components/Attachments.vue:1` (380 LOC); `src/features/attachments/useAttachments.ts:1` (393 LOC); `src/features/items/useItemEditor.ts:1` (475 LOC). The localized native file inputs use accept filters and omit capture (`src/components/Attachments.vue:124–196`). | UFileUpload · partial | ElUpload · partial | FileUpload · partial | Private upload, retry and main-image designation, keep originals. If direct camera capture is chosen, add a separate native capture input and test real phones. |
| Date, period and site-time input | `src/components/ui/DateField.vue:1` (80 LOC); `src/components/ui/PeriodFilter.vue:1` (265 LOC); `src/components/ui/PeriodEditor.vue:1` (89 LOC); `src/components/ui/AsOfFilter.vue:1` (89 LOC); `src/lib/nativeTime.ts:1` (121 LOC). | UInput type=date / UCalendar · partial | ElDatePicker / ElDateTimePicker · partial | DatePicker · partial | Keep ISO dates, inclusive bounds, site wall time and one Apply. Retain native phone date control if it tests better. `UI_UX_DECISIONS.md:9,30–31,43,114`. |
| Quantity with units and conversion | `src/features/documents/OperationLines.vue:1` (2589 LOC); `src/features/counts/CountWorkspace.vue:1` (1292 LOC); `src/components/ui/QuantitySummary.vue:1` (117 LOC); `src/components/ui/UnitText.vue:1` (21 LOC); `src/features/references/UnitField.vue:1` (154 LOC); `src/lib/formatQuantity.ts:1` (15 LOC); `src/lib/conversionText.ts:1` (30 LOC). | UInputNumber / UFieldGroup · partial | ElInputNumber / input slots · partial | InputNumber / InputGroup · partial | Guard blank versus zero, decimals, signed differences, stock units, serial quantities and conversion focus. Use native text/inputmode if a numeric widget loses required input states. `UI_UX_DECISIONS.md:53,59,73`. |
| Standard buttons, disclosure and form field chrome | `src/components/ui/FormField.vue:1` (45 LOC); `src/composables/useFormValidation.ts:1` (76 LOC); `src/components/ui/UiButton.vue:1` (65 LOC); `src/components/ui/IconButton.vue:1` (41 LOC); `src/components/ui/DisclosureSection.vue:1` (47 LOC). | UFormField / UButton / UCollapsible · full | ElFormItem / ElButton / ElCollapse · full | Label + Button / Accordion · partial | Map Inertia field errors to input descriptions and first invalid focus. Keep validation in a single application form state. |
| Autosave, recovery and explicit confirmation | `src/features/documents/nativeEditor.ts:1` (472 LOC); `src/lib/browserRecovery.ts:1` (173 LOC); `src/features/drafts/NativeRecordsView.vue:1` (1323 LOC); `src/features/documents/OperationEditorView.vue:1` (1561 LOC); `src/features/counts/useCountEditor.ts:1` (981 LOC). | UAlert / UModal / USkeleton · partial | ElAlert / ElDialog / ElSkeleton · partial | Message / Dialog / Skeleton · partial | Keep durable draft and incomplete browser input separate; confirm single-flight waits for save, handles conflict and never posts in read-only mode. `UI_UX_DECISIONS.md:73,76–77,115–117`. |
| Count workspace and serial review | `src/features/counts/CountWorkspace.vue:1` (1292 LOC); `src/features/counts/SerialCountChecklist.vue:1` (284 LOC); `src/features/counts/NativeCountAllocations.vue:1` (89 LOC); `src/features/counts/CountSummary.vue:1` (133 LOC). | UTable / UCard / UCheckbox · partial | ElTable / ElCard / ElCheckbox · partial | DataTable / Card / Checkbox · partial | Persist edits across paging, show differences, reacquire balances for review, support scan-to-find with no quantity change. `UI_UX_DECISIONS.md:55,73,107`. |
| Loading, stale, empty, forbidden and retry | `src/components/ui/AsyncRegion.vue:1` (29 LOC); `src/components/ui/BrowseRefreshNotice.vue:1` (11 LOC); `src/components/ui/BrowseEmpty.vue:1` (13 LOC); `src/components/ui/ForbiddenState.vue:1` (14 LOC); `src/components/ui/SkeletonBlock.vue:1` (170 LOC); `src/components/ui/DocumentLoadingState.vue:1` (93 LOC). | USkeleton / UAlert / UEmpty · partial | ElSkeleton / ElAlert / ElEmpty · partial | Skeleton / Message / empty slot · partial | Preserve stale snapshot, scroll and distinct empty, denied and failed states. `UI_UX_DECISIONS.md:21,36`. |
| Toasts, inbox, push and task tray | `src/components/ui/ToastHost.vue:1` (116 LOC); `src/features/notifications/NotificationCenter.vue:1` (265 LOC); `src/features/notifications/NotificationRows.vue:1` (94 LOC); `src/components/TaskTray.vue:1` (294 LOC); `src/services/backgroundTasks.ts:1` (483 LOC); `src/features/notifications/useNotifications.ts:1` (207 LOC). | useToast / UPopover / UDrawer / UProgress · partial | ElMessage / ElPopover / ElDrawer / ElProgress · partial | Toast / Popover / Drawer / ProgressBar · partial | Toast covers the transient primitive. Persist inbox, preferences, progress/download identity and push permission separately. `UI_UX_DECISIONS.md:94,99–103,112`. |
| Navigation, breadcrumbs and FAB | `src/components/ApplicationShell.vue:1` (93 LOC); `src/components/AppFrame.vue:1` (393 LOC); `src/components/RouteBreadcrumbs.vue:1` (28 LOC); `src/components/ui/BackButton.vue:1` (33 LOC); `src/components/ui/BrowseSplitButton.vue:1` (85 LOC); `src/lib/routeRegistry.ts:1` (723 LOC). | UNavigationMenu / UBreadcrumb / UButtonGroup · partial | ElMenu / ElBreadcrumb / ElButtonGroup · partial | Menubar / Breadcrumb / SplitButton · partial | Real anchors and modified clicks, phone primary bar, Back fallback, focus shortcuts and account layouts. `UI_UX_DECISIONS.md:24–27,35`. |
| Barcode/QR scan, manual entry, hardware wedge and photos | `src/components/Scanner.vue:1` (586 LOC); `src/features/scanner/ScanPanel.vue:1` (444 LOC); `src/lib/scanner.ts:1` (628 LOC); `src/features/scanner/useScanController.ts:1` (337 LOC); `src/components/ui/ImageCrop.vue:1` (303 LOC). | Overlay + decoder · none for scanning | Overlay + decoder · none for scanning | Overlay + decoder · none for scanning | Lazy ZXing WASM; preserve square crop, camera retry/release, image/manual paths, dedup, resolve ambiguities and apply flow-specific scan effects. `UI_UX_DECISIONS.md:99–103`. |
| Record/PDF print and physical labels | `src/features/print/useRecordPrint.ts:1` (108 LOC); `src/components/PdfPreviewDialog.vue:1` (59 LOC); `src/features/documents/savedDocumentExport.ts:1` (22 LOC). Source search `rg -ni '标签打印\|打印标签\|label.?print\|print.?label\|标签纸' frontend/src docs UI_UX_DECISIONS.md DESIGN_SYSTEM.md` found zero matches. Document and table print are documented (`UI_UX_DECISIONS.md:94–96`). | UButton print launcher · none for labels | ElButton print launcher · none for labels | Button print launcher · none for labels | Preserve permission-checked PDF/HTML. Physical barcode labels require a separate decision on symbology, stock dimensions, printing workflow and hardware validation. |
| XLSX, CSV, PDF and import workflow | `src/components/QuickExport.vue:1` (239 LOC); `src/features/export/ReportsView.vue:1` (846 LOC); `src/features/imports/ImportWizard.vue:1` (722 LOC); `src/features/imports/useImportWizard.ts:1` (219 LOC); `src/pages/OpeningImports.vue:1` (4 LOC). | UModal / UFileUpload / UTable / UStepper · partial | ElDialog / ElUpload / ElTable / ElSteps · partial | Dialog / FileUpload / DataTable / Stepper · partial | Server-scoped export, columns and translations, read-only previews, change detection, explicit commit and replay behavior. `UI_UX_DECISIONS.md:84–96`. |
| Accessibility, tooltip and keyboard viewport | `src/components/ui/TooltipHost.vue:1` (115 LOC); `src/directives/tip.ts:1` (37 LOC); `src/lib/tooltip.ts:1` (381 LOC); `src/components/ui/Overlay.vue:1` (446 LOC); `src/composables/useFocusVisibility.ts:1` (143 LOC); `src/composables/useVirtualKeyboard.ts:1` (26 LOC); `src/components/ui/LocationLabel.vue:1` (57 LOC). | UTooltip + Reka primitives · partial | ElTooltip + component ARIA · partial | Tooltip directive + component ARIA · partial | Keep long-press, clipped-only text, focusable disabled reason, short tab sequence, Escape order, meaningful accessible names, reduced motion and live feedback. `DESIGN_SYSTEM.md:35–36,43,82`. |
| Display settings, Chinese chrome and roles | `src/features/settings/DisplaySettingsView.vue:1` (151 LOC); `src/features/settings/useDisplaySettings.ts:1` (82 LOC); `src/styles/foundation.css:1` (2945 LOC); `src/features/application/useApplication.ts:1` (204 LOC); `src/lib/capabilities.ts:1` (45 LOC). | Tailwind variants + UApp zh_cn · partial | Theme variables + ElConfigProvider zh-cn · partial | Token preset + PrimeLocale · partial | Domain labels and machine keys stay independent. Keep density/text scaling, touch floors, capability display and explicit server denial. `UI_UX_DECISIONS.md:5–22,29`. |

## Code displacement estimate

**Assumption** · Physical lines measure the source footprint. The estimates weight generic mechanics in nonoverlapping files, excluding domain controllers, route/history glue, platform adapters, decoder, print logic and global styles. P3 should count application-owned component, adapter and CSS lines alongside behavioral parity.


| Pool · **Assumption** | Existing files · **Verified** | Pool LOC | Estimated share | Gross LOC |
|---|---|---:|---:|---:|
| Tables, generic rows and paging | `src/components/ui/DataTable.vue:1` (1124 LOC), `src/components/ui/DataCell.vue:1` (26 LOC), `src/components/ui/FloatingTableScrollbar.vue:1` (88 LOC), `src/components/ui/SortControl.vue:1` (112 LOC), `src/components/ui/VirtualList.vue:1` (237 LOC), `src/components/ui/BrowseLoadMore.vue:1` (26 LOC), `src/components/ui/ReportTable.vue:1` (579 LOC) | 2,192 | 20%–40% | 438–877 |
| Overlays and feedback | `src/components/ui/Overlay.vue:1` (446 LOC), `src/components/ui/ConfirmDialog.vue:1` (42 LOC), `src/components/ui/PopupMenu.vue:1` (191 LOC), `src/components/ui/DetailPopover.vue:1` (149 LOC), `src/components/ui/ToastHost.vue:1` (116 LOC), `src/components/ui/SkeletonBlock.vue:1` (170 LOC), `src/components/ui/AsyncRegion.vue:1` (29 LOC), `src/components/ui/BrowseEmpty.vue:1` (13 LOC) | 1,156 | 35%–55% | 405–636 |
| Selectors, filter chrome and fields | `src/components/ui/SearchSelect.vue:1` (524 LOC), `src/components/ui/RemoteSelect.vue:1` (134 LOC), `src/components/ui/HierarchyFilter.vue:1` (392 LOC), `src/components/ui/SearchField.vue:1` (28 LOC), `src/components/ui/FormField.vue:1` (45 LOC), `src/components/ui/DateField.vue:1` (80 LOC), `src/components/ui/FilterDisclosure.vue:1` (35 LOC), `src/components/ui/ViewModeToggle.vue:1` (29 LOC), `src/components/ui/UiButton.vue:1` (65 LOC), `src/components/ui/IconButton.vue:1` (41 LOC) | 1,373 | 30%–50% | 412–686 |
| Media/upload presentation | `src/components/ItemGallery.vue:1` (183 LOC), `src/components/ItemLightbox.vue:1` (208 LOC), `src/components/Attachments.vue:1` (380 LOC) | 771 | 20%–40% | 154–308 |
| Total | 28 distinct files | 5,492 | weighted | 1,409–2,507 |

**Hypothesis** · Nuxt UI could displace 1,409–2,507 existing lines gross. With an assumed 300–650 new app-owned lines for integration and replacement layout, the endpoint scenarios give 759–2,207 net lines. Extra wrapper complexity can erase the savings. Use P3 evidence to update both input ranges.

## Appendix A — source footprint

**Verified** · Counts use git ls-files -z src and Python len(read_bytes().splitlines()) from the reference frontend root. Each name is relative to its directory heading with line 1 as the source anchor. The bracketed number is LOC.

| Directory | Files | LOC |
|---|---:|---:|
| `src` | 4 | 235 |
| `src/components` | 15 | 3,172 |
| `src/components/filters` | 3 | 417 |
| `src/components/ui` | 63 | 9,436 |
| `src/composables` | 19 | 2,832 |
| `src/directives` | 1 | 37 |
| `src/features/activities` | 9 | 2,082 |
| `src/features/activityTypes` | 2 | 492 |
| `src/features/application` | 1 | 204 |
| `src/features/attachments` | 1 | 393 |
| `src/features/batches` | 2 | 720 |
| `src/features/conversions` | 2 | 490 |
| `src/features/counts` | 9 | 4,339 |
| `src/features/dashboard` | 3 | 1,527 |
| `src/features/documents` | 13 | 7,575 |
| `src/features/drafts` | 5 | 2,101 |
| `src/features/expiry` | 6 | 1,765 |
| `src/features/export` | 5 | 1,610 |
| `src/features/imports` | 3 | 979 |
| `src/features/inventory` | 5 | 2,287 |
| `src/features/items` | 13 | 3,779 |
| `src/features/loans` | 5 | 959 |
| `src/features/more` | 4 | 362 |
| `src/features/movements` | 10 | 5,099 |
| `src/features/notifications` | 6 | 898 |
| `src/features/opening` | 2 | 1,423 |
| `src/features/pending` | 5 | 976 |
| `src/features/print` | 1 | 108 |
| `src/features/references` | 7 | 1,566 |
| `src/features/scanner` | 2 | 781 |
| `src/features/settings` | 5 | 785 |
| `src/features/setup` | 3 | 515 |
| `src/features/units` | 2 | 821 |
| `src/features/warehouses` | 5 | 1,454 |
| `src/lib` | 62 | 7,985 |
| `src/pages` | 30 | 901 |
| `src/services` | 9 | 1,368 |
| `src/styles` | 8 | 11,819 |
| Total | 350 | 84,292 |

### `src`

- `App.vue` [190], `env.d.ts` [1], `main.ts` [11], `router.ts` [33]

### `src/components`

- `AppFrame.vue` [393], `ApplicationShell.vue` [93], `Attachments.vue` [380], `DashboardSection.vue` [92], `EnvironmentBadge.vue` [14]
- `InventoryIcon.vue` [95], `ItemGallery.vue` [183], `ItemImage.vue` [230], `ItemLightbox.vue` [208], `PdfPreviewDialog.vue` [59]
- `QuickExport.vue` [239], `RouteBreadcrumbs.vue` [28], `Scanner.vue` [586], `StockDetails.vue` [278], `TaskTray.vue` [294]

### `src/components/filters`

- `BrowseFilters.vue` [323], `GroupByFilter.vue` [64], `ItemStatusFilter.vue` [30]

### `src/components/ui`

- `AsOfFilter.vue` [89], `AsyncImage.vue` [211], `AsyncRegion.vue` [29], `BackButton.vue` [33], `BrowseCard.vue` [80]
- `BrowseChip.vue` [30], `BrowseEmpty.vue` [13], `BrowseLoadMore.vue` [26], `BrowseOverflowMenu.vue` [7], `BrowseRefreshNotice.vue` [11]
- `BrowseResultSummary.vue` [91], `BrowseSplitButton.vue` [85], `BrowseToolbar.vue` [354], `CardFields.vue` [202], `ColumnSettings.vue` [228]
- `ConfirmDialog.vue` [42], `DataCell.vue` [26], `DataTable.vue` [1,124], `DateField.vue` [80], `DetailPopover.vue` [149]
- `DisclosureIcon.vue` [16], `DisclosureSection.vue` [47], `DocumentLoadingState.vue` [93], `FilterDisclosure.vue` [35], `FilterPanel.vue` [298]
- `FilterRailEdge.vue` [51], `FloatingTableScrollbar.vue` [88], `ForbiddenState.vue` [14], `FormField.vue` [45], `GroupTotals.vue` [153]
- `HierarchyFilter.vue` [392], `IconButton.vue` [41], `ImageCrop.vue` [303], `ItemCard.vue` [90], `ItemLine.vue` [37]
- `LocationEndpoint.vue` [126], `LocationLabel.vue` [57], `MovementHistoryTable.vue` [670], `MultiLocationEndpoint.vue` [68], `NativeStatusBadge.vue` [16]
- `Overlay.vue` [446], `PageHeader.vue` [20], `PeriodEditor.vue` [89], `PeriodFilter.vue` [265], `PopupMenu.vue` [191]
- `QuantitySummary.vue` [117], `RecordRef.vue` [64], `RecoverySummary.vue` [409], `RemoteSelect.vue` [134], `ReportTable.vue` [579]
- `ReturnToTop.vue` [50], `RowFieldsSheet.vue` [40], `SearchField.vue` [28], `SearchSelect.vue` [524], `SkeletonBlock.vue` [170]
- `SortControl.vue` [112], `ToastHost.vue` [116], `TooltipHost.vue` [115], `UiButton.vue` [65], `UnitText.vue` [21]
- `UnitValues.vue` [65], `ViewModeToggle.vue` [29], `VirtualList.vue` [237]

### `src/composables`

- `scrollSurface.ts` [83], `useAnchoredPopup.ts` [346], `useArrayTableSort.ts` [60], `useBackNavigation.ts` [23], `useBrowseSelection.ts` [78]
- `useBrowseViewMode.ts` [126], `useCapabilities.ts` [12], `useColumnPreferences.ts` [366], `useExpandedEditor.ts` [39], `useFilterRailPreference.ts` [217]
- `useFloatingScrollbar.ts` [176], `useFocusVisibility.ts` [143], `useFormValidation.ts` [76], `useOverflowEdges.ts` [156], `useReportGroups.ts` [496]
- `useResponsiveLayout.ts` [73], `useStickyGroupRows.ts` [284], `useTextOverflow.ts` [52], `useVirtualKeyboard.ts` [26]

### `src/directives`

- `tip.ts` [37]

### `src/features/activities`

- `ActivitiesPage.vue` [55], `ActivitiesView.vue` [796], `ActivityCell.vue` [66], `ActivityEditor.vue` [151], `activityColumns.ts` [69]
- `activityRoutes.ts` [23], `useActivitiesController.ts` [458], `useActivityEditor.ts` [373], `useLinkedActivity.ts` [91]

### `src/features/activityTypes`

- `ActivityTypesView.vue` [334], `useActivityTypesController.ts` [158]

### `src/features/application`

- `useApplication.ts` [204]

### `src/features/attachments`

- `useAttachments.ts` [393]

### `src/features/batches`

- `BatchDetailView.vue` [327], `useBatchDetailController.ts` [393]

### `src/features/conversions`

- `ConversionEditor.vue` [254], `useConversionEditor.ts` [236]

### `src/features/counts`

- `CountEditorPage.vue` [34], `CountEditorView.vue` [1,314], `CountSummary.vue` [133], `CountWorkspace.vue` [1,292], `NativeCountAllocations.vue` [89]
- `SerialCountChecklist.vue` [284], `countEditorColumns.ts` [84], `countModel.ts` [128], `useCountEditor.ts` [981]

### `src/features/dashboard`

- `DashboardPage.vue` [24], `DashboardView.vue` [1,036], `useDashboardController.ts` [467]

### `src/features/documents`

- `AllocationSummary.vue` [710], `InboundSerialField.vue` [131], `OperationEditorPage.vue` [38], `OperationEditorView.vue` [1,561], `OperationLines.vue` [2,589]
- `TransactionContext.vue` [185], `creationFormPresentation.ts` [111], `nativeEditor.ts` [472], `operationCodec.ts` [199], `operationModel.ts` [427]
- `operationRoutes.ts` [10], `savedDocumentExport.ts` [22], `useOperationEditor.ts` [1,120]

### `src/features/drafts`

- `NativeRecordCell.vue` [173], `NativeRecordsPage.vue` [39], `NativeRecordsView.vue` [1,323], `nativeRecordColumns.ts` [136], `useNativeRecords.ts` [430]

### `src/features/expiry`

- `ExpiryBrowseFilters.vue` [69], `ExpiryBrowsePage.vue` [31], `ExpiryBrowseView.vue` [984], `ExpiryCell.vue` [95], `expiryColumns.ts` [111]
- `useExpiryBrowse.ts` [475]

### `src/features/export`

- `ReportsPage.vue` [37], `ReportsView.vue` [846], `useQuickExport.ts` [242], `useReportController.ts` [476], `watchedExport.ts` [9]

### `src/features/imports`

- `ImportWizard.vue` [722], `itemConfig.ts` [38], `useImportWizard.ts` [219]

### `src/features/inventory`

- `StockBrowsePage.vue` [49], `StockBrowseView.vue` [1,237], `StockCell.vue` [159], `stockColumns.ts` [272], `useStockBrowseController.ts` [570]

### `src/features/items`

- `ItemConversions.vue` [81], `ItemEditorPage.vue` [17], `ItemEditorView.vue` [148], `ItemFields.vue` [228], `ItemPicker.vue` [1,365]
- `ProductDetailPage.vue` [36], `ProductDetailView.vue` [627], `barcodeInput.ts` [11], `itemDetailColumns.ts` [162], `itemPickerColumns.ts` [59]
- `useItemEditor.ts` [475], `useItemPicker.ts` [261], `useProductDetail.ts` [309]

### `src/features/loans`

- `LoanDetailPage.vue` [28], `LoanDetailView.vue` [408], `RelatedLoanPreview.vue` [227], `useLoanDetail.ts` [242], `useRelatedLoans.ts` [54]

### `src/features/more`

- `MorePage.vue` [10], `MoreView.vue` [181], `useLogoutController.ts` [52], `useMoreController.ts` [119]

### `src/features/movements`

- `ItemGroupLines.vue` [49], `OperationBrowseFilters.vue` [210], `OperationBrowsePage.vue` [44], `OperationBrowseView.vue` [2,505], `OperationItemCell.vue` [264]
- `OperationRecordCell.vue` [145], `movementSummary.ts` [201], `operationColumns.ts` [569], `useMovementHistory.ts` [233], `useOperationBrowse.ts` [879]

### `src/features/notifications`

- `NotificationCenter.vue` [265], `NotificationRows.vue` [94], `NotificationsPage.vue` [99], `PushPrompt.vue` [141], `model.ts` [92]
- `useNotifications.ts` [207]

### `src/features/opening`

- `OpeningEditorView.vue` [781], `useOpeningEditor.ts` [642]

### `src/features/pending`

- `PendingCell.vue` [44], `PendingPage.vue` [27], `PendingView.vue` [623], `pendingColumns.ts` [37], `usePendingController.ts` [245]

### `src/features/print`

- `useRecordPrint.ts` [108]

### `src/features/references`

- `CategoriesPage.vue` [309], `CategoryField.vue` [141], `CategoryFormFields.vue` [66], `UnitField.vue` [154], `useCategoriesController.ts` [535]
- `useFilterChoices.ts` [77], `useReferenceCreation.ts` [284]

### `src/features/scanner`

- `ScanPanel.vue` [444], `useScanController.ts` [337]

### `src/features/settings`

- `DisplaySettingsPage.vue` [8], `DisplaySettingsView.vue` [151], `NotificationSettingsPage.vue` [192], `useDisplaySettings.ts` [82], `useNotificationSettings.ts` [352]

### `src/features/setup`

- `ConfigurationPage.vue` [8], `ConfigurationView.vue` [268], `useConfiguration.ts` [239]

### `src/features/units`

- `UnitsView.vue` [603], `useUnitsController.ts` [218]

### `src/features/warehouses`

- `NativeWarehousesPage.vue` [53], `NativeWarehousesView.vue` [589], `useNativeWarehouses.ts` [739], `warehouseColumns.ts` [55], `warehouseRoute.ts` [18]

### `src/lib`

- `api.ts` [159], `appNavigation.ts` [193], `browseDefaults.ts` [108], `browseMemory.ts` [665], `browseQuery.ts` [51]
- `browserRecovery.ts` [173], `capabilities.ts` [45], `cardLayout.ts` [68], `catalogPresentation.ts` [116], `categoryRename.ts` [21]
- `conversionText.ts` [30], `dataTable.ts` [314], `debouncedSearch.ts` [32], `displayPreferences.ts` [100], `environment.ts` [59]
- `expiryDuration.ts` [17], `exportColumns.ts` [25], `filterPanelSession.ts` [8], `filterPopoverPlacement.ts` [62], `filterPresentation.ts` [212]
- `formatQuantity.ts` [15], `groupBy.ts` [48], `groupColumns.ts` [38], `hierarchySelection.ts` [53], `imageCropBounds.ts` [53]
- `installGuidance.ts` [23], `itemImages.ts` [72], `itemSummary.ts` [11], `kindIcons.ts` [19], `nativeEditorRoute.ts` [51]
- `nativeNavigation.ts` [62], `nativeTime.ts` [121], `overlayHistory.ts` [143], `overlayLayers.ts` [41], `overlayStage.ts` [7]
- `presentationLabels.ts` [184], `pwa.ts` [174], `quantityConversion.ts` [84], `recoveryNavigation.ts` [39], `relatedLoanPresentation.ts` [11]
- `reportCells.ts` [170], `reportContract.ts` [590], `reportExportColumns.ts` [195], `reportFilters.ts` [375], `reportQuery.ts` [387]
- `routeBreadcrumbLabel.ts` [45], `routeProgress.ts` [37], `routeRegistry.ts` [723], `routeSelection.ts` [65], `scanner.ts` [628]
- `searchMatch.ts` [18], `serviceFailure.ts` [20], `sessionState.ts` [3], `sitePeriod.ts` [45], `stockEffectLabel.ts` [9]
- `stockPresentation.ts` [69], `tooltip.ts` [381], `uiPreferences.ts` [257], `unitBrowse.ts` [36], `units.ts` [76]
- `updateSafety.ts` [11], `warehouseLabel.ts` [138]

### `src/pages`

- `Activities.vue` [80], `ActivityTypes.vue` [6], `AuthComplete.vue` [8], `BatchDetail.vue` [44], `Categories.vue` [9]
- `Dashboard.vue` [18], `Expiry.vue` [45], `Imports.vue` [4], `Inventory.vue` [51], `ItemDetail.vue` [48]
- `LoanDetail.vue` [33], `Loans.vue` [4], `More.vue` [10], `Movements.vue` [4], `NativeOperation.vue` [97]
- `NativeRecords.vue` [49], `NewItem.vue` [26], `NotFound.vue` [11], `NotificationSettings.vue` [4], `Notifications.vue` [4]
- `OpeningImports.vue` [4], `Operations.vue` [57], `Pending.vue` [34], `Reconciliation.vue` [118], `Reports.vue` [28]
- `Settings.vue` [7], `Setup.vue` [7], `Units.vue` [8], `WarehouseDetail.vue` [4], `Warehouses.vue` [79]

### `src/services`

- `activityTypes.ts` [43], `backgroundTasks.ts` [483], `confirm.ts` [27], `contracts.ts` [442], `frappePlatform.ts` [27]
- `frappeServices.ts` [217], `itemArtwork.ts` [13], `toast.ts` [43], `units.ts` [73]

### `src/styles`

- `app.css` [7], `browse.css` [4,000], `cards.css` [1,087], `data-table.css` [1,601], `forms.css` [1,479]
- `foundation.css` [2,945], `tooltip.css` [86], `utilities.css` [614]
