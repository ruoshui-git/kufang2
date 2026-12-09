<script setup lang="ts">
import type { TableColumn } from '@nuxt/ui'
import ListDate from './ListDate.vue'
import DetailPageState from './DetailPageState.vue'
import { decimal, stockColumns, type OperatorRow } from './browse/stockRegistry'
import { detailUnitName } from './detailLabels'
import { usePrivatePages } from '../privatePages'
import { reportPath, type ReportQuery } from '../reportBrowse'

const props = defineProps<{ view: 'locations' | 'movements' | 'loans' | 'lot' | 'serial'; scope: ReportQuery;
  unitLabels: Record<string, string>; baseUnit: string }>()
const quantityClass = { th: 'text-end whitespace-nowrap', td: 'text-end tabular-nums whitespace-nowrap' }
const quantity = (id: string, header: string) => ({ id, header, meta: { class: quantityClass } })
const place = { id: 'placeCodePath', header: '库位' }
const record = { id: 'recordId', header: '单号' }
const date = { id: 'effectiveAt', header: '时间' }
const stock = [quantity('available', '可用'), quantity('loaned', '借出'), quantity('damaged', '损坏')]
const configuration: Record<typeof props.view, { title: string; columns: (TableColumn<OperatorRow> & { id: string })[]; query?: ReportQuery }> = {
  locations: { title: '库存分布', columns: [place, ...stock], query: { sort: 'place' } },
  lot: { title: '库位批次', columns: [{ id: 'lot', header: '批次' }, place, ...stock], query: { lotDetail: true, sort: 'place' } },
  serial: { title: '库位单件', columns: [{ id: 'serial', header: '单件编号' }, place, ...stock], query: { serialDetail: true, sort: 'place' } },
  movements: { title: '相关货物流动', columns: [record, date, { id: 'kind', header: '类型' }, quantity('touched', '流动数量')] },
  loans: { title: '相关借用', columns: [record, date, { id: 'member', header: '借用人' }, { id: 'state', header: '状态' },
    quantity('lent', '借出'), quantity('outstanding', '待结算')], query: { state: 'all' } },
}
const { title, columns, query } = configuration[props.view]
const byPlace = !['movements', 'loans'].includes(props.view)
const path = `/browse/${byPlace ? 'locations' : props.view}`
const browse = reportPath(path, { ...props.scope, ...query })
const { rows, next, busy, failed, load } = usePrivatePages<OperatorRow>(reportPath(path, {
  ...props.scope, ...query, limit: 12,
  columns: [...columns.map(column => column.id), ...(byPlace ? ['placeLabel', 'baseUnit'] : [])],
}))
const reportLink = (row: OperatorRow) => row.links[0]?.href
function cell(row: OperatorRow, key: string) {
  const value = row.cells[key]
  return typeof value === 'string' ? value : '—'
}
function amount(row: OperatorRow, key: string) {
  const value = row.cells[key]
  const label = (code: string) => detailUnitName(code, props.unitLabels)
  if (Array.isArray(value)) return value.flatMap(part => 'quantity' in part ? [`${decimal(part.quantity)} ${label(part.baseUnit)}`] : []).join('、')
  if (typeof value !== 'string') return '—'
  return `${decimal(value)} ${label(props.baseUnit)}`
}
</script>

<template>
  <UCard :data-detail-item-report="view">
    <template #header>
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2>{{ title }}</h2>
        <UButton v-if="!byPlace" :to="browse" external color="neutral" variant="outline" size="sm" class="touch">{{ view === 'loans' ? '查看物品借用' : '查看物品流动' }}</UButton>
      </div>
    </template>
    <UTable v-if="rows.length" :data="rows" :columns="columns" :caption="title" :ui="{ caption: 'sr-only' }">
      <template #placeCodePath-cell="{ row }">
        <ULink :to="stockColumns.place.href?.(row.original)" external class="text-link">{{ stockColumns.place.format?.(row.original, 'table') }}</ULink>
      </template>
      <template #lot-cell="{ row }"><ULink :to="stockColumns.lot.href?.(row.original)" external class="text-link">{{ cell(row.original, 'lot') }}</ULink></template>
      <template #serial-cell="{ row }"><ULink :to="stockColumns.serial.href?.(row.original)" external class="text-link">{{ cell(row.original, 'serial') }}</ULink></template>
      <template #available-cell="{ row }">{{ amount(row.original, 'available') }}</template>
      <template #loaned-cell="{ row }">{{ amount(row.original, 'loaned') }}</template>
      <template #damaged-cell="{ row }">{{ amount(row.original, 'damaged') }}</template>
      <template #recordId-cell="{ row }"><ULink :to="reportLink(row.original)" external class="text-link">{{ cell(row.original, 'recordId') }}</ULink></template>
      <template #effectiveAt-cell="{ row }"><ListDate :value="cell(row.original, 'effectiveAt')" show-time /></template>
      <template #kind-cell="{ row }">{{ cell(row.original, 'kind') }}</template>
      <template #member-cell="{ row }">{{ cell(row.original, 'member') }}</template>
      <template #state-cell="{ row }">{{ cell(row.original, 'state') }}</template>
      <template #touched-cell="{ row }">{{ amount(row.original, 'touched') }}</template>
      <template #lent-cell="{ row }">{{ amount(row.original, 'lent') }}</template>
      <template #outstanding-cell="{ row }">{{ amount(row.original, 'outstanding') }}</template>
    </UTable>
    <DetailPageState :title="title" :empty="!rows.length" :busy="busy" :failed="failed" :next="next" @load="load" />
  </UCard>
</template>
