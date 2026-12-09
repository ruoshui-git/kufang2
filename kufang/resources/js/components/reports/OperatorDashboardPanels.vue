<script setup lang="ts">
import { computed } from 'vue'
import { kindName, unitName } from '../../locale'
import { headers, type DashboardData } from '../../reportBrowse'
import ListDate from '../ListDate.vue'
import BrowseCover from '../browse/BrowseCover.vue'
import BrowseTotals from '../browse/BrowseTotals.vue'

const props = defineProps<{ panels: NonNullable<DashboardData['operator']> }>()
const previews = computed(() => [
  { label: '近期货物流动', rows: props.panels.recentEvents },
  { label: '批次效期', rows: props.panels.expiryPreview },
  { label: '未归还借用', rows: props.panels.outstandingPreview },
])
</script>

<template>
  <div class="grid gap-4">
    <UCard>
      <template #header><h2>货物流动类型</h2></template>
      <ul class="grid gap-2 grid-cols-2 sm:grid-cols-3 lg:grid-cols-6">
        <li v-for="entry in panels.kindCounts" :key="entry.kind">
          <ULink :to="entry.href" external class="flex gap-2 items-center min-h-11 text-primary">
            {{ kindName(entry.kind) }} <UBadge color="neutral" variant="soft">{{ entry.count }}</UBadge>
          </ULink>
        </li>
      </ul>
    </UCard>
    <div class="grid gap-4 xl:grid-cols-3">
      <UCard v-for="preview in previews" :key="preview.label" class="min-w-0">
        <template #header><h2>{{ preview.label }}</h2></template>
        <UEmpty v-if="!preview.rows.length" icon="i-lucide-inbox" title="暂无可查看的记录" />
        <ul v-else class="divide-y divide-default">
          <li v-for="row in preview.rows" :key="row.href + JSON.stringify(row.id)" class="flex items-start gap-2 py-2">
            <BrowseCover :cover="row.thumbnail" :name="row.title" />
            <div class="grid min-w-0">
              <ULink :to="row.href" external class="text-primary break-words">{{ row.title }}</ULink>
              <p v-if="row.effectiveAt || row.dueOn || row.expiryLast" class="text-muted">
                <ListDate v-if="row.effectiveAt" :value="row.effectiveAt" show-time />
                <ListDate v-else :value="(row.dueOn ?? row.expiryLast)!" />
              </p>
              <ul class="text-sm text-muted">
                <li v-for="{ baseUnit, quantities } in row.byUnit" :key="baseUnit">
                  <span v-for="(value, metric) in quantities" :key="metric" class="me-2">
                    {{ headers[metric] ?? '数量' }} {{ value }} {{ unitName(baseUnit) }}
                  </span>
                </li>
              </ul>
            </div>
          </li>
        </ul>
      </UCard>
    </div>
    <div class="grid gap-4 xl:grid-cols-3">
      <UCard v-for="distribution in panels.distribution" :key="distribution.dimension">
        <template #header><h2>{{ distribution.dimension === 'category' ? '类别分布' : '库位分布' }}</h2></template>
        <UEmpty v-if="!distribution.buckets.length" icon="i-lucide-inbox" title="暂无可查看的库存" />
        <ol v-else class="divide-y divide-default">
          <li v-for="bucket in distribution.buckets" :key="bucket.key ?? 'uncategorized'" class="py-2">
            <ULink :to="bucket.href" external class="text-primary">{{ bucket.label }} · {{ bucket.itemCount }} 种物品</ULink>
            <BrowseTotals :totals="{ byUnit: bucket.quantities, rowCount: bucket.itemCount, itemCount: bucket.itemCount }" summary />
          </li>
        </ol>
      </UCard>
      <UCard>
        <template #header><h2>空库位 · {{ panels.emptyPlaces.count }}</h2></template>
        <UEmpty v-if="!panels.emptyPlaces.rows.length" icon="i-lucide-warehouse" title="暂无可查看的空库位" />
        <ul v-else class="grid gap-2">
          <li v-for="place in panels.emptyPlaces.rows" :key="place.placeId">
            <ULink :to="place.href" external class="text-primary">{{ place.codePath }}</ULink>
          </li>
        </ul>
      </UCard>
    </div>
  </div>
</template>
