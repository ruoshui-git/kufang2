<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Shell from '../OperatorShell.vue'
import BrowsePlaceTree from '../components/browse/BrowsePlaceTree.vue'
import StockCategoryRail from '../components/browse/StockCategoryRail.vue'
import ExportQueue from '../components/ExportQueue.vue'
import ListDate from '../components/ListDate.vue'
import OperatorDashboardPanels from '../components/reports/OperatorDashboardPanels.vue'
import { listDate } from '../locale'
import { reportPath, views, type DashboardData, type RecentMovementDisplay, type ReportQuery } from '../reportBrowse'
import type { Session } from '../wire'

const props = defineProps<{
  session: Session
  data: DashboardData
  dashboardUi?: { export: boolean; catalog: boolean; unitLabels: Record<string, string>; recentMovementDisplay?: RecentMovementDisplay[] }
}>()
const initial = new URLSearchParams(location.search)
const appliedPlace = initial.get('placeId')
const appliedCategories = (initial.get('categoryIds') ?? '').split(',').filter(Boolean)
const appliedUncategorized = initial.get('uncategorized') === 'true'
const placeId = ref(appliedPlace)
const selectedPlace = computed({
  get: () => placeId.value ? [placeId.value] : [],
  set: ids => { placeId.value = ids.at(-1) ?? null },
})
const categories = ref([...appliedCategories])
const uncategorized = ref(appliedUncategorized)
const from = ref('')
const through = ref('')
const nowDay = computed(() => listDate(props.data.asOf))
const movementPeriod = computed(() => props.data.operator?.restrictions.find(entry => entry.key === 'movementPeriod')?.value)
const placeName = computed(() => props.data.restrictions.find(entry => entry.key === 'placeId')?.value ?? '所有可查看库位')
const categoryName = computed(() => props.data.operator?.restrictions.find(entry => entry.key === 'categoryIds')?.value)
const scope = computed(() => [
  placeName.value,
  [categoryName.value, appliedUncategorized ? '未分类' : null].filter(Boolean).join(' / ') || '全部类别',
].join(' · '))
const stock = computed(() => props.data.cards.find(card => card.destination === '/browse/stock'))
const exportQuery = computed(() => ({ profile: 'operator', ...stock.value?.filters }))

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
    label, to: reportPath(`/browse/${view}`, { profile: 'operator', placeId: appliedPlace }), external: true,
  })),
  { label: '已保存视图', to: '/saved-views', external: true },
]

function apply(overrides: ReportQuery = {}) {
  location.assign(reportPath('/dashboard', {
    profile: 'operator', placeId: appliedPlace,
    categoryIds: appliedCategories,
    uncategorized: appliedUncategorized || null,
    from: initial.get('from'), through: initial.get('through'), ...overrides,
  }))
}

function resetScope(open: boolean) {
  if (!open) return
  placeId.value = appliedPlace
  categories.value = [...appliedCategories]
  uncategorized.value = appliedUncategorized
}

function resetPeriod(open: boolean) {
  if (!open) return
  const [start, end] = movementPeriod.value?.split(' 至 ', 2) ?? []
  from.value = start ?? ''
  through.value = end ?? ''
}

function pickPeriod(days: number | 'month') {
  const end = new Date(`${nowDay.value}T12:00:00Z`)
  const start = days === 'month'
    ? `${nowDay.value.slice(0, 7)}-01`
    : new Date(end.getTime() - (days - 1) * 86_400_000).toISOString().slice(0, 10)
  apply({ from: start, through: nowDay.value })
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
          <template #body><ExportQueue :session="session" view="stock" :query="exportQuery" /></template>
        </UModal>
      </div>
      <div class="dashboard-scope-picker">
        <UPopover :content="{ align: 'end' }" @update:open="resetScope">
          <UButton class="touch" type="button" color="neutral" variant="outline" trailing-icon="i-lucide-chevron-down">总览范围</UButton>
          <template #content="{ close }">
            <form class="dashboard-popover stack" aria-label="总览范围" @submit.prevent="apply({ placeId, categoryIds: categories, uncategorized: uncategorized || null })">
              <h2>总览范围</h2>
              <BrowsePlaceTree v-model="selectedPlace" />
              <UButton v-if="placeId" type="button" color="neutral" variant="ghost" @click="placeId = null">所有可查看库位</UButton>
              <template v-if="dashboardUi?.catalog">
                <StockCategoryRail :selected="categories" @change="categories = $event" />
                <UCheckbox v-model="uncategorized" label="包含未分类物品" />
              </template>
              <div class="actions">
                <UButton type="submit">应用范围</UButton>
                <UButton type="button" color="neutral" variant="ghost" @click="close">取消</UButton>
              </div>
            </form>
          </template>
        </UPopover>
      </div>
      <p class="dashboard-scope">范围 {{ scope }} · <ListDate :value="data.asOf" show-time /></p>
      <nav class="dashboard-quick" aria-label="快捷作业">
        <UButton v-for="action in quick" :key="action.path" class="touch quick-action" :to="action.path" external
          color="neutral" variant="outline" :icon="action.icon">{{ action.label }}</UButton>
        <UDropdownMenu :items="more" :modal="false" :content="{ align: 'start' }">
          <UButton class="touch" type="button" color="neutral" variant="outline" trailing-icon="i-lucide-chevron-down">更多</UButton>
        </UDropdownMenu>
      </nav>
    </header>

    <OperatorDashboardPanels :data="data" :unit-labels="dashboardUi?.unitLabels" :recent-movement-display="dashboardUi?.recentMovementDisplay">
      <template #period>
        <UPopover :content="{ align: 'start' }" @update:open="resetPeriod">
          <UButton class="touch" color="neutral" variant="outline" type="button"
            trailing-icon="i-lucide-chevron-down">流动日期 · {{ movementPeriod }}</UButton>
          <template #content>
            <form class="dashboard-popover stack" aria-label="流动日期" @submit.prevent="apply({ from, through })">
              <div class="actions">
                <UButton type="button" color="neutral" variant="outline" @click="pickPeriod(7)">近 7 日</UButton>
                <UButton type="button" color="neutral" variant="outline" @click="pickPeriod(30)">近 30 日</UButton>
                <UButton type="button" color="neutral" variant="outline" @click="pickPeriod('month')">本月</UButton>
              </div>
              <UFormField label="流动起始日期"><UInput v-model="from" required pattern="[0-9]{4}-[0-9]{2}-[0-9]{2}" placeholder="YYYY-MM-DD" class="w-full" /></UFormField>
              <UFormField label="流动结束日期"><UInput v-model="through" required pattern="[0-9]{4}-[0-9]{2}-[0-9]{2}" placeholder="YYYY-MM-DD" class="w-full" /></UFormField>
              <UButton type="submit">应用日期</UButton>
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
