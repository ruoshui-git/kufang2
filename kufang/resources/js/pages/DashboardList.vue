<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, onMounted } from 'vue'
import Shell from '../OperatorShell.vue'
import { categoryForest, useCategories } from '../categories'
import DetailHeader from '../components/DetailHeader.vue'
import ListDate from '../components/ListDate.vue'
import BrowseTotals from '../components/browse/BrowseTotals.vue'
import { navigationCutoff, reportPath, type DashboardBucket, type DashboardList } from '../reportBrowse'
import type { Session } from '../wire'

const props = defineProps<{ data: DashboardList; session: Session }>()
const titles = { category: '按类别查看库存分布', place: '按库位查看库存分布', empty: '空库位' }
const title = computed(() => titles[props.data.panel])
const query = new URLSearchParams(location.search)
const scope = {
  placeId: query.get('placeId'), categoryIds: query.get('categoryIds'), uncategorized: query.get('uncategorized'),
  asOf: query.get('asOf'), asOfDay: query.get('asOfDay'),
}
const back = computed(() => reportPath('/dashboard', {
  ...scope, asOf: navigationCutoff(scope, props.data.asOf), asOfDay: null,
}))
const next = computed(() => reportPath('/dashboard/lists', {
  ...scope, panel: props.data.panel, limit: query.get('limit'), cursor: props.data.nextCursor,
}))
const categories = useCategories()
const categoryLabels = computed(() => {
  const rows = categories.rows.value
  const forest = categoryForest(rows)
  return new Map(rows.map(row => [row.id, forest.path(row.id)]))
})
onMounted(() => {
  if (props.data.panel === 'category') void categories.load()
})

function label(bucket: DashboardBucket) {
  return props.data.panel === 'category' && bucket.key ? categoryLabels.value.get(bucket.key) ?? bucket.label : bucket.label
}
</script>

<template>
  <Head :title="title" />
  <Shell :session="session">
    <div class="space-y-4 min-w-0" data-dashboard-list>
      <DetailHeader :title="title" :back="{ label: '返回首页', to: back }" />
      <p class="text-muted tabular-nums">共 {{ data.count }} 个 · <ListDate :value="data.asOf" cutoff /></p>
      <UEmpty v-if="!data.rows.length" icon="i-lucide-warehouse" title="暂无可查看的结果" />
      <ul v-else-if="data.panel === 'empty'" class="grid gap-2" aria-label="空库位">
        <li v-for="place in data.rows" :key="place.placeId" class="rounded-lg border border-default bg-default">
          <ULink :to="place.href" external class="touch px-3 text-primary underline underline-offset-2 break-anywhere">{{ place.codePath }}</ULink>
        </li>
      </ul>
      <ol v-else class="grid gap-2" aria-label="库存分布">
        <li v-for="bucket in data.rows" :key="bucket.key ?? 'uncategorized'">
          <UCard :ui="{ body: 'p-3 sm:p-3' }">
            <h2 class="text-base">
              <ULink :to="bucket.href" external class="touch text-primary underline underline-offset-2 break-anywhere">{{ label(bucket) }}</ULink>
            </h2>
            <BrowseTotals :totals="{ rowCount: bucket.itemCount, itemCount: bucket.itemCount, byUnit: bucket.quantities }" />
          </UCard>
        </li>
      </ol>
      <UButton v-if="data.nextCursor" :to="next" external color="neutral" variant="outline" class="touch">下一页</UButton>
    </div>
  </Shell>
</template>
