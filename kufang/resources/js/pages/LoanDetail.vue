<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import type { TableColumn } from '@nuxt/ui'
import { computed } from 'vue'
import Shell from '../OperatorShell.vue'
import DetailHeader from '../components/DetailHeader.vue'
import ListDate from '../components/ListDate.vue'
import LoanHistory from '../components/LoanHistory.vue'
import { placeName } from '../admin'
import { detailUnitName } from '../components/detailLabels'
import type { LoanContext } from '../loanCount'
import type { Display, Loan, Session } from '../wire'

const props = defineProps<{ data: Loan; session: Session; display?: Display; loanContext: LoanContext;
  canSettle: boolean; unitLabels: Record<string, string>; visibleItems: string[]; visibleLots: string[] }>()
const title = computed(() => `借出记录 ${props.data.checkoutId}`)
const checkout = computed(() => ({ label: '查看借出凭证', to: `/events/${props.data.checkoutId}`, icon: 'i-lucide-file-text', external: true }))
const primary = computed(() => props.canSettle
  ? { label: '结算此借用', to: `/loans/${props.data.checkoutId}/settle`, icon: 'i-lucide-clipboard-check' }
  : checkout.value)
const outstanding = computed(() => props.data.allocations.filter(row => row.remaining !== '0'))
const settled = computed(() => props.data.allocations.filter(row => row.remaining === '0'))
const sections = computed(() => [
  { id: 'outstanding', title: '待结算物品', rows: outstanding.value, showRemaining: true },
  { id: 'settled', title: '已结算物品', rows: settled.value, showRemaining: false },
])
const quantityClass = { th: 'text-end whitespace-nowrap', td: 'text-end tabular-nums whitespace-nowrap' }
const columns: TableColumn<Loan['allocations'][number]>[] = [
  { id: 'item', header: '物品', meta: { class: { td: 'whitespace-normal min-w-28' } } },
  { id: 'origin', header: '原库位' },
  { id: 'trace', header: '批次 / 单件' },
  { id: 'lent', header: '借出', meta: { class: quantityClass } },
]
const outstandingColumns: typeof columns = [...columns, { id: 'remaining', header: '待结算', meta: { class: quantityClass } }]
function unit(itemId: string) {
  const code = props.display?.items[itemId]?.baseUnit ?? ''
  return detailUnitName(code, props.unitLabels)
}
</script>

<template>
  <Head title="借出明细" />
  <Shell :session="session" :title="title">
    <DetailHeader :title="title" :back="{ label: '返回借用记录', to: '/browse/loans?profile=operator' }"
      :primary="primary" :actions="canSettle ? [checkout] : []" />
    <UCard>
      <dl class="grid gap-4 grid-cols-2 lg:grid-cols-5">
        <div><dt class="text-muted">借用人</dt><dd class="break-anywhere font-medium">{{ loanContext.memberName }}</dd></div>
        <div><dt class="text-muted">活动</dt><dd class="break-anywhere">{{ loanContext.activity?.label ?? '—' }}</dd></div>
        <div><dt class="text-muted">借出时间</dt><dd><ListDate :value="loanContext.effectiveAt" show-time /></dd></div>
        <div><dt class="text-muted">应还日期</dt><dd><ListDate v-if="data.dueOn" :value="data.dueOn" /><span v-else>未指定</span></dd></div>
        <div><dt class="text-muted">结算状态</dt><dd><UBadge :color="outstanding.length ? 'warning' : 'success'" variant="soft">
          {{ outstanding.length ? '待结算' : '已结算' }}
        </UBadge></dd></div>
      </dl>
    </UCard>
    <UCard v-for="section in sections.filter(group => group.rows.length)" :key="section.id" :data-detail-loan-allocations="section.id">
      <template #header><h2>{{ section.title }}</h2></template>
      <UTable :data="section.rows" :columns="section.showRemaining ? outstandingColumns : columns" :caption="section.title" :ui="{ caption: 'sr-only' }">
        <template #item-cell="{ row }">
          <ULink v-if="visibleItems.includes(row.original.itemId)" :to="`/items/${row.original.itemId}`" external class="text-link">{{ display?.items[row.original.itemId]?.name }}</ULink>
          <span v-else>{{ display?.items[row.original.itemId]?.name ?? '物品' }}</span>
        </template>
        <template #origin-cell="{ row }">
          <ULink v-if="display?.places[row.original.origin]" :to="`/places/${row.original.origin}`" external class="text-link">{{ placeName(display.places[row.original.origin]) }}</ULink>
          <span v-else>—</span>
        </template>
        <template #trace-cell="{ row }">
          <ULink v-if="row.original.lotId && visibleLots.includes(row.original.lotId)" :to="`/lots/${row.original.lotId}`" external class="text-link">{{ display?.lots[row.original.lotId] }}</ULink>
          <span v-else-if="row.original.lotId && display?.lots[row.original.lotId]">{{ display.lots[row.original.lotId] }}</span>
          <ULink v-else-if="row.original.unitId && display?.units[row.original.unitId]" :to="`/units/tracked/${row.original.unitId}`" external class="text-link">{{ display.units[row.original.unitId] }}</ULink>
          <span v-else>—</span>
        </template>
        <template #lent-cell="{ row }">{{ row.original.lent }} {{ unit(row.original.itemId) }}</template>
        <template #remaining-cell="{ row }">{{ row.original.remaining }} {{ unit(row.original.itemId) }}</template>
      </UTable>
    </UCard>
    <LoanHistory :checkout-id="data.checkoutId" :unit-labels="unitLabels" :tracked-labels="display?.units" />
  </Shell>
</template>
