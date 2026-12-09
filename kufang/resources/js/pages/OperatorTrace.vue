<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed } from 'vue'
import Shell from '../OperatorShell.vue'
import ListDate from '../components/ListDate.vue'
import { kindName } from '../locale'
import { usePrivatePages } from '../privatePages'
import { reportPath } from '../reportBrowse'
import type { LotEvidence, Posted, Session } from '../wire'

type Lot = LotEvidence & { id: string; itemId: string; code: string }
type Unit = { id: string; itemId: string; assetTag: string; manufacturerSerial: string | null;
  state: 'never_stocked' | 'physical' | 'on_loan' | 'terminal'; placeId: string | null; codePath: string | null }
const props = defineProps<{ data: Lot | Unit; session: Session }>()
const lot = computed(() => 'code' in props.data ? props.data : null)
const unit = computed(() => 'assetTag' in props.data ? props.data : null)
const title = computed(() => lot.value ? `批次 ${lot.value.code}` : `序列号 ${unit.value?.assetTag}`)
const states = { never_stocked: '未入库', physical: '在库', on_loan: '借用保管', terminal: '已结束保管' }
const history = unit.value ? usePrivatePages<Posted>(`/units/tracked/${unit.value.id}/history`) : null
</script>

<template>
  <Head :title="title" />
  <Shell :session="session" :title="title">
    <UCard>
      <h1>{{ title }}</h1>
      <dl v-if="lot" class="details mt-3">
        <dt>效期</dt>
        <dd v-if="lot.first">
          <ListDate :value="lot.first" /><template v-if="lot.last && lot.last !== lot.first"> 至 <ListDate :value="lot.last" /></template>
        </dd>
        <dd v-else>日期未知</dd>
        <template v-if="lot.manufacturedOn"><dt>生产日期</dt><dd><ListDate :value="lot.manufacturedOn" /></dd></template>
        <template v-if="lot.sourceNote"><dt>效期说明</dt><dd>{{ lot.sourceNote }}</dd></template>
      </dl>
      <dl v-if="unit" class="details mt-3">
        <dt>保管状态</dt><dd>{{ states[unit.state] }}</dd>
        <template v-if="unit.manufacturerSerial"><dt>制造商序列号</dt><dd>{{ unit.manufacturerSerial }}</dd></template>
        <template v-if="unit.placeId && unit.codePath">
          <dt>关联库位</dt><dd><ULink :to="`/places/${unit.placeId}`" external class="text-primary">{{ unit.codePath }}</ULink></dd>
        </template>
      </dl>
      <div class="flex flex-wrap gap-2 mt-3">
        <UButton :to="`/items/${data.itemId}`" external variant="outline" color="neutral">物品详情</UButton>
        <UButton :to="reportPath('/browse/locations', { profile: 'operator', itemId: data.itemId, lotId: lot?.id ?? null, unitId: unit?.id ?? null, lotDetail: lot ? true : null, serialDetail: unit ? true : null })"
          external variant="outline" color="neutral">查看库存</UButton>
      </div>
    </UCard>
    <UCard v-if="history">
      <template #header><h2>保管历史</h2></template>
      <USkeleton v-if="history.busy.value && !history.rows.value.length" class="h-10 w-full" role="status" aria-label="正在加载保管历史" />
      <ul v-if="history.rows.value.length" class="grid gap-2">
        <li v-for="event in history.rows.value" :key="event.eventId">
          <ULink :to="`/events/${event.eventId}`" external class="text-primary">{{ kindName(event.kind) }} {{ event.eventId }}</ULink>
          <span class="ms-2 text-muted"><ListDate :value="event.effectiveAt" show-time /></span>
        </li>
      </ul>
      <UEmpty v-if="!history.rows.value.length && !history.busy.value && !history.failed.value" icon="i-lucide-clipboard-check" title="暂无可查看的记录" />
      <UAlert v-if="history.failed.value" color="error" variant="soft" title="无法加载保管历史" role="alert" />
      <UButton v-if="history.next.value || history.failed.value" color="neutral" variant="outline" class="mt-2" :loading="history.busy.value" @click="history.load">
        {{ history.failed.value ? '重试' : '加载更多' }}
      </UButton>
    </UCard>
  </Shell>
</template>
