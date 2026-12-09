<script setup lang="ts">
import type { TableColumn } from '@nuxt/ui'
import DetailPageState from './DetailPageState.vue'
import ListDate from './ListDate.vue'
import { usePrivatePages } from '../privatePages'
import { reportPath } from '../reportBrowse'
import { custodyStates } from './detailLabels'

type Trace = { id: string; code?: string; assetTag?: string; manufacturedOn?: string | null; first?: string | null; last?: string | null;
  state?: keyof typeof custodyStates; manufacturerSerial?: string | null; placeId?: string | null; codePath?: string | null }
const props = defineProps<{ itemId: string; tracking: 'lot' | 'serial' }>()
const lots = props.tracking === 'lot'
const path = lots ? '/lots' : '/units/tracked'
const { rows, next, busy, failed, load } = usePrivatePages<Trace>(reportPath(path, { itemId: props.itemId, limit: 12 }))
const title = lots ? '批次与效期' : '单件与保管'
const columns: TableColumn<Trace>[] = lots ? [
  { id: 'identity', header: '批次' }, { id: 'manufactured', header: '生产日期' }, { id: 'expiry', header: '效期' },
] : [
  { id: 'identity', header: '单件编号' }, { id: 'manufacturerSerial', header: '制造商序列号' },
  { id: 'state', header: '保管状态' }, { id: 'place', header: '关联库位' },
]
</script>

<template>
  <UCard :data-detail-item-trace="tracking">
    <template #header><h2>{{ title }}</h2></template>
    <UTable v-if="rows.length" :data="rows" :columns="columns" :caption="title" :ui="{ caption: 'sr-only' }">
      <template #identity-cell="{ row }"><ULink :to="`${path}/${row.original.id}`" external class="text-link">{{ row.original.code ?? row.original.assetTag }}</ULink></template>
      <template #manufactured-cell="{ row }"><ListDate v-if="row.original.manufacturedOn" :value="row.original.manufacturedOn" /><span v-else>—</span></template>
      <template #expiry-cell="{ row }">
        <template v-if="row.original.first">
          <ListDate :value="row.original.first" /><template v-if="row.original.last && row.original.last !== row.original.first"> 至 <ListDate :value="row.original.last" /></template>
        </template>
        <span v-else>日期未知</span>
      </template>
      <template #manufacturerSerial-cell="{ row }">{{ row.original.manufacturerSerial ?? '—' }}</template>
      <template #state-cell="{ row }">{{ row.original.state ? custodyStates[row.original.state] : '—' }}</template>
      <template #place-cell="{ row }">
        <ULink v-if="row.original.placeId && row.original.codePath" :to="`/places/${row.original.placeId}`" external class="text-link">{{ row.original.codePath }}</ULink>
        <span v-else>—</span>
      </template>
    </UTable>
    <DetailPageState :title="title" :empty="!rows.length" :busy="busy" :failed="failed" :next="next" @load="load" />
  </UCard>
</template>
