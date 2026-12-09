<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../OperatorShell.vue'
import BrowseProjection from '../components/browse/BrowseProjection.vue'
import StockBrowse from '../components/browse/StockBrowse.vue'
import type { OperatorResult } from '../components/browse/stockRegistry'
import { views } from '../reportBrowse'
import type { Session } from '../wire'

defineProps<{ session: Session; data: OperatorResult }>()
</script>

<template>
  <Head :title="views[data.view]" />
  <Shell :session="session">
    <StockBrowse v-if="data.view === 'stock'" :session="session" :data="data" />
    <BrowseProjection v-else :data="data" />
  </Shell>
</template>
