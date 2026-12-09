<script setup lang="ts">
import { computed } from 'vue'
import { unitName } from '../../locale'
import { headers, type Totals } from '../../reportBrowse'
import { decimal } from './stockRegistry'

const props = defineProps<{ totals: Totals; matchedItems?: string | null; group?: boolean }>()
const values = computed(() => props.totals.byUnit.flatMap(({ baseUnit, quantities }) =>
  Object.entries(quantities).map(([key, value]) => ({
    key: JSON.stringify([baseUnit, key]), label: headers[key] ?? key, value: `${decimal(value)} ${unitName(baseUnit)}`,
  }))))
const counts = computed(() => [
  { label: '结果行', value: props.totals.rowCount },
  { label: '物品', value: props.matchedItems ?? props.totals.itemCount },
  { label: '单据', value: props.totals.recordCount },
  { label: '明细', value: props.totals.lineCount },
  { label: '库位', value: props.totals.placeCount },
].filter(count => count.value !== undefined))
</script>

<template>
  <div class="browse-totals" :class="{ 'group-totals': group }">
    <span v-for="count in counts" :key="count.label"><b>{{ count.value }}</b> {{ count.label }}</span>
    <span v-for="quantity in values.slice(0, 2)" :key="quantity.key">{{ quantity.label }} <b>{{ quantity.value }}</b></span>
    <UPopover v-if="values.length > 2">
      <UButton size="xs" variant="ghost" color="neutral" type="button" :aria-label="group ? '分组数量明细' : '全部数量明细'">数量明细</UButton>
      <template #content>
        <dl class="totals-popover">
          <div v-for="quantity in values" :key="quantity.key"><dt>{{ quantity.label }}</dt><dd>{{ quantity.value }}</dd></div>
        </dl>
      </template>
    </UPopover>
  </div>
</template>

<style scoped>
.browse-totals { display: flex; align-items: center; gap: .35rem .9rem; flex-wrap: wrap; font-size: var(--text-label); color: var(--secondary); }
.browse-totals b { color: var(--ink); font-variant-numeric: tabular-nums; }
.group-totals { flex-wrap: nowrap; white-space: nowrap; }
.totals-popover { display: grid; gap: .4rem; padding: .75rem; min-width: 9rem; }
.totals-popover div { display: flex; gap: 1rem; justify-content: space-between; font-variant-numeric: tabular-nums; }
</style>
