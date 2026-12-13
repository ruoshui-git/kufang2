<script setup lang="ts">
import { computed, ref } from 'vue'
import { kindName, unitName } from '../../locale'
import { reportPath, type DashboardData, type RecentMovementDisplay } from '../../reportBrowse'
import BrowseTotals from '../browse/BrowseTotals.vue'
import { decimal } from '../browse/stockRegistry'
import DashboardPreview from './DashboardPreview.vue'

const props = defineProps<{ data: DashboardData; movementHref: string; placeId?: string | null; unitLabels?: Record<string, string>; recentMovementDisplay?: RecentMovementDisplay[]; categoryLabels?: Record<string, string> }>()
const panels = computed(() => props.data.operator)
const stock = computed(() => props.data.cards.find(card => card.destination === '/browse/stock'))
const categoryFiltered = computed(() => panels.value?.restrictions.some(entry =>
  entry.key === 'categoryIds' || entry.key === 'uncategorized'))
const loans = computed(() => props.data.cards.find(card => card.label === '未归还'))
const expiry = computed(() => props.data.cards.filter(card => card.destination === '/browse/expiry'))
const recentDistribution = computed(() => props.data.cards.find(card => card.label === '近 30 日发放'))
const stockMetrics = [
  { key: 'available', label: '可用库存' }, { key: 'total', label: '库存总量' },
  { key: 'loaned', label: '借出' }, { key: 'damaged', label: '损坏' },
]
const distributionTab = ref<'place' | 'category'>('place')
const distributions = computed(() => panels.value?.distribution.map(({ dimension }) => ({
  value: dimension, label: dimension === 'place' ? '按库位' : '按类别',
})) ?? [])
const distribution = computed(() => panels.value?.distribution.find(group => group.dimension === distributionTab.value))
const buckets = computed(() => distribution.value?.buckets ?? [])
const truncatedDistribution = computed(() => distribution.value && Number(distribution.value.count) > buckets.value.length
  ? distribution.value : null)
const truncatedEmpty = computed(() => panels.value && Number(panels.value.emptyPlaces.count) > panels.value.emptyPlaces.rows.length
  ? panels.value.emptyPlaces : null)
const maximum = computed(() => Number(buckets.value[0]?.itemCount ?? '1'))
const stockTiles = computed(() => stockMetrics.map(metric => ({
  ...metric,
  amounts: (stock.value?.totals.byUnit ?? []).flatMap(({ baseUnit, quantities }) => quantities[metric.key] === undefined ? [] : [{
    baseUnit, text: `${decimal(quantities[metric.key])} ${props.unitLabels?.[baseUnit] ?? unitName(baseUnit)}`,
  }]),
})))
</script>

<template>
  <div v-if="panels" class="dashboard-panels">
    <UCard v-if="stock" class="dashboard-stats">
      <template #header>
        <div class="dashboard-panel-heading">
          <h2>库存概览</h2>
          <UButton :to="reportPath(stock.destination, stock.filters)" external color="primary" variant="link">查看库存</UButton>
        </div>
      </template>
      <p v-if="categoryFiltered" class="mb-3 text-xs text-muted">库存概览仅按库位统计</p>
      <div class="dashboard-stats-grid">
        <UCard v-for="metric in stockTiles" :key="metric.key" class="bg-elevated/50" :ui="{ body: 'p-3 sm:p-3' }">
          <h3 class="text-sm text-muted">{{ metric.label }}</h3>
          <ul v-if="metric.amounts.length" class="mt-2 grid gap-1 font-semibold tabular-nums">
            <li v-for="unit in metric.amounts.slice(0, 3)" :key="unit.baseUnit">{{ unit.text }}</li>
          </ul>
          <p v-else class="mt-2 text-muted">暂无数量</p>
          <UPopover v-if="metric.amounts.length > 3">
            <UButton class="touch" color="neutral" variant="ghost" type="button" trailing-icon="i-lucide-chevron-right"
              :aria-label="`+${metric.amounts.length - 3} 单位，查看${metric.label}的全部单位`">+{{ metric.amounts.length - 3 }} 单位</UButton>
            <template #content>
              <ul class="grid gap-1 p-3">
                <li v-for="unit in metric.amounts" :key="unit.baseUnit">{{ unit.text }}</li>
              </ul>
            </template>
          </UPopover>
        </UCard>
      </div>
    </UCard>

    <UCard class="dashboard-movements">
      <template #header>
        <div class="dashboard-panel-heading">
          <h2>货物流动</h2>
          <UButton :to="movementHref" external color="primary" variant="link">查看记录</UButton>
        </div>
      </template>
      <slot name="period" />
      <h3 class="sr-only">货物流动类型</h3>
      <ul class="dashboard-kinds" aria-label="货物流动类型">
        <li v-for="entry in panels.kindCounts" :key="entry.kind">
          <UButton :to="entry.href" external class="rounded-full touch" color="primary" variant="soft">
            {{ kindName(entry.kind) }} {{ entry.count }}
          </UButton>
        </li>
      </ul>
      <div class="dashboard-panel-heading mt-3">
        <h3 class="text-base">近期货物流动</h3>
        <UButton v-if="recentDistribution" :to="reportPath(recentDistribution.destination, { profile: 'operator', ...recentDistribution.filters, periodMode: 'explicit' })"
          external color="primary" variant="link">{{ recentDistribution.label }}</UButton>
      </div>
      <DashboardPreview :place-id="placeId" :rows="panels.recentEvents" :unit-labels="unitLabels" :movement-display="recentMovementDisplay" />
    </UCard>

    <UCard class="dashboard-distribution">
      <template #header><h2>库存分布</h2></template>
      <UTabs v-if="distributions.length > 1" v-model="distributionTab" :items="distributions" :content="false" aria-label="库存分布维度" />
      <div v-if="distributionTab === 'category' && $slots['category-filter']" class="mt-2">
        <slot name="category-filter" />
      </div>
      <UEmpty v-if="!buckets.length" icon="i-lucide-warehouse" title="暂无可查看的库存" />
      <ol v-else class="mt-3 grid gap-2">
        <li v-for="bucket in buckets" :key="bucket.key ?? 'uncategorized'" class="distribution-row">
          <ULink :to="bucket.href" external class="text-primary underline underline-offset-2 break-anywhere">{{ distributionTab === 'category' && bucket.key ? categoryLabels?.[bucket.key] ?? bucket.label : bucket.label }}</ULink>
          <UProgress :model-value="Number(bucket.itemCount)" :max="maximum" :aria-label="`${bucket.label}物品种数`" />
          <strong class="tabular-nums">{{ bucket.itemCount }}</strong>
          <UPopover :content="{ align: 'end' }">
            <UButton color="neutral" variant="ghost" icon="i-lucide-ellipsis" class="touch"
              :aria-label="`查看${bucket.label}的库存数量`" />
            <template #content>
              <div class="p-3">
                <BrowseTotals :totals="{ rowCount: bucket.itemCount, itemCount: bucket.itemCount, byUnit: bucket.quantities }"
                  :unit-labels="unitLabels" />
              </div>
            </template>
          </UPopover>
        </li>
      </ol>
      <div v-if="truncatedDistribution" class="mt-2 flex flex-wrap items-center justify-between gap-x-3" data-dashboard-cap="distribution">
        <span class="text-muted">前 10 个 · 共 {{ truncatedDistribution.count }} 个</span>
        <UButton :to="truncatedDistribution.allHref" external variant="link" class="touch">查看全部</UButton>
      </div>
      <UCollapsible class="mt-4">
        <UButton class="touch" color="neutral" variant="ghost" trailing-icon="i-lucide-chevron-down">空库位 · {{ panels.emptyPlaces.count }}</UButton>
        <template #content>
          <UEmpty v-if="!panels.emptyPlaces.rows.length" icon="i-lucide-warehouse" title="暂无可查看的空库位" />
          <ul v-else class="grid gap-1" aria-label="空库位">
            <li v-for="place in panels.emptyPlaces.rows" :key="place.placeId">
              <ULink :to="place.href" external class="touch text-link">{{ place.codePath }}</ULink>
            </li>
          </ul>
          <div v-if="truncatedEmpty" class="mt-2 flex flex-wrap items-center justify-between gap-x-3" data-dashboard-cap="empty">
            <span class="text-muted">前 10 个 · 共 {{ truncatedEmpty.count }} 个</span>
            <UButton :to="truncatedEmpty.allHref" external variant="link" class="touch">查看全部</UButton>
          </div>
        </template>
      </UCollapsible>
    </UCard>

    <UCard class="dashboard-loans">
      <template #header>
        <div class="dashboard-panel-heading">
          <h2>借出中</h2>
          <UButton v-if="loans" :to="reportPath(loans.destination, { profile: 'operator', ...loans.filters, periodMode: 'explicit' })"
            external color="primary" variant="link">查看借用</UButton>
        </div>
      </template>
      <div v-if="loans" role="region" aria-label="未归还借用">
        <p v-if="categoryFiltered" class="text-xs text-muted">未归还总计仅按库位统计</p>
        <BrowseTotals :totals="loans.totals" :unit-labels="unitLabels" />
      </div>
      <DashboardPreview :place-id="placeId" :rows="panels.outstandingPreview" :unit-labels="unitLabels" />
    </UCard>

    <UCard class="dashboard-expiry">
      <template #header><h2>效期</h2></template>
      <p v-if="categoryFiltered" class="text-xs text-muted">效期总计仅按库位统计</p>
      <ul class="dashboard-kinds" aria-label="效期状态">
        <li v-for="card in expiry" :key="card.label">
          <UButton :to="reportPath(card.destination, { profile: 'operator', ...card.filters })" external color="primary"
            variant="soft" class="rounded-full touch">{{ card.label }} {{ card.totals.rowCount }}</UButton>
        </li>
      </ul>
      <h3 class="mt-3 text-base">批次效期</h3>
      <DashboardPreview expiry :place-id="placeId" :rows="panels.expiryPreview" :unit-labels="unitLabels" />
    </UCard>
  </div>
</template>

<style scoped>
.dashboard-panels { display: grid; align-items: start; gap: 1rem; min-width: 0; }
.dashboard-panel-heading { display: flex; align-items: center; justify-content: space-between; gap: .5rem; }
.dashboard-panel-heading h2 { margin: 0; }
.dashboard-stats-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .7rem; }
.dashboard-kinds { display: flex; flex-wrap: wrap; gap: .45rem; margin-block: .6rem; }
.distribution-row { min-height: 2.4rem; display: grid; align-items: center; gap: .75rem; grid-template-columns: minmax(0, 1fr) 2fr minmax(2rem, auto) auto; }
@media (min-width: 1024px) {
  .dashboard-panels { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 1023px) {
  .dashboard-distribution { grid-row: 5; }
}
</style>
