<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3'
import { computed, onMounted, ref } from 'vue'
import FieldInput from './FieldInput.vue'
import PlacePicker from './PlacePicker.vue'
import DestinationDefault from './DestinationDefault.vue'
import ItemForm from './ItemForm.vue'
import OperationAttribution from './OperationAttribution.vue'
import LotDates from './LotDates.vue'
import ScanLookup from './ScanLookup.vue'
import { emptyLotEvidence, lotEvidence, operationAttribution } from '../trace'
import { ApiError, api, handleAccessError } from '../api'
import { unitName } from '../locale'
import { addQuantity, baseQuantity, oneBaseUnit } from '../receiptQuantity'
import type {
  CatalogItem, CatalogOptions, Display, GeneratedLotGroup, ItemOption, LotEvidence, NewDraftLot,
  PlaceOption, PlaceSummary, ReceiptInput, ReceiptItem, ReceiptLine, ScanMatch, Session,
} from '../wire'

const props = defineProps<{
  id: string
  input: ReceiptInput
  session: Session
  display?: Display
  catalogOptions?: CatalogOptions
  remembered?: PlaceSummary | null
  generatedLotGroups?: GeneratedLotGroup[]
  canGenerateLots?: boolean
  itemOptions?: ItemOption[]
  placeOptions?: PlaceOption[]
  unitScales?: Record<string, number>
  busy: boolean
  error?: ApiError
  saveDraft: (input: ReceiptInput, newLots: NewDraftLot[], preference?: string | null) => Promise<boolean>
}>()
const emit = defineEmits<{
  validation: [error: ApiError]
}>()

type Allocation = ReceiptLine['allocations'][number] & {
  label?: string
  generated?: GeneratedLotGroup
  dates?: LotEvidence
}
type Row = {
  key: number
  line: Omit<ReceiptLine, 'allocations'> & { allocations: Allocation[] }
  original?: ReceiptLine
  option?: ItemOption
  item?: ReceiptItem
}

let nextKey = 0
function emptyAllocation(qty = '1'): ReceiptLine['allocations'][number] {
  return { lotId: null, unitId: null, qty }
}
const initialDestination = props.remembered?.id ?? ''
const destination = ref(initialDestination)
const rows = ref<Row[]>(props.input.lines.map((line, lineIndex) => ({
  key: nextKey++,
  line: { ...line,
    allocations: line.allocations.map((allocation, allocationIndex) => ({
      ...allocation,
      generated: props.generatedLotGroups?.find(group => group.lineIndex === lineIndex && group.allocationIndex === allocationIndex),
    })),
  },
  original: line,
})))
const attribution = ref(operationAttribution(props.input))
const originalAttribution = JSON.stringify(attribution.value)
const attributionPlaces = computed(() => {
  const places = rows.value.map(destinationFor)
  return places.every(Boolean) ? [...new Set(places)].sort() : []
})
const initialLines = JSON.stringify(rows.value.map(row => row.line))
const dirty = defineModel<boolean>('dirty', { required: true })
const selectedRow = ref<number>()
const page = usePage()
const itemQ = ref(new URL(page.url, window.location.origin).searchParams.get('itemQ') ?? '')
const searching = ref(false)
const preparing = ref(false)
const lookupError = ref('')
const disabled = computed(() => props.busy || searching.value || preparing.value)
const makingItem = ref(false)
const scanStatus = ref('')
const activeRow = ref<number>()
const staged = ref<{ key: number; undo: () => void }>()
const allocationPicker = ref<string>()
const items = computed(() => props.itemOptions ?? [])
const places = computed(() => props.placeOptions ?? [])

onMounted(() => {
  if (props.itemOptions === undefined || props.placeOptions === undefined) search()
})

function updateDirty() {
  dirty.value = destination.value !== initialDestination || JSON.stringify(rows.value.map(({ line }) => line)) !== initialLines
    || JSON.stringify(attribution.value) !== originalAttribution
}

function destinationFor(row: Row) {
  return row.line.to || destination.value
}

function defaultChanged() {
  const row = rows.value.find(candidate => candidate.key === staged.value?.key)
  if (row && !row.line.to) staged.value = undefined
  updateDirty()
}

function findOption(row: Row) {
  return items.value.find(item => item.id === row.line.itemId) ?? row.option
}

function tracking(row: Row) {
  if (row.item) return row.item.tracking
  if (row.line.allocations.some(allocation => allocation.lotId)) return 'lot'
  if (row.line.allocations.some(allocation => allocation.unitId)) return 'serial'
  return 'none'
}

function search(row?: Row) {
  if (disabled.value) return
  if (row) selectedRow.value = row.key
  lookupError.value = ''
  const params = new URLSearchParams()
  if (itemQ.value !== '') params.set('itemQ', itemQ.value)
  router.get(`/drafts/${props.id}${params.size ? `?${params}` : ''}`, {}, {
    only: ['session', 'itemOptions', 'placeOptions'],
    replace: true,
    preserveState: true,
    preserveScroll: true,
    onStart: () => { searching.value = true },
    onFinish: () => { searching.value = false },
    onHttpException: response => {
      if ([401, 403, 404].includes(response.status)) return
      lookupError.value = '无法搜索物品，请检查搜索内容后重试。'
      return false
    },
    onNetworkError: () => {
      lookupError.value = '网络连接失败，请重试。'
      return false
    },
  })
}

async function getItem(id: string) {
  try {
    return await api<ReceiptItem>(`/items/${id}`)
  } catch (failure) {
    const error = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
    if (!handleAccessError(error)) emit('validation', error)
    return undefined
  }
}

async function chooseItem(row: Row, event: Event) {
  const picker = event.target as HTMLSelectElement
  const option = items.value.find(item => item.id === picker.value)
  if (!option || option.id === row.line.itemId) return

  preparing.value = true
  try {
    const item = await getItem(option.id)
    if (!item) {
      picker.value = row.line.itemId
      return
    }
    selectItem(row, item, option)
  } finally {
    preparing.value = false
  }
}

function selectItem(row: Row, item: ReceiptItem, option?: ItemOption) {
  if (staged.value?.key === row.key) staged.value = undefined
  row.option = option ?? { ...item, entryUnits: [item.baseUnit, ...item.conversions.map(unit => unit.entryUnit)] }
  row.item = item
  row.line.itemId = item.id
  row.line.entryUnit = item.baseUnit
  row.line.allocations = [emptyAllocation(item.tracking === 'lot' ? row.line.qty : '1')]
  updateDirty()
}

function addRow() {
  const row: Row = {
    key: nextKey++,
    line: { itemId: '', entryUnit: '', to: '', qty: '1', allocations: [emptyAllocation()] },
  }
  rows.value.push(row)
  selectedRow.value = row.key
  activeRow.value = row.key
  updateDirty()
  return rows.value[rows.value.length - 1]!
}

function targetRow() {
  return rows.value.find(row => row.key === activeRow.value) ?? rows.value[0]
}

function created(item: CatalogItem) {
  const row = targetRow()
  if (!row) return
  selectItem(row, item)
  makingItem.value = false
  itemQ.value = item.code
  search(row)
}

function placePicked(row: Row, value: string) {
  if (staged.value?.key === row.key) staged.value = undefined
  row.line.to = value
  updateDirty()
}

function changed(row: Row) {
  if (staged.value?.key === row.key) staged.value = undefined
  updateDirty()
}

function undoAddedRow(row: Row) {
  rows.value = rows.value.filter(candidate => candidate.key !== row.key)
  if (!rows.value.length) addRow()
}

function unassignedLot(row: Row) {
  return row.line.allocations.find(allocation => !allocation.lotId && !allocation.unitId && !allocation.dates)
}

function itemScanTarget(active: Row, item: ReceiptItem) {
  const to = destinationFor(active)
  for (const row of [active, ...rows.value]) {
    if (row.line.itemId !== item.id || destinationFor(row) !== to) continue
    const unit = row.line.entryUnit
    const scale = props.unitScales?.[unit]
    if (unit === item.baseUnit) return { row, factor: '1', increment: '1', scale: scale ?? 6 }
    const factor = item.conversions.find(conversion => conversion.entryUnit === unit)?.factor
    if (!factor || scale === undefined) continue
    const increment = oneBaseUnit(factor, scale)
    if (increment) return { row, factor, increment, scale }
  }
}

function stageItem(row: Row, item: ReceiptItem) {
  if (item.tracking === 'serial') {
    scanStatus.value = '请扫描物品的单件编码。'
    return
  }
  const target = itemScanTarget(row, item)
  const pendingLot = target && item.tracking === 'lot' ? unassignedLot(target.row) : undefined
  const addsRow = !target && Boolean(row.line.itemId)
  const addsAllocation = addsRow || (target && item.tracking === 'lot' && !pendingLot)
  if ((addsRow && rows.value.length >= 1000)
    || (addsAllocation && rows.value.reduce((total, candidate) => total + candidate.line.allocations.length, 0) >= 5000)) {
    scanStatus.value = '入库明细已满。'
    return
  }
  if (target) {
    const { row: existing, factor, increment, scale } = target
    const previous = existing.line.qty
    const previousAllocations = existing.line.allocations
    const baseScale = props.unitScales?.[item.baseUnit] ?? 6
    const quantity = addQuantity(previous, increment, scale)
    const pendingQuantity = pendingLot ? addQuantity(pendingLot.qty, '1', baseScale) : '1'
    if (!quantity || !pendingQuantity || baseQuantity(quantity, factor, baseScale) === null) {
      scanStatus.value = '无法增加数量，请检查数量和录入单位。'
      return
    }
    existing.item = item
    existing.line.qty = quantity
    if (item.tracking === 'lot') {
      existing.line.allocations = pendingLot
        ? previousAllocations.map(allocation => allocation === pendingLot ? { ...allocation, qty: pendingQuantity } : allocation)
        : [...previousAllocations, emptyAllocation()]
    }
    staged.value = { key: existing.key, undo: () => {
      existing.line.qty = previous
      existing.line.allocations = previousAllocations
    } }
    return
  }

  const added = addsRow ? addRow() : row
  const previous = { ...added.line }
  const { item: previousItem, option: previousOption } = added
  added.line.to = row.line.to
  added.line.qty = '1'
  selectItem(added, item)
  staged.value = { key: added.key, undo: () => {
    if (added !== row) undoAddedRow(added)
    else Object.assign(added, { line: previous, item: previousItem, option: previousOption })
  } }
}

async function scanned(match: ScanMatch) {
  if (disabled.value) return
  const row = targetRow()
  if (!row) return
  scanStatus.value = ''
  if (match.type === 'place') {
    if (places.value.some(place => place.id === match.id && place.selectable)) placePicked(row, match.id)
    else scanStatus.value = '此库位不可用于入库。'
    return
  }
  if (match.type === 'lot') {
    const allocation = unassignedLot(row)
    if (allocation && tracking(row) === 'lot' && row.line.itemId === match.itemId) pickAllocation(row, allocation, match)
    else scanStatus.value = '请先选择对应物品并添加一条批次分配。'
    return
  }
  if (match.type === 'unit' && (rows.value.length >= 1000 || rows.value.some(candidate => candidate.line.allocations.some(allocation => allocation.unitId === match.id)))) {
    scanStatus.value = '此单件已在明细中，或明细已满。'
    return
  }
  const itemId = match.type === 'item' ? match.id : match.itemId
  if (!itemId) return
  preparing.value = true
  try {
    const item = await getItem(itemId)
    if (!item || item.retired || (match.type === 'unit' && item.tracking !== 'serial')) {
      scanStatus.value = '此物品不可用于入库。'
      return
    }
    if (match.type === 'item') {
      stageItem(row, item)
      if (!scanStatus.value) scanStatus.value = '已暂存一件。请保存草稿。'
      updateDirty()
      return
    }
    const to = destinationFor(row)
    if (!places.value.some(place => place.id === to && place.selectable)) {
      scanStatus.value = '请先选择可用的入库库位。'
      return
    }
    const unit = await api<{ state: string }>(`/units/tracked/${match.id}`)
    if (unit.state !== 'never_stocked') {
      scanStatus.value = '此单件已有库存履历，无法再次入库。'
      return
    }
    const added = addRow()
    selectItem(added, item)
    added.line.to = row.line.to
    added.line.allocations = [{ ...emptyAllocation(), unitId: match.id, label: match.code }]
    staged.value = { key: added.key, undo: () => undoAddedRow(added) }
    scanStatus.value = '已暂存一件。请保存草稿。'
    updateDirty()
  } catch (failure) {
    if (failure instanceof ApiError && failure.status === 401 && handleAccessError(failure)) return
    scanStatus.value = '无法暂存，请重新扫描。'
  } finally {
    preparing.value = false
  }
}

function undo() {
  const token = staged.value
  if (!token || disabled.value) return
  staged.value = undefined
  token.undo()
  scanStatus.value = '已撤销暂存。'
  updateDirty()
}

function pickAllocation(row: Row, allocation: Allocation, match: ScanMatch) {
  const type = tracking(row) === 'lot' ? 'lot' : 'unit'
  if (match.type !== type || row.line.itemId !== match.itemId
    || (type === 'unit' && rows.value.some(candidate => candidate.line.allocations.some(other => other !== allocation && other.unitId === match.id)))) {
    scanStatus.value = '此批次或单件与当前分配不符，或已选用。'
    return
  }
  const existing = type === 'lot'
    ? row.line.allocations.find(other => other !== allocation && !other.dates && other.lotId === match.id)
    : undefined
  if (existing) {
    const qty = addQuantity(existing.qty, allocation.qty)
    if (!qty) {
      scanStatus.value = '无法合并批次，请检查分配数量。'
      return
    }
    existing.qty = qty
    row.line.allocations = row.line.allocations.filter(other => other !== allocation)
  } else {
    if (type === 'lot') allocation.lotId = match.id
    else allocation.unitId = match.id
    allocation.label = match.code
    allocation.generated = undefined
    allocation.dates = undefined
  }
  allocationPicker.value = undefined
  scanStatus.value = ''
  changed(row)
}

async function setNewDates(row: Row, allocation: Allocation) {
  if (allocation.dates) {
    allocation.dates = undefined
    changed(row)
    return
  }
  if (allocation.generated) {
    preparing.value = true
    try {
      const dates = await api<LotEvidence>(`/lots/${allocation.generated.lotId}`)
      allocation.dates = lotEvidence(dates)
    } catch (failure) {
      const problem = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
      if (problem.status === 404) allocation.dates = emptyLotEvidence()
      else if (!handleAccessError(problem)) emit('validation', problem)
    } finally {
      preparing.value = false
    }
  } else {
    allocation.dates = emptyLotEvidence()
  }
  changed(row)
}

function allocationName(allocation: Allocation) {
  if (allocation.dates) return '保存时生成批次'
  if (allocation.lotId) return allocation.label ?? props.display?.lots[allocation.lotId] ?? '已选择批次'
  if (allocation.unitId) return allocation.label ?? props.display?.units[allocation.unitId] ?? '已选择单件'
  return '尚未选择'
}

function invalid(index: number, field: string) {
  return props.error?.field === `/input/lines/${index}/${field}`
}

async function save() {
  if (!dirty.value || disabled.value) return
  preparing.value = true
  try {
    const lines: ReceiptLine[] = []
    const newLots: NewDraftLot[] = []
    for (const [index, row] of rows.value.entries()) {
      const { line: edited, original } = row
      const to = destinationFor(row)
      if (!to) {
        emit('validation', new ApiError(422, 'INVALID_FIELD', `/input/lines/${index}/to`))
        return
      }
      const allocations: ReceiptLine['allocations'] = []
      for (const [allocationIndex, allocation] of edited.allocations.entries()) {
        const { lotId, unitId, qty, damageFrom, dates, generated } = allocation
        const wireAllocation = { lotId, unitId, qty, ...(damageFrom === undefined ? {} : { damageFrom }) }
        const shifted = generated && (generated.lineIndex !== index || generated.allocationIndex !== allocationIndex)
        let evidence = dates
        if (!evidence && shifted) {
          try {
            evidence = lotEvidence(await api<LotEvidence>(`/lots/${generated.lotId}`))
          } catch (failure) {
            const problem = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
            if (!handleAccessError(problem)) emit('validation', problem)
            return
          }
        }
        if (evidence) {
          newLots.push({ lineIndex: index, allocationIndex, ...evidence })
          allocations.push({ ...wireAllocation, lotId: null })
        } else {
          if (tracking(row) !== 'none' && !wireAllocation.lotId && !wireAllocation.unitId) {
            emit('validation', new ApiError(422, 'ALLOCATION_MISMATCH', `/input/lines/${index}/allocations/${allocationIndex}`))
            return
          }
          allocations.push(wireAllocation)
        }
      }
      const line = { ...edited, to, allocations }
      const changedQuantity = !original || line.qty !== original.qty || line.entryUnit !== original.entryUnit
        || line.itemId !== original.itemId
      if (tracking(row) !== 'none' || !changedQuantity || !line.itemId || !line.entryUnit) {
        lines.push(line)
        continue
      }

      const path = `/input/lines/${index}`
      if (!/^-?(?:0|[1-9]\d*)(?:\.\d+)?$/.test(line.qty)) {
        emit('validation', new ApiError(422, 'INVALID_FIELD', `${path}/qty`))
        return
      }

      let factor = '1'
      if (line.entryUnit !== findOption(row)?.baseUnit) {
        row.item ??= await getItem(line.itemId)
        if (!row.item) return
        if (line.entryUnit !== row.item.baseUnit) {
          const conversion = row.item.conversions.find(unit => unit.entryUnit === line.entryUnit)
          if (!conversion) {
            emit('validation', new ApiError(422, 'UNREPRESENTABLE_QTY', `${path}/entryUnit`))
            return
          }
          factor = conversion.factor
        }
      }
      const qty = baseQuantity(line.qty, factor)
      if (qty === null) {
        emit('validation', new ApiError(422, 'UNREPRESENTABLE_QTY', `${path}/qty`))
        return
      }
      lines.push({ ...line, allocations: [emptyAllocation(qty)] })
    }
    const preference = destination.value === initialDestination ? undefined : destination.value || null
    if (await props.saveDraft({ ...props.input, ...attribution.value, lines }, newLots, preference)) staged.value = undefined
  } finally {
    preparing.value = false
  }
}
</script>

<template>
  <div class="stack">
  <h2>入库明细</h2>
  <details class="panel stack">
    <summary class="touch cursor-pointer py-3 font-semibold">扫描入库明细</summary>
    <ScanLookup :disabled="disabled" @pick="scanned" />
    <p v-if="scanStatus" class="muted" role="status">{{ scanStatus }}</p>
    <UButton v-if="staged" class="touch" type="button" color="neutral" variant="outline" :disabled="disabled" @click="undo">撤销暂存</UButton>
  </details>
  <div v-if="catalogOptions" class="stack">
    <UButton class="touch w-fit" type="button" color="neutral" variant="outline" :disabled="disabled" :aria-expanded="makingItem"
      @click="makingItem = !makingItem">{{ makingItem ? '关闭新建物品' : '在入库草稿中创建物品' }}</UButton>
    <ItemForm v-if="makingItem" :session="session" :options="catalogOptions" @saved="created" />
  </div>
  <form class="stack" aria-label="编辑入库草稿" @submit.prevent="save">
    <DestinationDefault v-model="destination" :places="places" :disabled="disabled" @update:model-value="defaultChanged" />
    <fieldset v-for="(row, index) in rows" :key="row.key" class="panel stack" :disabled="disabled" @focusin="activeRow = row.key">
      <legend>第 {{ index + 1 }} 项</legend>

      <div class="field">
        <span class="font-semibold">物品</span>
        <UButton type="button" color="neutral" variant="outline" class="touch w-full justify-start break-anywhere"
          :aria-expanded="selectedRow === row.key" :aria-controls="`item-lookup-${row.key}`"
          @click="activeRow = row.key; selectedRow = selectedRow === row.key ? undefined : row.key">
          {{ findOption(row)?.name || display?.items[row.line.itemId]?.name || '选择物品' }}
        </UButton>
        <div v-show="selectedRow === row.key" :id="`item-lookup-${row.key}`" class="stack">
          <FieldInput :id="`item-query-${row.key}`" v-model="itemQ" type="search" label="按名称或编码搜索物品"
            :disabled="disabled" @keydown.enter.prevent="search(row)" />
          <div class="actions">
            <UButton class="touch" type="button" :disabled="disabled" @click="search(row)">搜索物品</UButton>
          </div>
          <p v-if="lookupError" class="error" role="alert">{{ lookupError }}</p>
          <p v-else class="muted" role="status">
            {{ searching ? '正在搜索…' : items.length ? `找到 ${items.length} 个可选物品` : '没有符合条件的物品。' }}
          </p>
          <label :for="`item-${row.key}`">搜索结果</label>
          <select :id="`item-${row.key}`" class="touch" :value="row.line.itemId"
            :aria-invalid="invalid(index, 'itemId') || undefined"
            :aria-describedby="invalid(index, 'itemId') ? 'draft-error' : undefined" @change="chooseItem(row, $event)">
            <option v-if="!row.line.itemId" value="" disabled>选择物品</option>
            <option v-else-if="!items.some(item => item.id === row.line.itemId)" :value="row.line.itemId">
              {{ row.option?.name ?? display?.items[row.line.itemId]?.name ?? '已选物品' }}
            </option>
            <option v-for="item in items" :key="item.id" :value="item.id">{{ item.name }} · {{ item.code }}</option>
          </select>
        </div>
      </div>

      <PlacePicker :model-value="destinationFor(row)" :field-name="`place-${row.key}`" :places="places"
        :fallback="display?.places[destinationFor(row)]?.label"
        :disabled="disabled" :invalid="invalid(index, 'to')" @update:model-value="placePicked(row, $event)" />
      <UButton v-if="destination && row.line.to" class="touch w-fit" type="button" color="neutral" variant="outline"
        @click="placePicked(row, '')">此项使用默认库位</UButton>

      <div class="fields">
        <div class="field">
          <label :for="`entry-unit-${row.key}`">录入单位</label>
          <select :id="`entry-unit-${row.key}`" v-model="row.line.entryUnit" class="touch" required
            :aria-invalid="invalid(index, 'entryUnit') || undefined"
            :aria-describedby="invalid(index, 'entryUnit') ? 'draft-error' : undefined" @change="changed(row)">
            <option v-if="!row.line.entryUnit" value="" disabled>请先选择物品</option>
            <option v-for="unit in new Set([row.line.entryUnit, ...(findOption(row)?.entryUnits ?? [])].filter(Boolean))"
              :key="unit" :value="unit">{{ unitName(unit) }}</option>
          </select>
        </div>
        <FieldInput :id="`qty-${row.key}`" v-model="row.line.qty" label="数量" inputmode="decimal" required
          :invalid="invalid(index, 'qty')" :aria-describedby="invalid(index, 'qty') ? 'draft-error' : undefined"
          @update:model-value="changed(row)" />
      </div>

      <div v-if="tracking(row) !== 'none'" class="stack">
        <h3>{{ tracking(row) === 'lot' ? '按批次分配' : '按单件分配' }}</h3>
        <div v-for="(allocation, number) in row.line.allocations" :key="number" class="panel stack">
          <p class="break-anywhere">{{ allocationName(allocation) }}<span v-if="allocation.generated && !allocation.dates"> · 草稿生成</span></p>
          <div class="actions">
            <UButton class="touch" type="button" color="neutral" variant="outline"
              @click="allocationPicker = allocationPicker === `${row.key}:${number}` ? undefined : `${row.key}:${number}`">
              {{ tracking(row) === 'lot' ? '查找已有批次' : '查找单件' }}
            </UButton>
            <UButton v-if="canGenerateLots && tracking(row) === 'lot'" class="touch" type="button" color="neutral" variant="outline"
              @click="setNewDates(row, allocation)">{{ allocation.dates ? '取消生成' : allocation.generated ? '改变此项批次日期' : '生成批次' }}</UButton>
          </div>
          <ScanLookup v-if="allocationPicker === `${row.key}:${number}`" browse :item-id="row.line.itemId"
            :types="[tracking(row) === 'lot' ? 'lot' : 'unit']" :disabled="disabled" @pick="pickAllocation(row, allocation, $event)" />
          <LotDates v-if="allocation.dates" v-model="allocation.dates" @input="changed(row)" @change="changed(row)" />
          <FieldInput v-if="tracking(row) === 'lot'" :id="`allocation-qty-${row.key}-${number}`"
            v-model="allocation.qty" label="分配数量（基本单位）" inputmode="decimal" required
            :invalid="invalid(index, `allocations/${number}/qty`)" @update:model-value="changed(row)" />
          <UButton v-if="row.line.allocations.length > 1" class="touch self-end w-fit" type="button" color="neutral" variant="outline"
            @click="row.line.allocations.splice(number, 1); changed(row)">移除此分配</UButton>
        </div>
        <UButton class="touch w-fit" type="button" color="neutral" variant="outline"
          @click="row.line.allocations.push(emptyAllocation()); changed(row)">添加分配</UButton>
      </div>

      <UButton v-if="rows.length > 1" class="touch w-fit" type="button" color="neutral" variant="outline"
        @click="rows.splice(index, 1); changed(row)">移除此项</UButton>
    </fieldset>

    <OperationAttribution v-model="attribution" operation="receipt" :place-ids="attributionPlaces"
      :disabled="disabled" @update:model-value="updateDirty" />
    <div class="actions">
      <UButton class="touch" type="button" color="neutral" variant="outline" :disabled="disabled || rows.length >= 1000"
        @click="addRow">添加物品</UButton>
      <UButton class="touch" type="submit" :disabled="disabled || !dirty">
        {{ busy ? '正在保存…' : '保存草稿' }}
      </UButton>
    </div>
  </form>
  </div>
</template>
