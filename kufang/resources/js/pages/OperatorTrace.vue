<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import type { TableColumn } from '@nuxt/ui'
import { computed } from 'vue'
import Shell from '../OperatorShell.vue'
import DetailHeader from '../components/DetailHeader.vue'
import DetailPageState from '../components/DetailPageState.vue'
import ListDate from '../components/ListDate.vue'
import { custodyStates } from '../components/detailLabels'
import { kindName } from '../locale'
import { usePrivatePages } from '../privatePages'
import { reportPath } from '../reportBrowse'
import type { LotEvidence, Posted, Session } from '../wire'

type Lot = LotEvidence & { id: string; itemId: string; code: string }
type Unit = { id: string; itemId: string; assetTag: string; manufacturerSerial: string | null;
  state: keyof typeof custodyStates; placeId: string | null; codePath: string | null }
const props = defineProps<{ data: Lot | Unit; session: Session; canViewItem: boolean }>()
const lot = computed(() => 'code' in props.data ? props.data : null)
const unit = computed(() => 'assetTag' in props.data ? props.data : null)
const title = computed(() => lot.value ? `批次 ${lot.value.code}` : `序列号 ${unit.value?.assetTag}`)
const history = unit.value ? usePrivatePages<Posted>(`/units/tracked/${unit.value.id}/history`) : null
const inventory = computed(() => ({ label: '查看库存', icon: 'i-lucide-package', to: reportPath('/browse/locations', {
  profile: 'operator', lotId: lot.value?.id ?? null, unitId: unit.value?.id ?? null,
  lotDetail: lot.value ? true : null, serialDetail: unit.value ? true : null,
}), external: true }))
const item = computed(() => ({ label: '物品详情', to: `/items/${props.data.itemId}`, icon: 'i-lucide-package', external: true }))
const columns: TableColumn<Posted>[] = [{ id: 'eventId', header: '凭证' }, { id: 'kind', header: '类型' }, { id: 'effectiveAt', header: '生效时间' }]
</script>

<template>
  <Head :title="title" />
  <Shell :session="session" :title="title">
    <DetailHeader :title="title"
      :back="canViewItem ? { ...item, label: '返回物品详情' } : { label: '返回库存', to: '/browse/stock?profile=operator' }"
      :primary="inventory" :actions="canViewItem ? [item] : []" />
    <UCard data-detail-trace>
      <dl v-if="lot" class="details">
        <dt>效期</dt>
        <dd v-if="lot.first">
          <ListDate :value="lot.first" /><template v-if="lot.last && lot.last !== lot.first"> 至 <ListDate :value="lot.last" /></template>
        </dd>
        <dd v-else>日期未知</dd>
        <template v-if="lot.manufacturedOn"><dt>生产日期</dt><dd><ListDate :value="lot.manufacturedOn" /></dd></template>
        <template v-if="lot.sourceNote"><dt>效期说明</dt><dd class="whitespace-pre-wrap">{{ lot.sourceNote }}</dd></template>
      </dl>
      <dl v-if="unit" class="details">
        <dt>保管状态</dt><dd><UBadge color="neutral" variant="soft">{{ custodyStates[unit.state] }}</UBadge></dd>
        <template v-if="unit.manufacturerSerial"><dt>制造商序列号</dt><dd>{{ unit.manufacturerSerial }}</dd></template>
        <template v-if="unit.placeId && unit.codePath">
          <dt>关联库位</dt><dd><ULink :to="`/places/${unit.placeId}`" external class="text-link">{{ unit.codePath }}</ULink></dd>
        </template>
      </dl>
    </UCard>
    <UCard v-if="history" data-detail-trace-history>
      <template #header><h2>保管历史</h2></template>
      <UTable v-if="history.rows.value.length" :data="history.rows.value" :columns="columns" caption="保管历史" :ui="{ caption: 'sr-only' }">
        <template #eventId-cell="{ row }"><ULink :to="`/events/${row.original.eventId}`" external class="text-link">{{ row.original.eventId }}</ULink></template>
        <template #kind-cell="{ row }">{{ kindName(row.original.kind) }}</template>
        <template #effectiveAt-cell="{ row }"><ListDate :value="row.original.effectiveAt" show-time /></template>
      </UTable>
      <DetailPageState title="保管历史" :empty="!history.rows.value.length" :busy="history.busy.value" :failed="history.failed.value"
        :next="history.next.value" @load="history.load" />
    </UCard>
  </Shell>
</template>
