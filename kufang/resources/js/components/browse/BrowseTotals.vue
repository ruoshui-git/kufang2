<script setup lang="ts">
import { computed } from 'vue'
import { unitName } from '../../locale'
import { headers, type Totals } from '../../reportBrowse'
import { decimal } from './stockRegistry'

const props = defineProps<{ totals: Totals; matchedItems?: string | null; group?: boolean; summary?: boolean; unitLabels?: Record<string, string> }>()
const unitLabel = (code: string) => props.unitLabels?.[code] ?? unitName(code)
const values = computed(() => props.totals.byUnit.flatMap(({ baseUnit, quantities }) =>
  Object.entries(quantities).map(([key, value]) => ({
    key: JSON.stringify([baseUnit, key]), label: headers[key] ?? '数量', value: `${decimal(value)} ${unitLabel(baseUnit)}`,
  }))))
const itemCount = computed(() => props.matchedItems ?? props.totals.itemCount)
const available = computed(() => props.totals.byUnit.flatMap(({ baseUnit, quantities }) =>
  quantities.available === undefined ? [] : [{ code: baseUnit, value: `${decimal(quantities.available)} ${unitLabel(baseUnit)}` }]))
const counts = computed(() => [
  { label: '结果行', value: props.totals.rowCount === itemCount.value ? undefined : props.totals.rowCount },
  { label: '种物品', value: itemCount.value },
  { label: '单据', value: props.totals.recordCount },
  { label: '明细', value: props.totals.lineCount },
  { label: '库位', value: props.totals.placeCount },
].filter(count => count.value !== undefined))
</script>

<template>
  <div v-if="summary" class="browse-totals browse-summary">
    <span v-if="itemCount !== undefined"><b>{{ itemCount }} 种物品</b></span>
    <span v-if="totals.rowCount !== itemCount">{{ totals.rowCount }} 结果行</span>
    <span v-if="available[0]">可用库存 {{ available[0].value }}</span>
    <UPopover v-if="available.length > 1">
      <UButton size="xs" variant="ghost" color="neutral" type="button" trailing-icon="i-lucide-chevron-right"
        :aria-label="`+${available.length - 1} 单位 · 按单位查看可用库存`">+{{ available.length - 1 }} 单位</UButton>
      <template #content>
        <dl class="totals-popover">
          <div v-for="part in available" :key="part.code"><dt>{{ unitLabel(part.code) }}</dt><dd>{{ part.value }}</dd></div>
        </dl>
      </template>
    </UPopover>
  </div>
  <div v-else class="browse-totals" :class="{ 'group-totals': group }">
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
.browse-summary { gap: .2rem .5rem; }
.browse-summary > span + span::before { content: '·'; margin-inline-end: .5rem; }
.group-totals { flex-wrap: nowrap; white-space: nowrap; }
.totals-popover { display: grid; gap: .4rem; padding: .75rem; min-width: 9rem; }
.totals-popover div { display: flex; gap: 1rem; justify-content: space-between; font-variant-numeric: tabular-nums; }
</style>
