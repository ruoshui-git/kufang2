<script setup lang="ts">
import OverlayMenuScope from '../components/OverlayMenuScope.vue'
import { Head } from '@inertiajs/vue3'
import { computed, onMounted, ref } from 'vue'
import Shell from '../OperatorShell.vue'
import BrowsePlaceTree from '../components/browse/BrowsePlaceTree.vue'
import CategoryChips from '../components/categories/CategoryChips.vue'
import CategoryFilterSheet from '../components/categories/CategoryFilterSheet.vue'
import CategoryPicker from '../components/categories/CategoryPicker.vue'
import { categoryCriteria, categoryFilter, categoryForest, useCategories } from '../categories'
import ExportQueue from '../components/ExportQueue.vue'
import ListDate from '../components/ListDate.vue'
import OperatorDashboardPanels from '../components/reports/OperatorDashboardPanels.vue'
import ReportPeriodFields from '../components/reports/ReportPeriodFields.vue'
import { listDate } from '../locale'
import { navigationCutoff, reportPath, views, type DashboardData, type RecentMovementDisplay, type ReportQuery } from '../reportBrowse'
import { periodForBounds, periodSummary, readPeriodChoice, savePeriodChoice, type DateRange, type PeriodChoice } from '../reportPeriods'
import type { Session } from '../wire'

const props = defineProps<{
  session: Session
  data: DashboardData
  inheritedRange?: DateRange | null
  dashboardUi?: { export: boolean; catalog: boolean; unitLabels: Record<string, string>; recentMovementDisplay?: RecentMovementDisplay[] }
}>()
const initial = new URLSearchParams(location.search)
const selectors = { asOf: initial.get('asOf'), asOfDay: initial.get('asOfDay') }
const asOf = computed(() => navigationCutoff(selectors, props.data.asOf))
const appliedPlace = initial.get('placeId')
const appliedCategories = (initial.get('categoryIds') ?? '').split(',').filter(Boolean)
const appliedUncategorized = ['true', '1'].includes(initial.get('uncategorized') ?? '')
const placeId = ref(appliedPlace)
const selectedPlace = computed({
  get: () => placeId.value ? [placeId.value] : [],
  set: ids => { placeId.value = ids.at(-1) ?? null },
})
const appliedSelection = categoryFilter({ categoryIds: appliedCategories, uncategorized: appliedUncategorized })
const categories = ref([...appliedSelection])
const categorySource = useCategories()
const categoryRows = categorySource.rows
const forest = computed(() => categoryForest(categoryRows.value))
onMounted(() => { if (props.dashboardUi?.catalog) void categorySource.load() })
const period = ref<ReportQuery>({})
const periodChoice = ref<PeriodChoice | null>(null)
const periodValid = ref(true)
const nowDay = computed(() => listDate(props.data.asOf))
const movementPeriod = computed(() => props.data.operator?.restrictions.find(entry => entry.key === 'movementPeriod')?.value)
const movementBounds = computed(() => {
  if (movementPeriod.value === '全部时间') return { movementPeriod: 'all', from: null, through: null }
  const [from = null, through = null] = movementPeriod.value?.split(' 至 ', 2) ?? []
  return { movementPeriod: null, from, through }
})
const dateChoice = computed(() => props.inheritedRange
  ?? (movementBounds.value.movementPeriod === 'all' ? { kind: 'preset', preset: 'all' } as const
    : readPeriodChoice(props.session.accountId, 'dashboard', movementBounds.value) ?? periodForBounds(movementBounds.value, nowDay.value)))
const movementSummary = computed(() => periodSummary(movementBounds.value, dateChoice.value, Boolean(props.inheritedRange)))
const placeName = computed(() => props.data.restrictions.find(entry => entry.key === 'placeId')?.value ?? '所有可查看库位')
const categoryFallback = computed(() => props.data.operator?.restrictions.find(entry => entry.key === 'categoryIds')?.value)
const scope = computed(() => [placeName.value, appliedSelection.length ? null : '全部分类'].filter(Boolean).join(' · '))
function applyCategories(ids: string[]) {
  apply(categoryCriteria(ids))
}
const stock = computed(() => props.data.cards.find(card => card.destination === '/browse/stock'))
const exportQuery = computed(() => ({ profile: 'operator', ...stock.value?.filters, asOf: props.data.asOf }))
const linkScope = computed(() => ({ profile: 'operator', placeId: appliedPlace, asOf: asOf.value }))
const movementHref = computed(() => {
  const kindHref = props.data.operator?.kindCounts[0]?.href
  if (!kindHref) return reportPath('/browse/movements', {
    ...linkScope.value, categoryIds: appliedCategories, uncategorized: appliedUncategorized || null,
    from: movementBounds.value.from, through: movementBounds.value.through, periodMode: 'explicit',
  })
  const url = new URL(kindHref, location.origin)
  url.searchParams.delete('kind')
  return url.pathname + url.search
})

const quick = [
  { path: '/movements/new/receipt', label: '入库', icon: 'i-lucide-package-plus' },
  { path: '/movements/new/issue', label: '出库', icon: 'i-lucide-package-minus' },
  { path: '/loans/new', label: '借出', icon: 'i-lucide-redo-2' },
  { path: '/movements/new/transfer', label: '调拨', icon: 'i-lucide-arrow-right-left' },
].filter(action => props.data.actions.some(granted => granted.href === action.path))
const more = [
  ...props.data.actions.filter(action => !quick.some(entry => entry.path === action.href))
    .map(action => ({ label: action.label, to: action.href, external: true })),
  ...Object.entries(views).map(([view, label]) => ({
    label, to: view === 'movements' ? movementHref.value : reportPath(`/browse/${view}`, linkScope.value), external: true,
  })),
  { label: '已保存视图', to: '/saved-views', external: true },
]

function dashboardPath(overrides: ReportQuery) {
  return reportPath('/dashboard', {
    profile: 'operator', placeId: appliedPlace, ...selectors,
    categoryIds: appliedCategories,
    uncategorized: appliedUncategorized || null,
    from: initial.get('from'), through: initial.get('through'), movementPeriod: initial.get('movementPeriod'),
    periodMode: initial.get('periodMode'), ...overrides,
  })
}

function apply(overrides: ReportQuery = {}) {
  location.assign(dashboardPath(overrides))
}

function resetScope(open: boolean) {
  if (!open) return
  placeId.value = appliedPlace
  categories.value = [...appliedSelection]
}

function resetPeriod(open: boolean) {
  if (!open) return
  period.value = { ...movementBounds.value }
  periodChoice.value = dateChoice.value
  periodValid.value = true
}

function applyPeriod() {
  if (!periodValid.value) return
  savePeriodChoice(props.session.accountId, 'dashboard', period.value, periodChoice.value)
  apply({ movementPeriod: null, ...period.value, periodMode: 'explicit' })
}
</script>

<template>
  <Head title="库房总览" />
  <Shell :session="session">
    <header class="dashboard-header">
      <h1>库房总览</h1>
      <div class="dashboard-controls">
        <UButton class="touch" type="button" color="neutral" variant="outline" icon="i-lucide-refresh-cw"
          @click="apply()">刷新</UButton>
        <UModal v-if="dashboardUi?.export && stock" title="导出库存概览" description="使用当前总览库位和截止时间预览库存导出。">
          <UButton class="touch" type="button" color="neutral" variant="outline" icon="i-lucide-file-down">导出</UButton>
          <template #body>
            <OverlayMenuScope><ExportQueue :session="session" view="stock" :query="exportQuery" /></OverlayMenuScope>
          </template>
        </UModal>
      </div>
      <div class="dashboard-scope-picker">
        <UPopover :content="{ align: 'end' }" @update:open="resetScope">
          <UButton class="touch" type="button" color="neutral" variant="outline" trailing-icon="i-lucide-chevron-down">总览范围</UButton>
          <template #content="{ close }">
            <form class="dashboard-popover stack" aria-label="总览范围" @submit.prevent="apply({ placeId, ...categoryCriteria(forest.roots(categories)) })">
              <h2>总览范围</h2>
              <BrowsePlaceTree v-model="selectedPlace" />
              <UButton v-if="placeId" type="button" color="neutral" variant="ghost" @click="placeId = null">所有可查看库位</UButton>
              <template v-if="dashboardUi?.catalog">
                <CategoryPicker v-model="categories" :source="categorySource" />
              </template>
              <div class="actions">
                <UButton type="submit">应用范围</UButton>
                <UButton type="button" color="neutral" variant="ghost" @click="close">取消</UButton>
              </div>
            </form>
          </template>
        </UPopover>
      </div>
      <div class="dashboard-scope">
        <p>范围 {{ scope }} · <ListDate :value="data.asOf" cutoff /></p>
        <span v-if="!categoryRows.length && categoryFallback" class="text-muted">{{ categoryFallback }}</span>
        <CategoryChips :selected="appliedSelection" :rows="categoryRows" clear @change="applyCategories" />
      </div>
      <nav class="dashboard-quick" aria-label="快捷作业">
        <UButton v-for="action in quick" :key="action.path" class="touch quick-action" :to="action.path" external
          color="neutral" variant="outline" :icon="action.icon">{{ action.label }}</UButton>
        <UDropdownMenu :items="more" :modal="false" :content="{ align: 'start' }">
          <UButton class="touch" type="button" color="neutral" variant="outline" trailing-icon="i-lucide-chevron-down">更多</UButton>
        </UDropdownMenu>
      </nav>
    </header>

    <OperatorDashboardPanels :data="data" :place-id="appliedPlace" :movement-href="movementHref" :unit-labels="dashboardUi?.unitLabels" :recent-movement-display="dashboardUi?.recentMovementDisplay"
      :category-labels="Object.fromEntries(categoryRows.map(row => [row.id, forest.path(row.id)]))">
      <template v-if="dashboardUi?.catalog" #category-filter>
        <CategoryFilterSheet :source="categorySource" :selected="appliedSelection" label="筛选分类" @apply="applyCategories" />
      </template>
      <template #period>
        <UPopover :content="{ align: 'start' }" @update:open="resetPeriod">
          <UButton class="touch max-w-full whitespace-normal text-start" color="neutral" variant="outline" type="button"
            trailing-icon="i-lucide-chevron-down">流动日期 · {{ movementSummary }}</UButton>
          <template #content>
            <form class="dashboard-popover stack" aria-label="流动日期" @submit.prevent="applyPeriod">
              <ReportPeriodFields v-model="period" v-model:choice="periodChoice" v-model:valid="periodValid" :today="nowDay" dashboard />
              <UButton type="submit" :disabled="!periodValid">应用日期</UButton>
            </form>
          </template>
        </UPopover>
        <p class="mt-1 text-xs text-muted">日期仅影响货物流动</p>
      </template>
    </OperatorDashboardPanels>
  </Shell>
</template>

<style scoped>
.dashboard-header {
  display: grid; align-items: center; gap: .5rem;
  grid-template-columns: minmax(9rem, 1fr) auto auto minmax(0, max-content);
  grid-template-areas: "title controls scope range" "quick quick quick quick";
}
.dashboard-header h1 { grid-area: title; margin: 0; }
.dashboard-controls, .dashboard-quick { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
.dashboard-controls { grid-area: controls; }
.dashboard-quick { grid-area: quick; }
.dashboard-scope-picker { grid-area: scope; }
.dashboard-scope { grid-area: range; color: var(--secondary); font-size: var(--text-label); max-width: 38vw; overflow-wrap: anywhere; }
.dashboard-popover { width: min(22rem, calc(100vw - 2rem)); max-height: min(70vh, 40rem); overflow: auto; padding: .9rem; }
@media (max-width: 800px) {
  .dashboard-header {
    grid-template-columns: minmax(0, 1fr) auto;
    grid-template-areas: "title scope" "range range" "quick quick" "controls controls";
  }
  .dashboard-scope { text-align: end; max-width: none; }
  .dashboard-controls { justify-content: flex-end; }
}
@media (max-width: 599px) {
  .dashboard-quick :deep(.quick-action) { flex: 1; min-width: 3.6rem; flex-direction: column; gap: .25rem; min-height: 3.75rem; justify-content: center; }
}
</style>
