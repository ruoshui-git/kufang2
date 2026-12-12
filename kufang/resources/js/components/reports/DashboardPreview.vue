<script setup lang="ts">
import { computed } from 'vue'
import { unitName } from '../../locale'
import { documentTitle } from '../../documentLabels'
import { headers, type DashboardRow, type RecentMovementDisplay } from '../../reportBrowse'
import ListDate from '../ListDate.vue'
import BrowseCover from '../browse/BrowseCover.vue'
import { decimal, movementQuantity } from '../browse/stockRegistry'

const props = defineProps<{ rows: DashboardRow[]; expiry?: boolean; placeId?: string | null; unitLabels?: Record<string, string>; movementDisplay?: RecentMovementDisplay[] }>()
const displayRows = computed(() => {
  const displayById = new Map(props.movementDisplay?.map(entry => [entry.eventId, entry]))
  return props.rows.map(row => ({
    ...row,
    movement: typeof row.id === 'string' ? displayById.get(row.id) : undefined,
  }))
})
</script>

<template>
  <UEmpty v-if="!rows.length" icon="i-lucide-inbox" title="暂无可查看的记录" :ui="{ root: 'py-5' }" />
  <ul v-else class="divide-y divide-default">
    <li v-for="row in displayRows" :key="row.href + JSON.stringify(row.id)" class="flex flex-wrap items-center gap-2 py-2"
      :data-dashboard-movement="row.movement ? '' : undefined">
      <BrowseCover v-if="row.movement || row.thumbnail" :cover="row.movement ? row.movement.thumbnail : row.thumbnail"
        :place-id="(expiry && Array.isArray(row.id) ? row.id[0] : null) ?? placeId"
        :name="row.movement?.itemName ?? (expiry ? row.title : '物品图片')" />
      <div class="flex-1 min-w-28">
        <ULink :to="row.href" external class="font-medium text-primary underline underline-offset-2 break-words">
          {{ expiry ? row.title : `${documentTitle(row.movement?.kind ?? 'checkout')} ${row.id}` }}
        </ULink>
        <p v-if="row.movement" class="break-anywhere">{{ row.movement.itemName ?? `${row.movement.itemCount} 种物品` }}</p>
        <p v-if="row.effectiveAt || row.dueOn || row.expiryLast" class="text-sm text-muted">
          <ListDate v-if="!row.movement && row.dueOn" :value="row.dueOn" />
          <ListDate v-else-if="row.effectiveAt" :value="row.effectiveAt" show-time />
          <ListDate v-else-if="row.expiryLast" :value="row.expiryLast" />
        </p>
      </div>
      <p v-if="row.movement" class="text-sm font-semibold tabular-nums text-end" data-dashboard-movement-quantity>
        {{ row.byUnit.map(({ baseUnit, quantities }) => movementQuantity(quantities.netAvailable, baseUnit, unitLabels)).join('、') || '—' }}
      </p>
      <ul v-else class="text-xs text-muted min-w-0 sm:text-end">
        <li v-for="{ baseUnit, quantities } in row.byUnit" :key="baseUnit">
          <span v-for="(value, metric) in quantities" :key="metric" class="inline-block me-2">
            {{ headers[metric] ?? '数量' }} <strong>{{ decimal(value) }} {{ unitLabels?.[baseUnit] ?? unitName(baseUnit) }}</strong>
          </span>
        </li>
      </ul>
    </li>
  </ul>
</template>
