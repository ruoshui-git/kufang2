<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../OperatorShell.vue'
import StockBrowse from '../components/browse/StockBrowse.vue'
import type { OperatorResult, StockUi } from '../components/browse/stockRegistry'
import { views } from '../reportBrowse'
import type { Session } from '../wire'

defineProps<{ session: Session; data: OperatorResult; stockUi?: StockUi }>()
</script>

<template>
  <Head :title="views[data.view]" />
  <Shell :session="session">
    <StockBrowse :key="data.view" :session="session" :data="data" :stock-ui="stockUi" />
  </Shell>
</template>
