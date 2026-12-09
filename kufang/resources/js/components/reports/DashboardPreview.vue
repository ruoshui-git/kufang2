<script setup lang="ts">
import { kindName, unitName } from '../../locale'
import { headers, type DashboardRow } from '../../reportBrowse'
import ListDate from '../ListDate.vue'
import BrowseCover from '../browse/BrowseCover.vue'
import { decimal } from '../browse/stockRegistry'

defineProps<{ rows: DashboardRow[]; unitLabels?: Record<string, string>; movement?: boolean }>()
function eventTitle(title: string) {
  const [kind, id] = title.split(' · ', 2)
  return id ? `${kindName(kind)} · ${id}` : title
}
</script>

<template>
  <UEmpty v-if="!rows.length" icon="i-lucide-inbox" title="暂无可查看的记录" :ui="{ root: 'py-5' }" />
  <ul v-else class="divide-y divide-default">
    <li v-for="row in rows" :key="row.href + JSON.stringify(row.id)" class="flex flex-wrap items-center gap-2 py-2">
      <BrowseCover v-if="row.thumbnail" :cover="row.thumbnail" :name="row.title" />
      <div class="flex-1 min-w-28">
        <ULink :to="row.href" external class="font-medium text-primary underline underline-offset-2 break-words">
          {{ movement ? eventTitle(row.title) : row.title }}
        </ULink>
        <p v-if="row.effectiveAt || row.dueOn || row.expiryLast" class="text-sm text-muted">
          <ListDate v-if="!movement && row.dueOn" :value="row.dueOn" />
          <ListDate v-else-if="row.effectiveAt" :value="row.effectiveAt" show-time />
          <ListDate v-else-if="row.expiryLast" :value="row.expiryLast" />
        </p>
      </div>
      <ul class="text-xs text-muted min-w-0 sm:text-end">
        <li v-for="{ baseUnit, quantities } in row.byUnit" :key="baseUnit">
          <span v-for="(value, metric) in quantities" :key="metric" class="inline-block me-2">
            {{ headers[metric] ?? '数量' }} <strong>{{ decimal(value) }} {{ unitLabels?.[baseUnit] ?? unitName(baseUnit) }}</strong>
          </span>
        </li>
      </ul>
    </li>
  </ul>
</template>
