<script setup lang="ts">
import { warehouseMetrics, type WarehouseRollup } from '../warehouse'

defineProps<{ title: string; rollup: WarehouseRollup }>()
</script>

<template>
  <section class="grid min-w-0 content-start gap-2">
    <h3 class="font-semibold">{{ title }}</h3>
    <p>{{ rollup.itemCount }} 种物品</p>
    <div v-for="unit in rollup.byUnit" :key="unit.baseUnit" class="rounded-md border border-default p-2">
      <p class="break-anywhere font-medium">{{ unit.baseUnit }}</p>
      <dl class="flex flex-wrap gap-x-4 gap-y-1">
        <div v-for="(label, metric) in warehouseMetrics" :key="metric">
          <dt class="text-muted">{{ label }}</dt>
          <dd class="break-anywhere tabular-nums">{{ unit.quantities[metric] }}</dd>
        </div>
      </dl>
    </div>
  </section>
</template>
