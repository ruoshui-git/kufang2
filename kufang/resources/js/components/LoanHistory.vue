<script setup lang="ts">
import type { TableColumn } from '@nuxt/ui'
import { numericColumn } from './tableColumns'
import { detailUnitName } from './detailLabels'
import { usePrivatePages } from '../privatePages'
import { documentTitle } from '../documentLabels'
import ListDate from './ListDate.vue'

type LoanHistoryRow = {
  eventId: string; effectiveAt: string; lineNo: number; allocationNo: number; kind: string;
  baseUnit: string; quantity: string; href: string; trackedUnitId: string | null;
}
const props = defineProps<{ checkoutId: string; unitLabels: Record<string, string>; trackedLabels?: Record<string, string> }>()
const { rows, next, busy, failed, load } = usePrivatePages<LoanHistoryRow>(`/operator/loans/${props.checkoutId}/history`)
const labels: Record<string, string> = {
  returned: '已归还', damaged: '损坏归还', lost: '遗失', recovered_by_staff: '库房找回',
  recovered_by_borrower: '借用人找回', reverse: '冲销', correction: '更正',
}
const documentKinds: Record<string, string> = {
  returned: 'settle', damaged: 'settle', lost: 'settle', recovered_by_borrower: 'settle',
  recovered_by_staff: 'custody_recovery', reverse: 'reverse', correction: 'correction',
}
const columns: TableColumn<LoanHistoryRow>[] = [
  { id: 'eventId', header: '单据' },
  { id: 'kind', header: '处理结果' },
  { id: 'trackedUnit', header: '单件编号' },
  { id: 'effectiveAt', header: '生效时间' },
  numericColumn('quantity', '数量'),
]
</script>

<template>
  <UCard data-detail-loan-history>
    <template #header><h2>结算与找回记录</h2></template>
    <USkeleton v-if="busy && !rows.length" class="h-10 w-full" role="status" aria-label="正在加载结算记录" />
    <UTable v-if="rows.length" :data="rows" :columns="columns" caption="结算与找回记录" :ui="{ caption: 'sr-only' }">
      <template #eventId-cell="{ row }">
        <ULink :to="row.original.href" external class="text-link">
          {{ documentTitle(documentKinds[row.original.kind] ?? '') }} {{ row.original.eventId }}
        </ULink>
      </template>
      <template #kind-cell="{ row }">{{ labels[row.original.kind] ?? '库存操作' }}</template>
      <template #trackedUnit-cell="{ row }">
        <ULink v-if="row.original.trackedUnitId && trackedLabels?.[row.original.trackedUnitId]" :to="`/units/tracked/${row.original.trackedUnitId}`" external class="text-link">{{ trackedLabels[row.original.trackedUnitId] }}</ULink>
        <span v-else>—</span>
      </template>
      <template #effectiveAt-cell="{ row }"><ListDate :value="row.original.effectiveAt" show-time /></template>
      <template #quantity-cell="{ row }">{{ row.original.quantity }} {{ detailUnitName(row.original.baseUnit, unitLabels) }}</template>
    </UTable>
    <UEmpty v-if="!rows.length && !busy && !failed" icon="i-lucide-clipboard-check" title="暂无可查看的结算记录" data-detail-loan-history-empty />
    <UAlert v-if="failed" color="error" variant="soft" title="无法加载结算记录" role="alert" />
    <UButton v-if="next || failed" color="neutral" variant="outline" class="touch mt-2" :loading="busy" @click="load">
      {{ failed ? '重试' : '加载更多' }}
    </UButton>
  </UCard>
</template>
