<script setup lang="ts">
import { computed } from 'vue'
import ListDate from './ListDate.vue'
import { usePrivatePages } from '../privatePages'
import { reportPath } from '../reportBrowse'

type Trace = { id: string; code?: string; assetTag?: string; first?: string | null; last?: string | null }
const props = defineProps<{ itemId: string; tracking: 'lot' | 'serial' }>()
const lots = props.tracking === 'lot'
const { rows, next, busy, failed, load } = usePrivatePages<Trace>(reportPath(lots ? '/lots' : '/units/tracked', { itemId: props.itemId }))
const title = computed(() => lots ? '批次与效期' : '序列号与保管')
</script>

<template>
  <UCard>
    <template #header><h2>{{ title }}</h2></template>
    <USkeleton v-if="busy && !rows.length" class="h-10 w-full" role="status" :aria-label="`正在加载${title}`" />
    <ul v-if="rows.length" class="grid gap-2">
      <li v-for="row in rows" :key="row.id" class="flex flex-wrap gap-2">
        <ULink :to="`/${lots ? 'lots' : 'units/tracked'}/${row.id}`" external class="text-primary">{{ row.code ?? row.assetTag }}</ULink>
        <span v-if="row.first" class="text-muted"><ListDate :value="row.first" />
          <template v-if="row.last && row.last !== row.first"> 至 <ListDate :value="row.last" /></template>
        </span>
      </li>
    </ul>
    <UEmpty v-if="!busy && !rows.length && !failed" icon="i-lucide-package" title="暂无可查看的记录" />
    <UAlert v-if="failed" color="error" variant="soft" title="无法加载记录" role="alert" />
    <UButton v-if="next || failed" color="neutral" variant="outline" class="mt-2" :loading="busy" @click="load">
      {{ failed ? '重试' : '加载更多' }}
    </UButton>
  </UCard>
</template>
