<script setup lang="ts">
import BrowseLightbox from './BrowseLightbox.vue'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { errorMessage } from '../../api'
import BrowseItems from './BrowseItems.vue'
import BrowseTable from './BrowseTable.vue'
import BrowseTotals from './BrowseTotals.vue'
import SaveBrowseView from './SaveBrowseView.vue'
import StockFilters from './StockFilters.vue'
import { defaultColumns, useBrowseDisplay } from './browseDisplay'
import { browseEntries } from './browseGroups'
import { saveStockPosition, stockPositionProof, takeStockPosition, type StockPosition } from './stockPosition'
import { identity, sortsFor, stockUrl, useStockBrowse } from './stockQuery'
import {
  arrangeColumns, cellText, columnsFor, itemLink, layoutOptions, stockColumns, stockFilterLabels, itemStatusOptions, statusOptions, trackingOptions,
  type ColumnKey, type OperatorResult, type OperatorRow, type PrefixGroup, type StockQuery,
} from './stockRegistry'
import ScanLookup from '../ScanLookup.vue'
import { siteTime, unitName } from '../../locale'
import type { ScanMatch, Session } from '../../wire'

const props = defineProps<{ session: Session; data: OperatorResult }>()
const state = useStockBrowse(() => props.data, projection, rememberPosition)
const { apply, data: result, criteria, appliedCriteria, busy, moreBusy, failure, moreFailure, restarted, selected, collapsed, revision, historical,
  focusKey, pages, request } = state
const grain = computed(() => ['locationDetail', 'lotDetail', 'serialDetail'].filter(key => criteria.value[key] === true).join('-') || 'item')
const { display, layout, widths } = useBrowseDisplay(() => props.session.accountId, () => grain.value)
const visible = computed(() => arrangeColumns(layout.value, appliedCriteria.value, display.value.columns[layout.value] ?? defaultColumns()))
const availableColumns = computed(() => columnsFor(criteria.value))
const entries = computed(() => result.value ? browseEntries(result.value, collapsed.value) : [])
const sortable = computed(() => sortsFor(criteria.value).map(option => option.value))
const awaitingResult = computed(() => busy.value || !!failure.value)
const labels = ref<Record<string, string>>({})
const columnOpen = ref(false)
const columnDraft = ref<ColumnKey[]>([])
const scanOpen = ref(false)
const detail = ref<OperatorRow>()
const lightbox = ref<{ url: string; name: string }>()
const search = ref(String(criteria.value.q ?? ''))
const selectionMode = ref(false)
const searchSession = ref(false)
const browse = ref<HTMLElement>()
let position: { url: string; key: string; saved: StockPosition } | undefined
let focusedRow: string | null = null
let scrollTimer: ReturnType<typeof setTimeout> | undefined
let debounce: ReturnType<typeof setTimeout> | undefined

function projection() {
  const selectedColumns = layoutOptions.flatMap(option => arrangeColumns(option.value, criteria.value, display.value.columns[option.value] ?? defaultColumns()))
  return [...new Set([...selectedColumns.flatMap(key => stockColumns[key].fields), ...(criteria.value.columns as string[] ?? [])])]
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
}
watch(revision, () => {
  labels.value = {}
  focusedRow = null
  if (position) position.saved.focus = null
  selectionMode.value = false
  columnOpen.value = false
  closePrivateOverlays()
}, { flush: 'sync' })
watch(criteria, next => {
  search.value = String(next.q ?? '')
  focusedRow = null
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
    return labels.value[value] ?? valueOptions.find(option => option.value === value)?.label
      ?? (key === 'baseUnits' ? unitName(value) : undefined)
  }
  return Object.entries(stockFilterLabels).flatMap(([key, label]) => {
    const value = criteria.value[key]
    if (!value || (Array.isArray(value) && !value.length)) return []
    const names = Array.isArray(value)
      ? value.map((id, index) => labelFor(key, id) ?? (id.length > 20 ? `已选 ${index + 1}` : id)).join('、')
      : typeof value === 'boolean' ? '' : labelFor(key, String(value)) ?? (String(value).length > 24 && key !== 'asOf' ? '已选' : String(value))
    return [{ key, text: [label, restrictions.get(key) ?? names].filter(Boolean).join(' · ') }]
  })
})
const changed = computed(() => stockUrl({ ...criteria.value, limit: null, columns: null }) !== stockUrl({}))
function removeFilter(key: string) {
  const query = { ...criteria.value, [key]: null }
  if (key === 'lotDetail') query.lotId = null
  if (key === 'serialDetail') query.unitId = null
  applyFilters(query)
}
function clearFilters() {
  const { q, searchFields, limit, columns, sort, direction, groupBy } = criteria.value
  applyFilters({ q, searchFields, limit, columns, sort, direction, groupBy })
}
function reset() {
  search.value = ''
  applyFilters({ limit: criteria.value.limit })
}
function sort(key: ColumnKey) {
  applyFilters({ ...criteria.value, sort: key, direction: (criteria.value.sort ?? 'itemCode') === key && criteria.value.direction !== 'desc' ? 'desc' : 'asc' })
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
    if (match.type === 'lot') Object.assign(query, { lotId: match.id, lotDetail: true, stockless: null })
    if (match.type === 'unit') Object.assign(query, { unitId: match.id, serialDetail: true, stockless: null })
  }
  applyFilters(query, { [match.id]: match.codePath ?? match.label })
}

function openCover(url: string, row: OperatorRow) {
  lightbox.value = { url, name: cellText(row, 'itemName', layout.value) }
}

function editColumns(value: boolean) {
  columnOpen.value = value
  if (value) columnDraft.value = [...visible.value]
}
function toggleColumn(key: ColumnKey, checked: boolean) {
  columnDraft.value = checked ? [...columnDraft.value, key] : columnDraft.value.filter(item => item !== key)
}
function shiftColumn(key: ColumnKey, step: number) {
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
}
function setSelectionMode(enabled: boolean) {
  selectionMode.value = enabled && !historical.value && !!result.value
  if (!selectionMode.value) selected.value = new Set()
}

// Phase 2 can enable selection once it has a capability-backed action, then pass
// these original IDs and the echoed query to the R09 adapter.
defineExpose({
  setSelectionMode,
  selection: computed(() => awaitingResult.value ? { query: undefined, rowIds: [] } : ({
    query: result.value?.query, rowIds: result.value?.rows.filter(row => selected.value.has(identity(row.id))).map(row => row.id) ?? [],
  })),
  exportColumns: computed(() => [...new Set([
    ...visible.value.flatMap(key => stockColumns[key].exportKeys),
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
        <h1 id="operator-browse-title">库存</h1>
        <div class="browse-controls">
          <UFieldGroup class="browse-search">
            <UInput v-model="search" data-m7-search aria-label="搜索库存" type="search" placeholder="搜索物品名称、编号或别名"
              icon="i-lucide-search" class="min-w-0 flex-1" @update:model-value="debounceSearch" @keydown.enter.prevent="submitSearch(true)" />
            <UButton v-if="search || criteria.q" type="button" color="neutral" variant="outline" icon="i-lucide-x" aria-label="清除搜索" @click="clearSearch" />
          </UFieldGroup>
          <UModal v-model:open="scanOpen" title="扫码查找" description="扫码或输入完整编码。">
            <UButton type="button" variant="outline" color="neutral" icon="i-lucide-scan-line">扫码</UButton>
            <template #body><ScanLookup v-if="scanOpen" @pick="scan" /></template>
          </UModal>
          <StockFilters :key="revision" :query="criteria" :layout="layout" @apply="applyFilters" />
        </div>
        <div class="browse-chips" aria-label="生效筛选条件">
          <UBadge v-if="!criteria.stockless && !criteria.stockStatus" color="neutral" variant="soft">有库存或借用</UBadge>
          <UBadge v-for="chip in chips" :key="chip.key" color="primary" variant="soft" class="browse-chip">
            {{ chip.text }}
            <UButton type="button" color="neutral" variant="ghost" size="xs" icon="i-lucide-x" class="browse-chip-remove"
              :aria-label="`移除${stockFilterLabels[chip.key]}`" @click="removeFilter(chip.key)" />
          </UBadge>
          <UButton v-if="chips.length" type="button" variant="ghost" color="neutral" size="xs" @click="clearFilters">清除筛选</UButton>
          <UButton v-if="changed" type="button" variant="ghost" color="neutral" size="xs" @click="reset">恢复默认</UButton>
        </div>
      </div>

      <UAlert v-if="historical" color="info" variant="soft" icon="i-lucide-history" title="历史库存">
        <template #description>
          <span v-if="result">截至 {{ siteTime(result.asOf) }}（纽约时间）</span>
          <UButton type="button" color="neutral" variant="ghost" @click="applyFilters({ ...criteria, asOf: null, asOfDay: null })">回到现在</UButton>
        </template>
      </UAlert>

      <div class="browse-layout-bar">
        <UTabs v-model="layout" :items="[...layoutOptions]" :content="false" aria-label="显示布局" size="sm" />
        <SaveBrowseView :key="revision" :session="session" view="stock" :query="awaitingResult ? undefined : result?.query" />
        <UModal :open="columnOpen" title="显示字段" description="调整字段顺序和可见性。" @update:open="editColumns">
          <UButton type="button" variant="ghost" color="neutral" icon="i-lucide-columns-3">字段</UButton>
          <template #body>
            <ul class="browse-column-options">
              <li v-for="key in chooseOrder" :key="key">
                <UCheckbox :label="stockColumns[key].label" :model-value="columnDraft.includes(key)"
                  :disabled="key === 'itemName' || (key === 'serial' && criteria.serialDetail === true)"
                  @update:model-value="toggleColumn(key, $event === true)" />
                <div v-if="columnDraft.includes(key)" class="browse-column-actions">
                  <UButton type="button" color="neutral" variant="ghost" icon="i-lucide-arrow-up"
                    :aria-label="`上移${stockColumns[key].label}`" :disabled="columnDraft[0] === key" @click="shiftColumn(key, -1)" />
                  <UButton type="button" color="neutral" variant="ghost" icon="i-lucide-arrow-down"
                    :aria-label="`下移${stockColumns[key].label}`" :disabled="columnDraft.at(-1) === key" @click="shiftColumn(key, 1)" />
                </div>
              </li>
            </ul>
          </template>
          <template #footer>
            <UButton type="button" @click="saveColumns()">应用</UButton>
            <UButton type="button" variant="ghost" color="neutral" @click="saveColumns(true)">恢复默认字段</UButton>
          </template>
        </UModal>
      </div>

      <p v-if="restarted" role="status" class="browse-notice">结果已更新，已从第一页重新加载。</p>
      <p v-if="busy && result" role="status" class="browse-notice">正在更新筛选条件，仍显示上次查询结果。</p>
      <div v-if="busy && !result" role="status" aria-label="正在加载库存" class="browse-loading">
        <USkeleton v-for="line in 4" :key="line" class="browse-skeleton" />
      </div>
      <UAlert v-if="failure" color="error" variant="soft" icon="i-lucide-circle-alert"
        :title="failure.status === 403 ? '无权查看库存' : failure.status === 404 ? '库存范围不可用' : '库存加载失败'"
        :description="result ? `仍显示上次查询结果。 ${errorMessage(failure)}` : errorMessage(failure)" role="alert">
        <template v-if="failure.status !== 403 && failure.status !== 404" #actions>
          <UButton type="button" color="neutral" variant="outline" @click="request()">重试</UButton>
        </template>
      </UAlert>
      <div v-if="result" class="browse-result" :class="{ 'browse-result--pending': awaitingResult }" :aria-busy="busy"
        :inert="awaitingResult" :data-m7-view-ready="awaitingResult ? undefined : ''" :data-m7-layout="layout"
        :data-m7-row-count="result.totals.rowCount" :data-m7-as-of="result.asOf">
        <div role="region" aria-label="查询合计">
          <BrowseTotals :totals="result.totals" :matched-items="result.operator.matchedItemCount" />
        </div>
        <UEmpty v-if="!result.rows.length" icon="i-lucide-package-search" title="没有匹配的库存" description="可修改搜索内容或筛选条件。" />
        <BrowseTable v-else-if="layout === 'table'" v-model:widths="widths" v-model:focus-key="focusKey"
          :registry="stockColumns" identity-column="itemName" cover-column="cover" caption="库存结果"
          :row-href="row => itemLink(row)?.href" :entries="entries" :visible="visible" :collapsed="collapsed" :selected="selectionMode ? selected : undefined"
          :sort="String(criteria.sort ?? 'itemCode')" :direction="criteria.direction === 'desc' ? 'desc' : 'asc'" :sortable="sortable"
          @sort="sort" @toggle-group="toggleGroup" @cover="openCover" @select="select" />
        <BrowseItems v-else :registry="stockColumns" identity-column="itemName" cover-column="cover" :row-href="row => itemLink(row)?.href"
          :layout="layout" :visible="visible" :entries="entries" :collapsed="collapsed" :selected="selectionMode ? selected : undefined"
          @toggle-group="toggleGroup" @cover="openCover" @details="detail = $event" @select="select" />
        <p v-if="selectionMode" role="status" class="browse-notice">已选择 {{ selected.size }} 项
          <UButton type="button" variant="ghost" color="neutral" @click="setSelectionMode(false)">取消</UButton>
        </p>
        <div v-if="result.nextCursor" class="browse-pagination">
          <span role="status">已加载 {{ result.rows.length }} / {{ result.totals.rowCount }} 行</span>
          <UButton data-m7-load-more type="button" variant="outline" color="neutral" :loading="moreBusy" @click="request(true)">
            {{ moreFailure ? '重试加载更多' : '加载更多' }}
          </UButton>
          <p v-if="moreFailure" role="alert">{{ errorMessage(moreFailure) }}</p>
        </div>
      </div>
    </section>
    <BrowseLightbox v-model="lightbox" />
    <UModal :open="!!detail" :title="detail ? cellText(detail, 'itemName', layout) : '物品字段'" description="当前显示的字段。"
      @update:open="!$event && (detail = undefined)">
      <template #body>
        <dl v-if="detail" class="browse-field-details">
          <div v-for="key in visible.filter(key => key !== 'cover')" :key="key">
            <dt>{{ stockColumns[key].label }}</dt>
            <dd>{{ cellText(detail, key, layout) }}<template v-if="key === 'place' && detail.cells.placeLabel"> · {{ detail.cells.placeLabel }}</template></dd>
          </div>
        </dl>
      </template>
    </UModal>
  </div>
</template>

<style scoped>
.operator-browse, .browse-result { display: grid; gap: .8rem; min-width: 0; }
.browse-result--pending { opacity: .6; }
.browse-toolbar { position: sticky; top: var(--operator-header-height); z-index: var(--layer-chrome); background: var(--canvas); display: grid; gap: .45rem; padding-block: .35rem; }
.browse-toolbar h1 { margin: 0; font-size: var(--text-heading); }
.browse-controls, .browse-layout-bar, .browse-pagination { display: flex; gap: .5rem; align-items: center; flex-wrap: wrap; }
.browse-layout-bar { justify-content: space-between; }
.browse-search { flex: 1 1 12rem; min-width: 0; max-width: 34rem; }
.browse-chips { display: flex; gap: .3rem .5rem; align-items: center; flex-wrap: wrap; min-width: 0; }
.browse-chip { min-width: 0; overflow-wrap: anywhere; }
.browse-chip-remove { flex-shrink: 0; }
.browse-loading { display: grid; gap: .35rem; }
.browse-skeleton { height: var(--table-row-height); }
.browse-notice { color: var(--secondary); }
.browse-column-options { display: grid; gap: .35rem; }
.browse-column-options li { display: flex; gap: .6rem; align-items: center; justify-content: space-between; min-height: var(--control-height); }
.browse-column-actions { display: flex; }
.browse-field-details { display: grid; gap: .7rem; }
.browse-field-details dt { color: var(--secondary); }
.browse-field-details dd { overflow-wrap: anywhere; }
@media (max-width: 599px), (pointer: coarse) {
  .browse-controls { gap: .35rem; }
  .browse-search { flex-basis: 8rem; }
  .browse-controls :deep(button), .browse-layout-bar :deep(button), .browse-chip-remove, .browse-pagination :deep(button) { min-height: var(--touch-size); }
  .browse-chip-remove { min-width: var(--touch-size); justify-content: center; }
}
</style>
