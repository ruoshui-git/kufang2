<script setup lang="ts">
import BrowseLightbox from './BrowseLightbox.vue'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { errorMessage, handleAccessError, type ApiError } from '../../api'
import ExportQueue from '../ExportQueue.vue'
import BrowseItems from './BrowseItems.vue'
import BrowseTable from './BrowseTable.vue'
import BrowseTotals from './BrowseTotals.vue'
import SaveBrowseView from './SaveBrowseView.vue'
import StageSelection from './StageSelection.vue'
import { selectionLabels, type SelectionRowId, type StageHandoff } from './stageSelection'
import StockCategoryRail from './StockCategoryRail.vue'
import StockFilters from './StockFilters.vue'
import { defaultColumns, useBrowseDisplay } from './browseDisplay'
import { browseEntries } from './browseGroups'
import { documentHref, lensCell, lensColumns, lensDisplayKeys, lensQuery, lensSpec } from './lensRegistry'
import { saveStockPosition, stockPositionProof, takeStockPosition, type StockPosition } from './stockPosition'
import { identity, sortsFor, stockUrl, useOperatorBrowse } from './stockQuery'
import {
  arrangeColumns, cellText, columnKeys, columnsFor, formatColumn, itemLink, layoutOptions, stockColumns, stockFilterLabels, itemStatusOptions, statusOptions, trackingOptions,
  type BrowseColumn, type BrowseLayout, type ColumnKey, type OperatorResult, type OperatorRow, type PrefixGroup, type StockQuery, type StockUi,
} from './stockRegistry'
import ScanLookup from '../ScanLookup.vue'
import { siteTime, unitName } from '../../locale'
import { filterLabels, reportDefaults, reportPath, views } from '../../reportBrowse'
import type { Category, ScanMatch, Session } from '../../wire'

const props = defineProps<{ session: Session; data: OperatorResult; stockUi?: StockUi }>()
const view = props.data.view
const stock = view === 'stock'
const title = view === 'movements' ? '货物流动' : view === 'counts' ? '盘点记录' : views[view]
const state = useOperatorBrowse(() => props.data, projection, rememberPosition)
const { apply, data: result, criteria, appliedCriteria, busy, moreBusy, failure, moreFailure, restarted, selected, collapsed, revision, historical,
  focusKey, pages, request } = state
const grain = computed(() => typeof criteria.value.layout === 'string' ? criteria.value.layout
  : ['locationDetail', 'lotDetail', 'serialDetail'].filter(key => criteria.value[key] === true).join('-') || 'item')
const { display, layout, widths } = useBrowseDisplay<string>(() => props.session.accountId, view, () => grain.value, stock ? columnKeys : lensDisplayKeys(view))
const visible = computed(() => displayColumns(layout.value, appliedCriteria.value))
const lens = computed(() => view === 'stock' ? undefined : lensSpec(view, criteria.value))
const availableColumns = computed(() => lens.value?.keys ?? columnsFor(criteria.value))
const sortOptions = computed(() => lens.value?.sorts ?? sortsFor(criteria.value))
const activeLens = computed(() => view === 'stock' ? undefined : lensSpec(view, appliedCriteria.value))
const identityColumn = computed(() => activeLens.value?.identity ?? 'itemName')
const fieldLabels: Record<string, string> = { ...filterLabels, ...stockFilterLabels, kinds: '业务类型', typeId: '活动类型', includeArchived: '包含已归档' }
const documentGrain = view === 'loans' || view === 'movements'
const showSearch = view !== 'activities'
const hasFacet = view === 'movements' || view === 'loans'
const facetLabels: Record<string, string> = {
  receipt: '入库', transfer: '移库', issue: '出库', checkout: '借出', settle: '归还结算',
  damage: '报损', repair: '修复', opening_declaration: '声明期初', reverse: '冲销', correction: '更正',
  provenance: '来源更正', custody_recovery: '找回', outstanding: '未归还', settled: '已结清', all: '全部',
}
const facets = computed(() => {
  const buckets = result.value?.operator.facets[view === 'loans' ? 'states' : 'kinds']
  return Array.isArray(buckets) ? buckets as { key: string; count: string }[] : []
})
const kinds = computed(() => Array.isArray(criteria.value.kinds) ? criteria.value.kinds
  : typeof criteria.value.kind === 'string' ? [criteria.value.kind] : [])
const lensGrain = [{ value: 'records', label: '单据' }, { value: 'lines', label: '明细' }]
const unitLabels = computed(() => props.stockUi?.unitLabels ?? {})
const stockRegistry = computed(() => ({
  ...stockColumns,
  locationCount: {
    ...stockColumns.locationCount,
    href(row: OperatorRow) {
      const itemId = Array.isArray(row.id) ? row.id[1] : null
      if (!itemId || row.cells.locationCount === '1' || row.cells.locationCount == null) return
      const { asOf, asOfDay, placeId, placeIds } = result.value?.query ?? {}
      return reportPath('/browse/locations', { profile: 'operator', itemId, asOf, asOfDay, placeId, placeIds })
    },
  },
  baseUnit: { ...stockColumns.baseUnit, format: (row: OperatorRow) => unitLabel(String(row.cells.baseUnit ?? '—')) },
  ...Object.fromEntries((['available', 'loaned', 'damaged', 'total'] as const).map(key => [key, {
    ...stockColumns[key],
    format: (row: OperatorRow, style: typeof layout.value) => style === 'table' ? cellText(row, key, style)
      : [cellText(row, key, 'table'), unitLabel(String(row.cells.baseUnit ?? ''))].filter(Boolean).join(' '),
  }])),
}))
const registry = computed<Record<string, BrowseColumn>>(() => activeLens.value
  ? Object.fromEntries(Object.entries(activeLens.value.registry).map(([key, definition]) => [key, {
      ...definition, format: (row: OperatorRow, layout: BrowseLayout) => lensCell(row, definition, layout, key, unitLabels.value),
    }]))
  : stockRegistry.value)
const draftRegistry = computed<Record<string, BrowseColumn>>(() => lens.value?.registry ?? stockColumns)
const entries = computed(() => {
  if (!result.value) return []
  const groupBy = result.value.query.groupBy
  return browseEntries(result.value, collapsed.value).map(entry => {
    if (!entry.group || !Array.isArray(groupBy) || groupBy[entry.group.key.length - 1] !== 'baseUnit') return entry
    return { ...entry, group: { ...entry.group, label: unitLabel(entry.group.label) } }
  })
})
const sortable = computed(() => sortOptions.value.map(option => option.value))
const awaitingResult = computed(() => busy.value || !!failure.value)
const categoryIds = computed(() => Array.isArray(criteria.value.categoryIds) ? criteria.value.categoryIds : [])
const createMenu = [{ label: '物品目录', to: '/admin/catalog', external: true, icon: 'i-lucide-library' }]
const exportOpen = ref(false)
const exportQuery = computed(() => {
  if (!result.value || awaitingResult.value) return undefined
  const query = result.value.query
  const fields = visible.value.flatMap(key => registry.value[key].exportKeys)
  const columns = [...new Set([...fields, ...(Array.isArray(query.groupBy) ? query.groupBy : [])])]
  return columns.length ? { ...query, columns } : undefined
})
const moreMenu = computed(() => [
  { label: '清除筛选', icon: 'i-lucide-filter-x', disabled: chips.value.length === 0, onSelect: clearFilters },
  { label: '恢复默认', icon: 'i-lucide-rotate-ccw', disabled: !changed.value, onSelect: reset },
  ...(props.stockUi?.export ? [{ label: '导出', icon: 'i-lucide-download', disabled: !exportQuery.value, onSelect: () => { exportOpen.value = true } }] : []),
])
const sortMenu = computed(() => sortOptions.value.map(option => ({
  label: option.label, type: 'checkbox' as const, checked: (criteria.value.sort ?? reportDefaults(view).sort) === option.value,
  onSelect: () => sort(option.value),
})))
const labels = ref<Record<string, string>>({})
const columnOpen = ref(false)
const columnDraft = ref<string[]>([])
const scanOpen = ref(false)
const detail = ref<OperatorRow>()
const lightbox = ref<{ url: string; name: string }>()
const search = ref(String(criteria.value.q ?? ''))
const selectionMode = ref(false)
const selectionActions = computed(() => (props.stockUi?.selection ?? []).filter(action => !criteria.value.stockless || action === 'receipt'))
const stagedSelection = ref<StageHandoff>()
const selectedIds = computed(() => result.value?.rows.filter(row => selected.value.has(identity(row.id))).map(row => row.id) ?? [])
const searchSession = ref(false)
const browse = ref<HTMLElement>()
let position: { url: string; key: string; saved: StockPosition } | undefined
let focusedRow: string | null = null
let scrollTimer: ReturnType<typeof setTimeout> | undefined
let debounce: ReturnType<typeof setTimeout> | undefined

function displayColumns(style: BrowseLayout, query: StockQuery) {
  const preference = display.value.columns[style] ?? defaultColumns<string>()
  if (view !== 'stock') return lensColumns(view, query, style, preference)
  return arrangeColumns(style, query, preference as ReturnType<typeof defaultColumns<ColumnKey>>)
}

function projection() {
  const selectedColumns = layoutOptions.flatMap(option => displayColumns(option.value, criteria.value))
  const definitions = lens.value?.registry ?? stockColumns as Record<string, BrowseColumn>
  return [...new Set([...selectedColumns.flatMap(key => definitions[key].fields), ...(criteria.value.columns as string[] ?? [])])]
}

function unitLabel(code: string) {
  return unitLabels.value[code] ?? unitName(code)
}

function rowHref(row: OperatorRow) {
  if (identityColumn.value !== 'itemName') return documentHref(row)
  const item = Array.isArray(row.id) ? row.id[1] : row.cells.itemName ? row.links.find(link => link.href.startsWith('/items/'))?.href.split('/')[2] : null
  return itemLink(row)?.href ?? (props.stockUi?.catalog && item ? `/admin/catalog/items/${encodeURIComponent(item)}` : undefined)
}

function chooseCategory(ids: string[], category: Category) {
  applyFilters({ ...criteria.value, categoryIds: ids.length ? ids : null }, { [category.id]: category.label })
}

function chooseFacet(key: string) {
  if (view === 'loans') {
    applyFilters({ ...criteria.value, state: key })
  } else {
    const selected = key === 'all' ? [] : kinds.value.includes(key) ? kinds.value.filter(kind => kind !== key) : [...kinds.value, key]
    applyFilters({ ...criteria.value, kind: null, kinds: selected.length ? selected : null, purpose: selected.join(',') === 'issue' ? criteria.value.purpose : null })
  }
}

function resultScroller() {
  return browse.value?.querySelector<HTMLElement>('.browse-scroller')
}

function rememberPosition() {
  clearTimeout(scrollTimer)
  scrollTimer = undefined
  if (!position || position.url !== location.href || !result.value || awaitingResult.value) return
  const scroll = resultScroller()
  saveStockPosition(position.key, {
    ...position.saved, pages: pages.value,
    left: scroll?.scrollLeft ?? 0, top: scroll?.scrollTop ?? 0, pageTop: window.scrollY,
  })
}

function queuePosition() {
  if (scrollTimer !== undefined) return
  scrollTimer = setTimeout(() => {
    scrollTimer = undefined
    rememberPosition()
  }, 400)
}

async function rememberFocus(event: FocusEvent) {
  if (!position || !(event.target instanceof Element)) return
  const target = event.target.closest<HTMLElement>('[data-browse-focus^="row:"]')?.dataset.browseFocus
  if (!target || target === focusedRow) return
  const current = position
  focusedRow = target
  const focus = await stockPositionProof(props.session, current.saved.salt, target)
  if (position === current && focusedRow === target) {
    current.saved.focus = focus
    queuePosition()
  }
}

async function initializePosition(allowRestore: boolean) {
  if (!window.isSecureContext) return
  const url = location.href
  const key = await stockPositionProof(props.session, 'stock-position', url)
  if (url !== location.href) return
  const restore = allowRestore ? takeStockPosition(key) : undefined
  const salt = restore?.salt ?? crypto.randomUUID()
  if (restore) {
    while (result.value?.nextCursor && pages.value < restore.pages && url === location.href) {
      const count = result.value.rows.length
      await request(true)
      if (!result.value || result.value.rows.length <= count || restarted.value) break
    }
    await nextTick()
    if (result.value && url === location.href && !restarted.value) {
      const targets = [...(browse.value?.querySelectorAll<HTMLElement>('[data-browse-focus^="row:"]') ?? [])]
      if (restore.focus) {
        const proofs = await Promise.all(targets.map(target => stockPositionProof(props.session, salt, target.dataset.browseFocus)))
        const target = targets[proofs.indexOf(restore.focus)]
        if (url === location.href && target?.isConnected) {
          target.focus({ preventScroll: true })
          focusedRow = target.dataset.browseFocus ?? null
        }
      }
      if (url === location.href) {
        resultScroller()?.scrollTo({ left: restore.left, top: restore.top })
        window.scrollTo({ top: restore.pageTop })
      }
    }
  }
  if (url !== location.href || !browse.value?.isConnected) return
  position = { url, key, saved: { salt, focus: focusedRow ? restore?.focus ?? null : null, pages: 1, left: 0, top: 0, pageTop: 0 } }
  rememberPosition()
}

function closePrivateOverlays() {
  lightbox.value = undefined
  detail.value = undefined
  scanOpen.value = false
  exportOpen.value = false
}
watch(revision, () => {
  labels.value = {}
  focusedRow = null
  if (position) position.saved.focus = null
  selectionMode.value = false
  stagedSelection.value = undefined
  columnOpen.value = false
  closePrivateOverlays()
}, { flush: 'sync' })
watch(criteria, next => {
  search.value = String(next.q ?? '')
  focusedRow = null
  stagedSelection.value = undefined
  closePrivateOverlays()
}, { flush: 'sync' })
watch(criteria, () => void initializePosition(false), { flush: 'post' })

function searchText(value: string) {
  return [...value.replaceAll('\u0000', '').trim()].slice(0, 120).join('')
}
function submitSearch(end = false) {
  clearTimeout(debounce)
  apply({ ...criteria.value, q: searchText(search.value) }, searchSession.value ? 'replace' : 'push')
  searchSession.value = !end
}
function debounceSearch() {
  clearTimeout(debounce)
  debounce = setTimeout(() => submitSearch(), 300)
}
function clearSearch() {
  search.value = ''
  submitSearch(true)
}

function applyFilters(next: StockQuery, names: Record<string, string> = {}) {
  clearTimeout(debounce)
  searchSession.value = false
  labels.value = { ...labels.value, ...names }
  apply(next)
}

const chips = computed(() => {
  const restrictions = new Map(awaitingResult.value ? [] : result.value?.restrictions.map(item => [item.key, item.value]))
  const valueOptions = [...statusOptions, ...itemStatusOptions, ...trackingOptions]
  function labelFor(key: string, value: string) {
    return labels.value[value] ?? facetLabels[value] ?? valueOptions.find(option => option.value === value)?.label
      ?? (key === 'baseUnits' ? unitName(value) : undefined)
  }
  return Object.entries(fieldLabels).flatMap(([key, label]) => {
    const value = criteria.value[key]
    if (['q', 'layout', 'columns', 'groupBy', 'sort', 'direction'].includes(key) || value === 'all' || value === 'records'
      || (key === 'locationDetail' && ['locations', 'expiry'].includes(view)) || (key === 'lotDetail' && view === 'expiry')) return []
    if (!value || (Array.isArray(value) && !value.length)) return []
    const names = Array.isArray(value)
      ? value.map((id, index) => labelFor(key, id) ?? (id.length > 20 ? `已选 ${index + 1}` : id)).join('、')
      : typeof value === 'boolean' ? '' : labelFor(key, String(value)) ?? (String(value).length > 24 && key !== 'asOf' ? '已选' : String(value))
    return [{ key, text: [label, restrictions.get(key) ?? names].filter(Boolean).join(' · ') }]
  })
})
const changed = computed(() => stock ? stockUrl({ ...criteria.value, limit: null, columns: null }) !== stockUrl({})
  : Object.entries(criteria.value).some(([key, value]) => !['profile', 'limit', 'columns'].includes(key)
    && JSON.stringify(value ?? null) !== JSON.stringify(lensDefaults.value[key] ?? null)))
const lensDefaults = computed(() => view === 'stock' ? {} : lensQuery(view, {}))
function removeFilter(key: string) {
  const query = { ...criteria.value, [key]: key === 'state' ? 'all' : null }
  if (key === 'lotDetail') query.lotId = null
  if (key === 'serialDetail') query.unitId = null
  applyFilters(query)
}
function clearFilters() {
  const { q, searchFields, limit, columns, sort, direction, groupBy } = criteria.value
  applyFilters({ q, searchFields, limit, columns, sort, direction, groupBy, ...(documentGrain ? { layout: criteria.value.layout } : {}),
    ...(view === 'loans' ? { state: 'all' } : {}) })
}
function reset() {
  search.value = ''
  applyFilters({ limit: criteria.value.limit })
}
function sort(key: string) {
  applyFilters({ ...criteria.value, sort: key, direction: (criteria.value.sort ?? reportDefaults(view).sort) === key && criteria.value.direction !== 'desc' ? 'desc' : 'asc' })
}
function toggleGroup(group: PrefixGroup) {
  const set = new Set(collapsed.value)
  const key = identity(group.key)
  if (set.has(key)) set.delete(key)
  else set.add(key)
  collapsed.value = set
}

function scan(match: ScanMatch) {
  scanOpen.value = false
  const query = { ...criteria.value }
  if (match.type === 'place') {
    Object.assign(query, { placeId: match.id, placeIds: null })
  } else {
    Object.assign(query, { itemId: match.type === 'item' ? match.id : match.itemId, lotId: null, unitId: null })
    if (match.type === 'lot') Object.assign(query, { lotId: match.id, ...(documentGrain || view === 'counts' ? {} : { lotDetail: true, stockless: null }) })
    if (match.type === 'unit') Object.assign(query, { unitId: match.id, ...(documentGrain || view === 'counts' ? {} : { serialDetail: true, stockless: null }) })
  }
  applyFilters(query, { [match.id]: match.codePath ?? match.label })
}

function openCover(url: string, row: OperatorRow) {
  lightbox.value = { url, name: formatColumn(row, identityColumn.value, layout.value, registry.value[identityColumn.value]) }
}

function editColumns(value: boolean) {
  columnOpen.value = value
  if (value) columnDraft.value = [...visible.value]
}
function toggleColumn(key: string, checked: boolean) {
  columnDraft.value = checked ? [...columnDraft.value, key] : columnDraft.value.filter(item => item !== key)
}
function shiftColumn(key: string, step: number) {
  const copy = [...columnDraft.value]
  const from = copy.indexOf(key)
  const to = from + step
  if (from < 0 || to < 0 || to >= copy.length) return
  copy.splice(from, 1)
  copy.splice(to, 0, key)
  columnDraft.value = copy
}
function saveColumns(resetColumns = false) {
  display.value.columns[layout.value] = resetColumns ? defaultColumns() : {
    hidden: availableColumns.value.filter(key => !columnDraft.value.includes(key)),
    shown: [...columnDraft.value], order: [...columnDraft.value],
  }
  editColumns(false)
  void loadMissingProjection()
}

async function loadMissingProjection() {
  const loaded = new Set(result.value?.columns.map(column => column.key))
  if (projection().some(key => !loaded.has(key))) await request()
}
const chooseOrder = computed(() => [...columnDraft.value, ...availableColumns.value.filter(key => !columnDraft.value.includes(key))])

function select(row: OperatorRow) {
  if (!selectionMode.value || historical.value) return
  const set = new Set(selected.value)
  const key = identity(row.id)
  if (set.has(key)) set.delete(key)
  else set.add(key)
  selected.value = set
  stagedSelection.value = undefined
}
function setSelectionMode(enabled: boolean) {
  selectionMode.value = enabled && !historical.value && !!result.value
  if (!selectionMode.value) selected.value = new Set()
  stagedSelection.value = undefined
}

function removeSelected(rowIds: SelectionRowId[]) {
  const removed = new Set(rowIds.map(identity))
  selected.value = new Set([...selected.value].filter(key => !removed.has(key)))
}

function selectionInvalid(error: ApiError) {
  setSelectionMode(false)
  if (!handleAccessError(error)) void request()
}

function stageSelection(handoff: StageHandoff) {
  if (handoff.kind === 'exact-entry') {
    window.location.assign(handoff.href)
    return
  }
  stagedSelection.value = handoff
}

defineExpose({
  setSelectionMode,
  stagedSelection,
  selection: computed(() => awaitingResult.value ? { query: undefined, rowIds: [] } : ({
    query: result.value?.query, rowIds: selectedIds.value,
  })),
  exportColumns: computed(() => [...new Set([
    ...visible.value.flatMap(key => registry.value[key].exportKeys),
    ...(Array.isArray(criteria.value.groupBy) ? criteria.value.groupBy : []),
  ])]),
})
watch(historical, value => { if (value) setSelectionMode(false) })
watch(result, queuePosition, { flush: 'post' })
onMounted(() => {
  window.addEventListener('scroll', queuePosition, { passive: true })
  void loadMissingProjection().then(() => initializePosition(true))
})
onBeforeUnmount(() => {
  window.removeEventListener('scroll', queuePosition)
  clearTimeout(scrollTimer)
  clearTimeout(debounce)
})
</script>

<template>
  <div>
    <section ref="browse" class="operator-browse" aria-labelledby="operator-browse-title" @scroll.capture="queuePosition" @focusin="rememberFocus">
      <div class="browse-toolbar">
        <h1 id="operator-browse-title">{{ title }}</h1>
        <UInput v-if="showSearch" v-model="search" data-m7-search :aria-label="stock ? '搜索库存' : '搜索结果'" type="search" :placeholder="stock ? '搜索库存' : '搜索结果'"
          variant="none" class="browse-search"
          :ui="{ root: 'browse-search-root', base: 'browse-search-input', leading: 'browse-search-leading', trailing: 'browse-search-trailing' }"
          @update:model-value="debounceSearch" @keydown.enter.prevent="submitSearch(true)">
          <template #leading>
            <div class="browse-chips" aria-label="生效筛选条件">
              <UBadge v-if="!historical" color="neutral" variant="soft" class="browse-chip">截至：现在</UBadge>
              <UBadge v-if="stock && !criteria.stockless && !criteria.stockStatus" color="neutral" variant="soft" class="browse-chip">库存状态：有库存或借用</UBadge>
              <UBadge v-for="chip in chips" :key="chip.key" color="primary" variant="soft" class="browse-chip">
                {{ chip.text }}
                <UButton type="button" color="neutral" variant="ghost" size="xs" icon="i-lucide-x" class="browse-chip-remove"
                  :aria-label="`移除${fieldLabels[chip.key]}`" @click="removeFilter(chip.key)" />
              </UBadge>
            </div>
          </template>
          <template #trailing>
            <UButton v-if="search || criteria.q" type="button" color="neutral" variant="ghost" icon="i-lucide-x" aria-label="清除搜索" @click="clearSearch" />
            <UModal v-model:open="scanOpen" title="扫码查找" description="扫码或输入完整编码。">
              <UButton type="button" variant="ghost" color="neutral" icon="i-lucide-scan-line" aria-label="扫码" title="扫码" />
              <template #body><ScanLookup v-if="scanOpen" @pick="scan" /></template>
            </UModal>
            <StockFilters :key="revision" :query="criteria" :layout="layout" :view="view" icon-only @apply="applyFilters" />
          </template>
        </UInput>
        <div v-else class="browse-chips">
          <UBadge v-for="chip in chips" :key="chip.key" color="primary" variant="soft" class="browse-chip">
            {{ chip.text }}
            <UButton type="button" color="neutral" variant="ghost" size="xs" icon="i-lucide-x"
              :aria-label="`移除${fieldLabels[chip.key]}`" @click="removeFilter(chip.key)" />
          </UBadge>
        </div>

        <div class="browse-toolbar-actions">
          <StockFilters v-if="!showSearch" :key="revision" :query="criteria" :layout="layout" :view="view" @apply="applyFilters" />
          <UDropdownMenu :items="moreMenu" :content="{ align: 'end' }" :ui="{ content: 'z-[var(--layer-menu)]' }">
            <UButton type="button" variant="outline" color="neutral" icon="i-lucide-ellipsis" :aria-label="stock ? '库存操作' : '结果操作'" />
          </UDropdownMenu>
          <UButton v-if="!historical && result?.rows.length && selectionActions.length" type="button" variant="outline" color="neutral"
            icon="i-lucide-list-checks" :disabled="awaitingResult" :aria-pressed="selectionMode"
            @click="setSelectionMode(!selectionMode)">选择</UButton>
          <UFieldGroup v-if="stockUi?.createItem && !historical && !selectionMode" class="stock-create">
            <UButton to="/admin/catalog#new-item" external icon="i-lucide-package-plus">新建物品</UButton>
            <UDropdownMenu :items="createMenu" :content="{ align: 'end' }" :external-icon="false" :ui="{ content: 'z-[var(--layer-menu)]' }">
              <UButton type="button" icon="i-lucide-chevron-down" aria-label="更多新建选项" />
            </UDropdownMenu>
          </UFieldGroup>
        </div>
      </div>

      <div class="browse-frame" :class="{ 'browse-frame--rail': stock && stockUi?.catalog }">
        <StockCategoryRail v-if="stock && stockUi?.catalog" :selected="categoryIds" @change="chooseCategory" />
        <div class="browse-body">
          <UAlert v-if="historical" color="info" variant="soft" icon="i-lucide-history" :title="stock ? '历史库存' : '历史结果'">
            <template #description>
              <span v-if="result">截至 {{ siteTime(result.asOf) }}（纽约时间）</span>
              <UButton type="button" color="neutral" variant="ghost" @click="applyFilters({ ...criteria, asOf: null, asOfDay: null })">回到现在</UButton>
            </template>
          </UAlert>

          <div v-if="documentGrain || (hasFacet && facets.length)" class="browse-facets">
            <UTabs v-if="documentGrain" :model-value="String(criteria.layout ?? 'records')" :items="lensGrain" :content="false"
              aria-label="结果粒度" @update:model-value="applyFilters({ ...criteria, layout: $event, columns: null })" />
            <UButton v-if="hasFacet && facets.length" type="button" :variant="(view === 'loans' ? criteria.state === 'all' : !kinds.length) ? 'soft' : 'ghost'"
              color="primary" @click="chooseFacet('all')">全部</UButton>
            <UButton v-for="entry in facets" :key="entry.key" type="button" color="primary"
              :variant="(view === 'loans' ? entry.key === criteria.state : kinds.includes(entry.key)) ? 'soft' : 'ghost'"
              :aria-pressed="view === 'loans' ? entry.key === criteria.state : kinds.includes(entry.key)" @click="chooseFacet(entry.key)">
              {{ facetLabels[entry.key] ?? entry.key }} <UBadge color="neutral" variant="soft">{{ entry.count }}</UBadge>
            </UButton>
          </div>
          <div class="browse-layout-bar">
            <div v-if="result" role="region" aria-label="查询合计">
              <BrowseTotals :totals="result.totals" :matched-items="result.operator.matchedItemCount" :unit-labels="unitLabels" :summary="stock" />
            </div>
            <div class="browse-layout-actions">
              <UTabs v-model="layout" :items="[...layoutOptions]" :content="false" aria-label="显示布局" size="sm"
                :ui="{ label: 'sr-only', trigger: 'layout-switch' }" />
              <UDropdownMenu v-if="layout !== 'table'" :items="sortMenu" :content="{ align: 'end' }" :ui="{ content: 'z-[var(--layer-menu)]' }">
                <UButton type="button" color="neutral" variant="outline" icon="i-lucide-arrow-down-up" aria-label="排序" title="排序" />
              </UDropdownMenu>
              <SaveBrowseView :key="revision" :session="session" :view="view" :query="awaitingResult ? undefined : result?.query" />
              <UModal :open="columnOpen" title="显示字段" description="调整字段顺序和可见性。" @update:open="editColumns">
                <UButton type="button" variant="outline" color="neutral" icon="i-lucide-columns-3" aria-label="字段" title="字段" />
                <template #body>
                  <ul class="browse-column-options">
                    <li v-for="key in chooseOrder" :key="key">
                      <UCheckbox :label="draftRegistry[key]?.label ?? key" :model-value="columnDraft.includes(key)"
                        :disabled="key === identityColumn || (key === 'serial' && criteria.serialDetail === true)"
                        @update:model-value="toggleColumn(key, $event === true)" />
                      <div v-if="columnDraft.includes(key)" class="browse-column-actions">
                        <UButton type="button" color="neutral" variant="ghost" icon="i-lucide-arrow-up"
                          :aria-label="`上移${registry[key]?.label ?? key}`" :disabled="columnDraft[0] === key" @click="shiftColumn(key, -1)" />
                        <UButton type="button" color="neutral" variant="ghost" icon="i-lucide-arrow-down"
                          :aria-label="`下移${registry[key]?.label ?? key}`" :disabled="columnDraft.at(-1) === key" @click="shiftColumn(key, 1)" />
                      </div>
                    </li>
                  </ul>
                </template>
                <template #footer>
                  <UButton type="button" @click="saveColumns()">应用</UButton>
                  <UButton type="button" variant="ghost" color="neutral" @click="saveColumns(true)">恢复默认字段</UButton>
                </template>
              </UModal>
              <UPopover v-if="result" :content="{ align: 'end' }" :ui="{ content: 'z-[var(--layer-menu)]' }">
                <UButton type="button" color="neutral" variant="outline" icon="i-lucide-chart-no-axes-column" aria-label="分析结果" title="分析结果" />
                <template #content>
                  <div class="p-3">
                    <BrowseTotals :totals="result.totals" :matched-items="result.operator.matchedItemCount" :unit-labels="unitLabels" />
                  </div>
                </template>
              </UPopover>
            </div>
          </div>

          <p v-if="restarted" role="status" class="browse-notice">结果已更新，已从第一页重新加载。</p>
          <p v-if="busy && result" role="status" class="browse-notice">正在更新筛选条件，仍显示上次查询结果。</p>
          <div v-if="busy && !result" role="status" :aria-label="`正在加载${title}`" class="browse-loading">
            <USkeleton v-for="line in 4" :key="line" class="browse-skeleton" />
          </div>
          <UAlert v-if="failure" color="error" variant="soft" icon="i-lucide-circle-alert"
            :title="failure.status === 403 ? `无权查看${title}` : failure.status === 404 ? `${title}范围不可用` : `${title}加载失败`"
            :description="result ? `仍显示上次查询结果。 ${errorMessage(failure)}` : errorMessage(failure)" role="alert">
            <template v-if="failure.status !== 403 && failure.status !== 404" #actions>
              <UButton type="button" color="neutral" variant="outline" @click="request()">重试</UButton>
            </template>
          </UAlert>
          <div v-if="result" class="browse-result" :class="{ 'browse-result--pending': awaitingResult }" :aria-busy="busy"
            :inert="awaitingResult" :data-m7-view-ready="awaitingResult ? undefined : ''" :data-m7-layout="layout"
            :data-m7-row-count="result.totals.rowCount" :data-m7-as-of="result.asOf">
            <UEmpty v-if="!result.rows.length" icon="i-lucide-package-search" :title="stock ? '没有匹配的库存' : '没有匹配的结果'" description="可修改搜索内容或筛选条件。" />
            <BrowseTable v-else-if="layout === 'table'" v-model:widths="widths" v-model:focus-key="focusKey"
              :registry="registry" :identity-column="identityColumn" cover-column="cover" :caption="`${title}结果`"
              :row-href="rowHref" :entries="entries" :visible="visible" :collapsed="collapsed" :selected="selectionMode ? selected : undefined"
              :sort="String(appliedCriteria.sort ?? reportDefaults(view).sort)" :direction="appliedCriteria.direction === 'desc' ? 'desc' : 'asc'" :sortable="sortable" :unit-labels="unitLabels"
              @sort="sort" @toggle-group="toggleGroup" @cover="openCover" @select="select" />
            <BrowseItems v-else :registry="registry" :identity-column="identityColumn" cover-column="cover" :row-href="rowHref"
              :layout="layout" :visible="visible" :entries="entries" :unit-labels="unitLabels" :collapsed="collapsed" :selected="selectionMode ? selected : undefined"
              @toggle-group="toggleGroup" @cover="openCover" @details="detail = $event" @select="select" />
            <div v-if="result.nextCursor" class="browse-pagination">
              <span role="status">已加载 {{ result.rows.length }} / {{ result.totals.rowCount }} 行</span>
              <UButton data-m7-load-more type="button" variant="outline" color="neutral" :loading="moreBusy" @click="request(true)">
                {{ moreFailure ? '重试加载更多' : '加载更多' }}
              </UButton>
              <p v-if="moreFailure" role="alert">{{ errorMessage(moreFailure) }}</p>
            </div>
            <div v-if="selectionMode" class="browse-selection">
              <StageSelection :session="session" :view="view" :query="awaitingResult ? undefined : result.query"
                :row-ids="selectedIds" :allowed-actions="selectionActions" @cancel="setSelectionMode(false)"
                @remove="removeSelected" @invalidated="selectionInvalid" @stage="stageSelection" />
              <UAlert v-if="stagedSelection" color="success" variant="soft"
                :title="`${selectionLabels[stagedSelection.action]} · 已核对 ${stagedSelection.options.length} 条明细`" />
            </div>
          </div>
        </div>
      </div>
    </section>
    <BrowseLightbox v-model="lightbox" />
    <UModal v-model:open="exportOpen" title="导出查询结果" description="导出当前查询的全部匹配记录。" :ui="{ content: 'max-w-4xl' }">
      <template #body>
        <ExportQueue v-if="exportOpen && exportQuery" :session="session" :view="view" :query="exportQuery" />
      </template>
    </UModal>
    <UModal :open="!!detail" :title="detail ? formatColumn(detail, identityColumn, layout, registry[identityColumn]) : '结果字段'" description="当前显示的字段。"
      @update:open="!$event && (detail = undefined)">
      <template #body>
        <dl v-if="detail" class="browse-field-details">
          <div v-for="key in visible.filter(key => key !== 'cover')" :key="key">
            <dt>{{ registry[key].label }}</dt>
            <dd>{{ formatColumn(detail, key, 'list', registry[key]) }}<template v-if="key === 'place' && detail.cells.placeLabel"> · {{ detail.cells.placeLabel }}</template></dd>
          </div>
        </dl>
      </template>
    </UModal>
  </div>
</template>

<style scoped>
.operator-browse, .browse-body, .browse-result { display: grid; gap: .7rem; min-width: 0; }
.browse-result--pending { opacity: .6; }
.browse-toolbar {
  position: sticky; top: var(--operator-header-height); z-index: var(--layer-chrome); background: var(--canvas);
  display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: .7rem;
  padding-block: .4rem; margin-block-end: .7rem;
}
.browse-toolbar h1 { margin: 0; font-size: var(--text-heading); white-space: nowrap; }
.browse-toolbar-actions, .browse-layout-actions, .browse-layout-bar, .browse-pagination { display: flex; gap: .4rem; align-items: center; }
.browse-layout-bar, .browse-pagination { flex-wrap: wrap; }
.browse-layout-bar { justify-content: space-between; }
.browse-layout-actions { flex-wrap: wrap; justify-content: end; margin-inline-start: auto; }
.browse-facets { display: flex; flex-wrap: wrap; align-items: center; gap: .35rem; }
.browse-facets button { min-height: var(--control-height); }
.browse-search {
  display: flex; align-items: center; min-width: 0; min-height: 3.05rem; gap: .2rem; padding-inline: .35rem;
  border: 1px solid var(--control-boundary); border-radius: var(--radius-control); background: var(--surface);
}
.browse-search:focus-within { outline: 2px solid var(--focus); outline-offset: 1px; }
.browse-search :deep(.browse-search-input) { flex: 1; width: auto; min-width: 5rem; padding-inline: .45rem; border: 0; outline: 0; }
.browse-search :deep(.browse-search-leading), .browse-search :deep(.browse-search-trailing) {
  position: static; padding: 0; pointer-events: auto;
}
.browse-search :deep(.browse-search-leading) { order: -1; min-width: 0; max-width: 60%; }
.browse-search :deep(.browse-search-trailing) { flex-shrink: 0; }
.browse-chips { display: flex; gap: .25rem; align-items: center; overflow: auto; scrollbar-width: thin; }
.browse-chip { flex-shrink: 0; min-height: 1.85rem; border-radius: var(--radius-pill); background: var(--brand-tint); color: var(--ink); }
.browse-chip-remove { flex-shrink: 0; }
.browse-frame { display: grid; min-width: 0; gap: .8rem; }
.browse-loading { display: grid; gap: .35rem; }
.browse-skeleton { height: var(--table-row-height); }
.browse-notice { color: var(--secondary); }
.browse-selection {
  position: sticky; bottom: var(--operator-bottom-height); z-index: var(--layer-chrome);
  display: grid; gap: .35rem; padding: .5rem;
  border: 1px solid var(--separator); border-radius: var(--radius-control); background: var(--surface);
}
.browse-column-options { display: grid; gap: .35rem; }
.browse-column-options li { display: flex; gap: .6rem; align-items: center; justify-content: space-between; min-height: var(--control-height); }
.browse-column-actions { display: flex; }
.browse-field-details { display: grid; gap: .7rem; }
.browse-field-details dt { color: var(--secondary); }
.browse-field-details dd { overflow-wrap: anywhere; }
@media (min-width: 1024px) {
  .browse-frame--rail { grid-template-columns: clamp(12rem, 20vw, 17rem) minmax(0, 1fr); }
  .browse-frame--rail:has(> [data-collapsed="true"]) { grid-template-columns: 2.25rem minmax(0, 1fr); }
}
@media (max-width: 599px), (pointer: coarse) {
  .browse-toolbar { grid-template-columns: minmax(0, 1fr) auto; margin-block-end: 0; gap: .35rem; }
  .browse-toolbar-actions { grid-column: 2; grid-row: 1; }
  .browse-search { grid-column: 1 / -1; display: grid; grid-template-columns: minmax(0, 1fr) auto; padding: .2rem .35rem; }
  .browse-search :deep(.browse-search-input) { font-size: max(16px, var(--text-body)); padding-inline: .45rem; width: 100%; }
  .browse-search :deep(.browse-search-leading) { grid-column: 1 / -1; grid-row: 2; max-width: 100%; }
  .browse-search :deep(.browse-search-trailing) { grid-row: 1; grid-column: 2; }
  .browse-chips { gap: .25rem; }
  .browse-search :deep(button), .browse-layout-actions :deep(button), .browse-pagination :deep(button), .browse-selection :deep(button) { min-height: var(--touch-size); }
  .browse-chip { min-height: 2.35rem; }
  .browse-chip :deep(button.browse-chip-remove) { min-height: var(--touch-size); }
  .browse-chip-remove { min-width: var(--touch-size); justify-content: center; }
  .browse-layout-bar { display: grid; gap: .3rem; }
  .browse-layout-actions { justify-content: start; margin-inline-start: 0; }
  .browse-layout-actions :deep(button) { min-width: var(--touch-size); justify-content: center; }
  .browse-facets button { min-height: var(--touch-size); }
  .stock-create {
    position: fixed; inset-inline-end: max(1rem, env(safe-area-inset-right));
    inset-block-end: calc(var(--operator-bottom-height) + .75rem); z-index: var(--layer-fab);
    box-shadow: 0 3px 12px var(--separator); border-radius: var(--radius-pill);
  }
  .stock-create :deep(a), .stock-create :deep(button) { min-height: 48px; }
  .stock-create :deep(a) { border-start-start-radius: var(--radius-pill); border-end-start-radius: var(--radius-pill); }
  .stock-create :deep(button) { min-width: 44px; border-start-end-radius: var(--radius-pill); border-end-end-radius: var(--radius-pill); }
  .browse-toolbar:has(.browse-search-input:focus) .stock-create,
  :global(body:has([role="dialog"][data-state="open"]) .stock-create) { visibility: hidden; }
}
</style>
