<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3'
import { computed, onMounted, ref } from 'vue'
import FieldInput from './FieldInput.vue'
import PlacePicker from './PlacePicker.vue'
import DestinationDefault from './DestinationDefault.vue'
import ItemForm from './ItemForm.vue'
import OperationAttribution from './OperationAttribution.vue'
import LotDates from './LotDates.vue'
import ScanLookup, { type ScanSession } from './ScanLookup.vue'
import { emptyLotEvidence, lotEvidence, operationAttribution } from '../trace'
import { ApiError, api, handleAccessError } from '../api'
import { unitName } from '../locale'
import { addQuantity, baseQuantity } from '../receiptQuantity'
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
  busy: boolean
  pendingScans: number
  error?: ApiError
  startScan: () => () => void
  saveDraft: (input: ReceiptInput, newLots: NewDraftLot[], preference?: string | null) => Promise<boolean>
}>()
const emit = defineEmits<{
  validation: [error: ApiError]
}>()

type Allocation = ReceiptLine['allocations'][number] & {
  key: number
  label?: string
  generated?: GeneratedLotGroup
  dates?: LotEvidence
}
type Row = {
  key: number
  revision: number
  line: Omit<ReceiptLine, 'allocations'> & { allocations: Allocation[] }
  original?: ReceiptLine
  option?: ItemOption
  item?: ReceiptItem
}

let nextKey = 0
let nextAllocationKey = 0
function emptyAllocation(qty = '1'): ReceiptLine['allocations'][number] {
  return { lotId: null, unitId: null, qty }
}
function newAllocation(qty = '1'): Allocation {
  return { ...emptyAllocation(qty), key: nextAllocationKey++ }
}
const initialDestination = props.remembered?.id ?? ''
const destination = ref(initialDestination)
let defaultRevision = 0
const rows = ref<Row[]>(props.input.lines.map((line, lineIndex) => ({
  key: nextKey++,
  revision: 0,
  line: { ...line,
    allocations: line.allocations.map((allocation, allocationIndex) => ({
      ...allocation,
      key: nextAllocationKey++,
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
function editableLines() {
  return JSON.stringify(rows.value.map(row => row.line), (name, value: unknown) => name === 'key' ? undefined : value)
}
const initialLines = editableLines()
const dirty = defineModel<boolean>('dirty', { required: true })
const selectedRow = ref<number>()
const page = usePage()
const itemQ = ref(new URL(page.url, window.location.origin).searchParams.get('itemQ') ?? '')
const searching = ref(false)
const preparing = ref(false)
const lookupError = ref('')
const disabled = computed(() => props.busy || searching.value || preparing.value)
const makingItemFor = ref<number>()
const scanStatus = ref('')
const activeRow = ref<number | undefined>(rows.value[0]?.key)
const staged = ref<{ rowKey: number; sourceKey: number }>()
const allocationPicker = ref<number>()
const items = computed(() => props.itemOptions ?? [])
const places = computed(() => props.placeOptions ?? [])

onMounted(() => {
  if (props.itemOptions === undefined || props.placeOptions === undefined) search()
})

function updateDirty() {
  dirty.value = destination.value !== initialDestination || editableLines() !== initialLines
    || JSON.stringify(attribution.value) !== originalAttribution
}

function destinationFor(row: Row) {
  return row.line.to || destination.value
}

function defaultChanged() {
  defaultRevision++
  const row = rows.value.find(candidate => candidate.key === staged.value?.rowKey)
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

async function getItem(id: string, signal?: AbortSignal) {
  try {
    return await api<ReceiptItem>(`/items/${id}`, { signal })
  } catch (failure) {
    if (signal?.aborted) return undefined
    const error = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
    if (!handleAccessError(error)) emit('validation', error)
    return undefined
  }
}

async function chooseItem(row: Row, event: Event) {
  const picker = event.target as HTMLSelectElement
  const option = items.value.find(item => item.id === picker.value)
  if (!option || option.id === row.line.itemId) return

  const { valid } = bindTarget(row)
  const finish = props.startScan()
  preparing.value = true
  try {
    const item = await getItem(option.id)
    if (!valid()) return
    if (!item) {
      picker.value = row.line.itemId
      return
    }
    selectItem(row, item, option)
  } finally {
    preparing.value = false
    finish()
  }
}

function selectItem(row: Row, item: ReceiptItem, option?: ItemOption) {
  row.option = option ?? { ...item, entryUnits: [item.baseUnit, ...item.conversions.map(unit => unit.entryUnit)] }
  row.item = item
  row.line.itemId = item.id
  row.line.entryUnit = item.baseUnit
  row.line.allocations = [newAllocation(item.tracking === 'lot' ? row.line.qty : '1')]
  changed(row)
}

function addRow() {
  const row: Row = {
    key: nextKey++,
    revision: 0,
    line: { itemId: '', entryUnit: '', to: '', qty: '1', allocations: [newAllocation()] },
  }
  rows.value.push(row)
  selectedRow.value = row.key
  activeRow.value = row.key
  updateDirty()
  return rows.value[rows.value.length - 1]!
}

function toggleItemForm() {
  makingItemFor.value = makingItemFor.value === undefined ? activeRow.value ?? rows.value[0]?.key : undefined
}

function created(item: CatalogItem) {
  const row = rows.value.find(candidate => candidate.key === makingItemFor.value)
  makingItemFor.value = undefined
  if (!row) return
  selectItem(row, item)
  itemQ.value = item.code
  search(row)
}

function placePicked(row: Row, value: string) {
  if (row.line.to === value) return
  row.line.to = value
  changed(row)
}

function changed(row: Row) {
  row.revision++
  if (staged.value?.rowKey === row.key) staged.value = undefined
  updateDirty()
}

function removeRow(row: Row) {
  rows.value = rows.value.filter(candidate => candidate.key !== row.key)
  if (activeRow.value === row.key) activeRow.value = undefined
  changed(row)
}

function bindTarget(row: Row, allocation?: Allocation) {
  // An empty override means this row follows the common default.
  const key = row.key
  const revision = row.revision
  const allocationKey = allocation?.key
  const override = row.line.to
  const place = destinationFor(row)
  const defaultVersion = defaultRevision
  scanStatus.value = ''

  function valid() {
    if (!rows.value.some(candidate => candidate.key === key) || row.line.to !== override || destinationFor(row) !== place
      || (!override && defaultVersion !== defaultRevision)) {
      scanStatus.value = '扫描时的明细已移除或库位已变更，请重新扫描。'
      return false
    }
    if (row.revision !== revision || (allocationKey !== undefined && !row.line.allocations.some(candidate => candidate.key === allocationKey))) {
      scanStatus.value = '扫描时的明细或分配已变更，请重新查找。'
      return false
    }
    return true
  }

  return { valid, place }
}

function beginAllocationLookup(row: Row, allocation: Allocation): ScanSession | undefined {
  if (disabled.value) return
  const { valid } = bindTarget(row, allocation)
  return {
    valid,
    apply: match => pickAllocation(row, allocation, match),
    finish: props.startScan(),
  }
}

function beginScan(): ScanSession | undefined {
  if (disabled.value) return
  const row = rows.value.find(candidate => candidate.key === activeRow.value)
  if (!row) {
    scanStatus.value = '请先选择要扫描的明细。'
    return
  }
  const blankLot = tracking(row) === 'lot'
    ? row.line.allocations.find(candidate => !candidate.lotId && !candidate.unitId && !candidate.dates)
    : undefined
  const { valid, place } = bindTarget(row, blankLot)
  return {
    valid,
    apply: (match, signal) => scanned(row, blankLot, match, place, valid, signal),
    finish: props.startScan(),
  }
}

async function scanned(row: Row, allocation: Allocation | undefined, match: ScanMatch, place: string, valid: () => boolean, signal: AbortSignal) {
  if (match.type === 'place') {
    if (places.value.some(place => place.id === match.id && place.selectable)) placePicked(row, match.id)
    else scanStatus.value = '此库位不可用于入库。'
    return
  }
  if (match.type === 'lot') {
    if (tracking(row) !== 'lot' || row.line.itemId !== match.itemId) {
      scanStatus.value = '请先选择对应物品并添加一条批次分配。'
    } else if (row.line.allocations.some(other => other.lotId === match.id)) {
      scanStatus.value = '此批次已在此项明细中。'
    } else if (allocation) {
      assignAllocation(allocation, match, 'lot')
      changed(row)
    } else scanStatus.value = '请先选择对应物品并添加一条批次分配。'
    return
  }
  const itemId = match.type === 'item' ? match.id : match.itemId
  if (!itemId) return
  try {
    const item = await getItem(itemId, signal)
    if (signal.aborted || !valid()) return
    if (!item || item.retired || (match.type === 'unit' && item.tracking !== 'serial')) {
      scanStatus.value = '此物品不可用于入库。'
      return
    }
    if (match.type === 'item' && item.tracking === 'serial') {
      scanStatus.value = '请扫描物品的单件编码。'
      return
    }
    if (match.type === 'unit') {
      if (!places.value.some(candidate => candidate.id === place && candidate.selectable)) {
        scanStatus.value = '请先选择可用的入库库位。'
        return
      }
      const unit = await api<{ state: string }>(`/units/tracked/${match.id}`, { signal })
      if (signal.aborted || !valid()) return
      if (unit.state !== 'never_stocked') {
        scanStatus.value = '此单件已有库存履历，无法再次入库。'
        return
      }
    }

    if (rows.value.length >= 1000 || rows.value.reduce((total, candidate) => total + candidate.line.allocations.length, 0) >= 5000) {
      scanStatus.value = '入库明细已满。'
      return
    }
    if (match.type === 'unit' && rows.value.some(candidate => candidate.line.allocations.some(other => other.unitId === match.id))) {
      scanStatus.value = '此单件已在明细中。'
      return
    }
    const added = addRow()
    added.line.to = row.line.to
    selectItem(added, item)
    if (match.type === 'unit') {
      assignAllocation(added.line.allocations[0]!, match, 'unit')
    }
    staged.value = { rowKey: added.key, sourceKey: row.key }
    scanStatus.value = '已暂存一件。请保存草稿。'
    updateDirty()
  } catch (failure) {
    if (signal.aborted || !valid()) return
    if (failure instanceof ApiError && failure.status === 401 && handleAccessError(failure)) return
    scanStatus.value = '无法暂存，请重新扫描。'
  }
}

function undo() {
  const scan = staged.value
  if (!scan || disabled.value) return
  staged.value = undefined
  rows.value = rows.value.filter(row => row.key !== scan.rowKey)
  if (activeRow.value === scan.rowKey) {
    activeRow.value = rows.value.find(row => row.key === scan.sourceKey)?.key
  }
  scanStatus.value = '已撤销暂存。'
  updateDirty()
}

function assignAllocation(allocation: Allocation, match: ScanMatch, type: 'lot' | 'unit') {
  if (type === 'lot') allocation.lotId = match.id
  else allocation.unitId = match.id
  allocation.label = match.code
  allocation.generated = undefined
  allocation.dates = undefined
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
    assignAllocation(allocation, match, type)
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
    const { valid } = bindTarget(row, allocation)
    const finish = props.startScan()
    preparing.value = true
    try {
      const dates = await api<LotEvidence>(`/lots/${allocation.generated.lotId}`)
      if (!valid()) return
      allocation.dates = lotEvidence(dates)
    } catch (failure) {
      if (!valid()) return
      const problem = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
      if (problem.status === 404) allocation.dates = emptyLotEvidence()
      else if (!handleAccessError(problem)) emit('validation', problem)
    } finally {
      preparing.value = false
      finish()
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
  if (!dirty.value || disabled.value || props.pendingScans) return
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
    <ScanLookup :disabled="disabled" :begin="beginScan" />
    <UButton v-if="staged !== undefined" class="touch" type="button" color="neutral" variant="outline" :disabled="disabled" @click="undo">撤销暂存</UButton>
  </details>
  <p v-if="scanStatus" class="muted" role="status">{{ scanStatus }}</p>
  <div v-if="catalogOptions" class="stack">
    <UButton class="touch w-fit" type="button" color="neutral" variant="outline" :disabled="disabled" :aria-expanded="makingItemFor !== undefined"
      @click="toggleItemForm">{{ makingItemFor !== undefined ? '关闭新建物品' : '在入库草稿中创建物品' }}</UButton>
    <ItemForm v-if="makingItemFor !== undefined" :session="session" :options="catalogOptions" @saved="created" />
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
        <div v-for="(allocation, number) in row.line.allocations" :key="allocation.key" class="panel stack">
          <p class="break-anywhere">{{ allocationName(allocation) }}<span v-if="allocation.generated && !allocation.dates"> · 草稿生成</span></p>
          <div class="actions">
            <UButton class="touch" type="button" color="neutral" variant="outline"
              @click="allocationPicker = allocationPicker === allocation.key ? undefined : allocation.key">
              {{ tracking(row) === 'lot' ? '查找已有批次' : '查找单件' }}
            </UButton>
            <UButton v-if="canGenerateLots && tracking(row) === 'lot'" class="touch" type="button" color="neutral" variant="outline"
              @click="setNewDates(row, allocation)">{{ allocation.dates ? '取消生成' : allocation.generated ? '改变此项批次日期' : '生成批次' }}</UButton>
          </div>
          <ScanLookup v-if="allocationPicker === allocation.key" browse :item-id="row.line.itemId"
            :types="[tracking(row) === 'lot' ? 'lot' : 'unit']" :disabled="disabled" :begin="() => beginAllocationLookup(row, allocation)" />
          <LotDates v-if="allocation.dates" v-model="allocation.dates" @input="changed(row)" @change="changed(row)" />
          <FieldInput v-if="tracking(row) === 'lot'" :id="`allocation-qty-${allocation.key}`"
            v-model="allocation.qty" label="分配数量（基本单位）" inputmode="decimal" required
            :invalid="invalid(index, `allocations/${number}/qty`)" @update:model-value="changed(row)" />
          <UButton v-if="row.line.allocations.length > 1" class="touch self-end w-fit" type="button" color="neutral" variant="outline"
            @click="row.line.allocations.splice(number, 1); changed(row)">移除此分配</UButton>
        </div>
        <UButton class="touch w-fit" type="button" color="neutral" variant="outline"
          @click="row.line.allocations.push(newAllocation()); changed(row)">添加分配</UButton>
      </div>

      <UButton v-if="rows.length > 1" class="touch w-fit" type="button" color="neutral" variant="outline"
        @click="removeRow(row)">移除此项</UButton>
    </fieldset>

    <OperationAttribution v-model="attribution" operation="receipt" :place-ids="attributionPlaces"
      :disabled="disabled" @update:model-value="updateDirty" />
    <div class="actions">
      <UButton class="touch" type="button" color="neutral" variant="outline" :disabled="disabled || rows.length >= 1000"
        @click="addRow">添加物品</UButton>
      <UButton class="touch" type="submit" :disabled="disabled || !dirty || pendingScans > 0">
        {{ busy ? '正在保存…' : '保存草稿' }}
      </UButton>
    </div>
  </form>
  </div>
</template>
