# M7 design system

**Recommendation · Phase 0 draft for root freeze.** This document sets shared tokens and geometry. [UI/UX](UI_UX.md) sets interaction and [the M7 addendum](../project/contracts/M7.md) sets wire rules. Sources for the visual dimensions are the original `DESIGN_SYSTEM.md:7–14,43,49–74` and the gap ledger G-085–092, G-115–137, G-195–213. The existing app pins the library at 4.13.1. [D-078](../project/DECISIONS.md#L733) · [Package manifest](../../kufang/package.json#L16)

## Tokens, typography and environment

**Recommendation (G-085–092, G-115, G-134–137).** Define one semantic CSS token source. Theme colors live under a single jade theme key and feed Tailwind/Nuxt UI aliases. Density, type, shape, motion and layer tokens live outside that theme selector. Apply them at the app and portal roots. Future palette entries may replace only color roles. Keep artwork, image and camera colors intact. Reuse tokens in admin, print where applicable, and editor surfaces. [Existing app CSS](../../kufang/resources/css/app.css#L1) · [Nuxt palette bridge](../../kufang/resources/css/nuxt-palette.css)

| Color role | Jade default and use |
| --- | --- |
| Brand / on-brand | `#28684e` over white or with white text. Use for shell chrome and primary actions. |
| Brand hover, tint | `#1f533f` and `#e9f3ee`. Tint for selected rows and historical-context surfaces with dark jade text. |
| Canvas, surface, raised, ink, secondary | `#f5f7f5`, `#ffffff`, `#ffffff`, `#192820`, `#52645a`. Use an opaque raised surface for pinning or overlays. |
| Separator, interactive boundary, focus | `#d8e1db` decorative separator, `#77877d` control outline, `#216347` focus with surface offset. Use a two-pixel outline with two-pixel gap, using an on-brand outline on dark chrome. |
| Semantic text and tint pairs | Success `#225c43` / `#e9f3ee`, warning `#794601` / `#fff3d9`, danger `#962d2a` / `#fceceb`, info `#285581` / `#eaf2fa`. Pair status with label or icon. |
| Scrim and elevation | Black at 40% opacity for modal scrim. One low-elevation border/shadow for sticky chrome only when stuck and a stronger elevation for menus, sheets and lightbox. |

**Recommendation.** Use the existing CJK-capable stack with system fallbacks (PingFang SC, Microsoft YaHei when installed, then Noto Sans CJK SC and system sans). Establish 11/12/13/14/18/24 CSS px for micro/small/label/body/section/heading, 22 px phone heading and 16 px minimum editable input. Use body line-height 1.45 and heading 1.25. The existing normal/large choice applies independent multipliers 1/1.125 to all type, including teleport and overlay content. Use tabular numerals for quantities/time and monospace where useful for identifiers. Permit wrapping above density targets to fit zoom, long Chinese text and keyboard focus. Specify radii 0/3/6/8/12/18/999 px for flush/mark/chip/inner/control/card/pill. Motion is 90/140 ms using opacity and transform, reduced to immediate under reduced motion, without delaying input/dismissal. Test final color pairings at WCAG AA (4.5:1 ordinary text, 3:1 large text and meaningful control boundaries), including disabled-reason affordances and focus against every surface. [M6 accessibility gate](../project/contracts/M6.md#L129)

**Recommendation.** Derive identity from explicit deployment configuration. Non-production badge text is 开发 (blue `#245b9e`), 演示 (amber `#8a4b08`) or 预发布 (violet `#593d8c`), with white text and matching accessible name. Use the same badge on login and authenticated shell. Production uses jade chrome with no badge. Unknown or omitted values use the production presentation. Show the configured environment only, without deriving it from a hostname or changing authorization. [D-055](../project/DECISIONS.md#L401) · [Gap ledger G-009/G-087](../project/briefs/M7-orchestrator.md#inputs)

## Density

**Recommendation (G-017, G-088, G-091, G-116–133, G-160, G-197–201, G-211–213).** Default to 均衡. Four column values are in CSS px. Row heights are geometry targets at normal text with ordinary single/two-line content. Fixed sticky group heights do not change when stuck. Phone/coarse targets always override any smaller fine-pointer control token. [Original `DESIGN_SYSTEM.md:49–74` cited in the M7 brief](../project/briefs/M7-orchestrator.md#inputs) · [R12](../project/contracts/M7.md#r12--display-and-saved-views)

| Token | 超紧凑 `xcompact` | 紧凑 `compact` | 均衡 `balanced` | 宽松 `spacious` |
| --- | ---: | ---: | ---: | ---: |
| Fine-pointer control | 28 | 32 | 36 | 44 |
| Table body row, approx. | 28 | 33 | 43 | 73 |
| Cell padding block × inline | 3 × 6 | 4 × 8 | 5 × 10 | 12 × 16 |
| Cell thumbnail | 20 | 24 | 32 | 48 |
| Fine-pointer cell control | 20 | 24 | 32 | 36 |
| Desktop gutter | 12 | 18 | 24 | 32 |
| Filter-rail check row | 24 | 28 | 32 | 36 |
| Preferred card width | 140 | 160 | 200 | 280 |
| Phone/coarse control min | 44 | 44 | 44 | 48 |
| Phone item list row, approx. | 57 | 72 | 106 | 120 |
| Phone item list thumbnail | 40 | 48 | 64 | 80 |
| Phone document list row, approx. | 52 | 64 | 83 | 96 |
| Phone gutter | 10 | 12 | 16 | 20 |

**Recommendation.** Phone <600, tablet 600–1023 and desktop ≥1024. Use bottom navigation below 1024 and desktop navigation from 1024. Geometry that follows pointer modality uses coarse-pointer media queries too. Phone chips use a 32 px visual band with reachable removal controls and adequate separating hit areas. Stock cards use square contain imagery, two columns at 390 px and single-column fallback when accessible text width requires it. Compact item list uses name and quantity on one line and metadata on line two, with at least 6 px clear space before 更多. Document rows keep complete label/value pairs where possible. Compact desktop draft rows target 30/37 px, place tree rows 27/33 px. Roomier density can use two lines. Indent hierarchy by 10 px per level, cap at 40 px on desktop. Search, result header, picker and workspace gutters inherit the applicable scale. Equal-height split segments stretch to one container height. [Original geometry](../project/briefs/M7-orchestrator.md#inputs)

**Recommendation.** Measure app bar, sticky toolbar and bottom nav via observed element sizes and safe-area insets. Sticky order inside table is base pinned cells 7, group levels 8–9, their pinned intersections 10 and column headers 11. Keep table content in its own stacking context below sticky chrome 20, FAB 25, app navigation 30, menus 40, dialogs 50, then toast 60. Nested menus/tooltips inside dialogs layer above their invoking dialog. Table separators are horizontal, separate borders with zero spacing. Group row is 40 px fine pointer, ≥44 px coarse. Pin required identity and selection only while table overflows, and unpin if together they exceed 45% of phone scrollport. Keep media outside the pin. Give desktop left/right 80%-width scroll advances and a proxy bar only if native bar is out of view. Phone uses real overflow fades, with native touch scroll. Collapsed filter rail edge 28 px; picker collapsed rail track 40 px; review strip 28 px with 12 px visual affordance and actual accessible target. Place the FAB 12 px above measured navigation, primary face ≥48 px, split menu ≥44 px and return-to-top 8 px above. Scanner square cap is `min(100%, 42dvh, 420px)`. [G-091, G-121–133](../project/briefs/M7-orchestrator.md#inputs)

## Component inventory

**Verified.** The gap study's local package inspection of Nuxt UI 4.13.1 found stock table state for sorting, pinning, visibility and sizing, and primitive support for dialogs, menus, form fields and asynchronous options. Table state alone supplies neither resize handles nor scoped group rows. The current app registers UApp and Simplified Chinese locale. [Nuxt pin](../../kufang/package.json#L16) · [UApp setup](../../kufang/resources/js/App.vue#L1) · [Gap research input](../project/briefs/M7-orchestrator.md#inputs)

| Shared component (Recommendation) | Nuxt UI 4.13.1 primitive and app responsibility |
| --- | --- |
| Operator shell, environment and navigation | UButton, UBadge and UDropdownMenu over custom measured header, bottom links, breadcrumbs, More tiles and FAB. Keep actual anchor semantics and measured focus offsets. |
| DataTable, registry, cell, group row, scroll bar | UTable/TanStack manual sorting, pinning and column state where renderer permits. App applies registry widths and pointer/keyboard resizing, roving focus and server grouping. Use a custom semantic table renderer if spanning/sticky rows cannot fit the slot template. Optional virtualization must preserve focus, page semantics and pinning. |
| Browse toolbar, chips, hierarchy, date, sort | UInput, UButton, UBadge, UPopover, UDropdownMenu and UTree. App owns URL, history, scan integration, staged filter values, applied chips, disjoint sort controls and native date wrapper. |
| Result summary, layouts, columns, row fields | UButton, UCheckbox, UTabs or segmented ARIA radio controls, UCard and UScrollArea. Custom registry controller, result summaries, table/list/card presentations, responsive field roles, overflow sheet and load more. |
| Overlay, confirm, menu, disclosure, tooltip | UModal, UDrawer, UPopover, UDropdownMenu, UAccordion, UTooltip. Custom coordinator owns nested inertness, Back/Escape, no tap-through, focus restore, viewport anchors and disabled-reason wrapper. |
| Async state, forms and toast | USkeleton, UEmpty, UAlert, UFormField and UToast. App owns status machine, private-state clearing, first-invalid focus and existing localized server outcomes. One announcer/host. |
| ItemImage, gallery, lightbox, files | UCarousel, UModal and UFileUpload primitives. Custom authenticated image source with reserved contain box, shared generated neutral placeholders, permission-safe full preview, ≥44px thumbnail strip, keys/swipe and existing upload transport. |
| Quantity, path, endpoint and status | UBadge, UIcon, UPopover and UTooltip. Custom exact-decimal and per-unit presenters, code/name path segments, distinct physical/custody/condition/outside roles, typed event/icon registry and accessible mixed-unit disclosure. |
| Inbox, job tray and progress | UProgress, UBadge, UDrawer and UPopover. Custom authorized owner poll/restore, read/unread state, progress, stage, attempt, retry/download and local dismiss. |
| Picker, scanner, review and editors | UInputMenu for remote labels, UFormField, UAccordion, UModal/UDrawer. Custom paginated item/place picker, hardware/camera scan, allocation eligibility, repeated line grid, review and domain command composables. |
| Record print and PDF | Custom print CSS and the existing native generator. Respect chosen paper, repeated titles/headers and item name over continued lines, signed copy and links. Use separate Letter slip print styling and installed CJK fallback. |

**Recommendation.** Pair Chinese labels with semantic controls and status. Hide duplicate icon announcements, label every icon-only button and keep separate external, export, report and download icons. Collapse/expand uses a chevron, with SVG sort indicators and stable sort gutter. Shared quantity presenter formats precise decimal text without floating-point conversion and displays `−` for negative. Keep photos and loaded skeletons the same size. Test long Chinese names, clipped values, density changes independent of type, cross-breakpoint retained state, and focus/scroll after asynchronous layouts. [M7 exit gate](../project/briefs/M7-orchestrator.md#exit-gate)
