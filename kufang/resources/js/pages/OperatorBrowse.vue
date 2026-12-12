<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../OperatorShell.vue'
import StockBrowse from '../components/browse/StockBrowse.vue'
import type { OperatorResult, StockUi } from '../components/browse/stockRegistry'
import { operatorTitles } from '../reportBrowse'
import type { DateRange } from '../reportPeriods'
import type { Session } from '../wire'

defineProps<{ session: Session; data: OperatorResult; stockUi?: StockUi; inheritedRange?: DateRange | null }>()
</script>

<template>
  <Head :title="operatorTitles[data.view]" />
  <Shell :session="session" :title="operatorTitles[data.view]">
    <StockBrowse :key="data.view" :session="session" :data="data" :stock-ui="stockUi" :inherited-range="inheritedRange" />
  </Shell>
</template>
