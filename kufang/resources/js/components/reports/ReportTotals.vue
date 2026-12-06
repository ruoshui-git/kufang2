<script setup lang="ts">
import { unitName } from '../../locale'
import { headers, type Totals } from '../../reportBrowse'

defineProps<{ totals: Totals }>()
const counts = {
  rowCount: '结果行数', recordCount: '记录数', lineCount: '明细数', itemCount: '有库存或借用的物品',
  placeCount: '有库存或借用的库位', movementCount: '流动记录数', loanCount: '借用记录数',
} as const
</script>

<template>
  <dl class="report-totals">
    <div v-for="(label, key) in counts" v-show="totals[key] !== undefined" :key="key">
      <dt>{{ label }}</dt><dd>{{ totals[key] }}</dd>
    </div>
    <template v-for="{ baseUnit, quantities } in totals.byUnit" :key="baseUnit">
      <div v-for="(value, metric) in quantities" :key="metric">
        <dt>{{ headers[metric] }}（{{ unitName(baseUnit) }}）</dt><dd>{{ value }}</dd>
      </div>
    </template>
  </dl>
</template>

<style scoped>
.report-totals { display: flex; flex-wrap: wrap; gap: .3rem 1.15rem; }
.report-totals div { display: inline-flex; gap: .4rem; align-items: baseline; }
.report-totals dd { font-weight: 600; font-variant-numeric: tabular-nums; margin: 0; }
</style>
