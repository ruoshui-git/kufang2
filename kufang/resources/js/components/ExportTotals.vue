<script setup lang="ts">
import { exportMetrics, type ExportTotals } from '../exportJobs'

defineProps<{ totals: ExportTotals }>()
</script>

<template>
  <dl class="details">
    <dt>明细行数</dt><dd>{{ totals.rowCount }}</dd>
    <template v-if="totals.recordCount != null">
      <dt>记录数</dt><dd>{{ totals.recordCount }}</dd>
    </template>
    <template v-if="totals.lineCount != null">
      <dt>业务行数</dt><dd>{{ totals.lineCount }}</dd>
    </template>
    <template v-if="totals.itemCount != null">
      <dt>物品数</dt><dd>{{ totals.itemCount }}</dd>
    </template>
    <template v-if="totals.placeCount != null">
      <dt>库位数</dt><dd>{{ totals.placeCount }}</dd>
    </template>
    <template v-if="totals.movementCount != null">
      <dt>流动记录数</dt><dd>{{ totals.movementCount }}</dd>
    </template>
    <template v-if="totals.loanCount != null">
      <dt>借用记录数</dt><dd>{{ totals.loanCount }}</dd>
    </template>
    <template v-for="unit in totals.byUnit" :key="unit.baseUnit">
      <dt>{{ unit.baseUnit }}</dt>
      <dd>
        <ul>
          <li v-for="(value, name) in unit.quantities" :key="name">{{ exportMetrics[name] ?? name }} {{ value }}</li>
        </ul>
      </dd>
    </template>
  </dl>
</template>
