<script setup lang="ts">
import { useEditorUnitName } from './editors/editorUnitName'
import { router, usePage } from '@inertiajs/vue3'
import UDrawer from '@nuxt/ui/components/Drawer.vue'
import UModal from '@nuxt/ui/components/Modal.vue'
import { useMediaQuery } from '@vueuse/core'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import StagePickerReview from './editors/StagePickerReview.vue'
import EditorActions from './editors/EditorActions.vue'
import EditorDisclosure from './editors/EditorDisclosure.vue'
import LoanCountTime from './LoanCountTime.vue'
import EditorSelect from './editors/EditorSelect.vue'
import FieldInput from './editors/EditorText.vue'
import PlacePicker from './PlacePicker.vue'
import DestinationDefault from './DestinationDefault.vue'
import OperatorPickerMenu from './editors/OperatorPickerMenu.vue'
import type { StageHandoff } from './browse/stageSelection'
import { pickerError, readPicker, useStagedOptions, type PickerRow } from '../operatorPicker'
import ItemForm from './ItemForm.vue'
import OperationAttribution from './OperationAttribution.vue'
import LotDates from './LotDates.vue'
import ScanLookup from './ScanLookup.vue'
import type { EditorAsync, EditorNavigate, ScanSession } from '../editorAsync'
import { emptyLotEvidence, lotEvidence, operationAttribution } from '../trace'
import { ApiError, api, handleAccessError } from '../api'
import { siteInstant } from '../locale'
import { editorTime, effectiveTime } from '../loanCount'
import { stagedImage } from '../recordEvidence'
import { addQuantity, baseQuantity } from '../receiptQuantity'
import type {
  CatalogItem, CatalogOptions, Display, GeneratedLotGroup, ItemOption, LotEvidence, NewDraftLot,
  PlaceOption, PlaceSummary, ReceiptInput, ReceiptItem, ReceiptLine, ScanMatch, Session,
} from '../wire'

const unitName = useEditorUnitName()

const props = defineProps<{
  id: string
  stage?: StageHandoff | null
  input: ReceiptInput
  session: Session
  display?: Display
  catalogOptions?: CatalogOptions
  remembered?: PlaceSummary | null
  generatedLotGroups?: GeneratedLotGroup[]
  canGenerateLots?: boolean
  itemOptions?: ItemOption[]
  placeOptions?: PlaceOption[]
  editor: EditorAsync
  error?: ApiError
  savedVersion?: number
  conflicted?: boolean
  recovered?: { destination: string; clock: string; clockOffset?: string; newLots: NewDraftLot[] }
  saveDraft: (navigate: EditorNavigate, input: ReceiptInput, newLots: NewDraftLot[], preference?: string | null) => Promise<boolean>
}>()
const emit = defineEmits<{
  validation: [error: ApiError]
  buffer: [input: ReceiptInput, valid: boolean, local: { destination: string; clock: string; clockOffset: string; newLots: NewDraftLot[] }]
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
const destination = ref(props.recovered?.destination ?? initialDestination)
let defaultRevision = 0
const rows = ref<Row[]>(props.input.lines.map((line, lineIndex) => ({
  key: nextKey++,
  revision: 0,
  line: { ...line,
    allocations: line.allocations.map((allocation, allocationIndex) => ({
      ...allocation,
      key: nextAllocationKey++,
      generated: props.generatedLotGroups?.find(group => group.lineIndex === lineIndex && group.allocationIndex === allocationIndex),
      dates: recoveredDates(lineIndex, allocationIndex),
    })),
  },
  original: line,
})))
const attribution = ref(operationAttribution(props.input))
let originalAttribution = JSON.stringify(attribution.value)
const source = ref(props.input.source ?? '')
const receiptPurpose = ref(props.input.receiptPurpose ?? '')
const note = ref(props.input.note ?? '')
const donorId = ref(props.input.donorId ?? '')
const savedTime = editorTime(props.input.effectiveAt)
const clock = ref(props.recovered?.clock ?? savedTime.civil)
const clockOffset = ref(props.recovered?.clockOffset ?? (clock.value === savedTime.civil ? savedTime.offset : siteInstant(clock.value) ?? ''))
const effectiveAt = computed(() => effectiveTime(clock.value, clockOffset.value, props.input.effectiveAt))
let originalClock = clock.value
const amount = ref(props.input.declared?.amount ?? '')
const currency = ref(props.input.declared?.currency ?? '')
const evidence = ref([...(props.input.evidence ?? [])])
const upload = ref<File>()
const uploading = ref(false)
let evidenceBinding: ReturnType<EditorAsync['bind']>
let uploadKey = crypto.randomUUID()
const metadata = () => ({ source: source.value || null, receiptPurpose: receiptPurpose.value || null,
  note: note.value || null, donorId: donorId.value || null, evidence: evidence.value,
  effectiveAt: effectiveAt.value ?? null,
  declared: amount.value || currency.value ? { amount: amount.value, currency: currency.value } : null })
const validMetadata = () => effectiveAt.value !== undefined
  && (!donorId.value || /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(donorId.value))
  && (!(amount.value || currency.value) || /^(?:0|[1-9]\d{0,14})(?:\.\d{1,6})?$/.test(amount.value) && /^[A-Z]{3}$/.test(currency.value))
let originalMetadata = JSON.stringify(metadata())
const attributionPlaces = computed(() => {
  const places = rows.value.map(destinationFor)
  return places.every(Boolean) ? [...new Set(places)].sort() : []
})
function editableLines() {
  return JSON.stringify(rows.value.map(row => row.line), (name, value: unknown) => name === 'key' ? undefined : value)
}
let initialLines = editableLines()
const dirty = defineModel<boolean>('dirty', { required: true })
const selectedRow = ref<number>()
const page = usePage()
const itemQ = new URL(page.url, window.location.origin).searchParams.get('itemQ') ?? ''
const phone = useMediaQuery('(max-width: 599px)')
const lookup = ref<AbortController>()
const stage = useStagedOptions(props.stage ?? null, () => true, async (choice, signal) => {
  const item = await api<ReceiptItem>(`/items/${choice.item.id}`, { signal })
  if (item.retired || item.baseUnit !== choice.baseUnit) throw new ApiError(409, 'PICKER_UNAVAILABLE')
  return item
}, items => {
  for (const item of items) selectItem(addRow(), item)
})
const searching = ref(false)
const preparing = ref(false)
const lookupError = ref('')
const { locked: busy, blocking, notice: scanStatus } = props.editor
const disabled = computed(() => busy.value || searching.value || preparing.value || stage.busy.value)
const makingItemFor = ref<number>()
const creatingItem = ref(false)
const createdItems = ref<ItemOption[]>([])
const activeRow = ref<number | undefined>(rows.value[0]?.key)
const staged = ref<{ rowKey: number; sourceKey: number }>()
const allocationPicker = ref<number>()
const items = computed(() => {
  const results = props.itemOptions ?? []
  return [...createdItems.value.filter(item => !results.some(result => result.id === item.id)), ...results]
})
const places = computed(() => props.placeOptions ?? [])

onMounted(() => {
  if (props.itemOptions === undefined || props.placeOptions === undefined) search()
})
onBeforeUnmount(() => { evidenceBinding?.finish(); lookup.value?.abort() })

function recoveredDates(lineIndex: number, allocationIndex: number) {
  const date = props.recovered?.newLots.find(lot => lot.lineIndex === lineIndex && lot.allocationIndex === allocationIndex)
  return date ? lotEvidence(date) : undefined
}

function updateDirty() {
  dirty.value = destination.value !== initialDestination || editableLines() !== initialLines
    || JSON.stringify(attribution.value) !== originalAttribution || JSON.stringify(metadata()) !== originalMetadata
    || clock.value !== originalClock
  if (busy.value) return
  let valid = rows.value.length > 0 && validMetadata()
  const newLots: NewDraftLot[] = []
  const lines = rows.value.map((row, lineIndex) => {
    const { itemId, qty, entryUnit } = row.line
    const to = destinationFor(row)
    let allocations: ReceiptLine['allocations'] = row.line.allocations.map((allocation, allocationIndex) => {
      const { lotId, unitId, qty, damageFrom, dates, generated } = allocation
      if (generated && (generated.lineIndex !== lineIndex || generated.allocationIndex !== allocationIndex)) valid = false
      if (dates) {
        newLots.push({ lineIndex, allocationIndex, ...dates })
        valid &&= dates.precision === 'unknown' || !!dates.first && !!dates.last
      }
      if (!dates && tracking(row) !== 'none' && !lotId && !unitId) valid = false
      if (!positiveQuantity(qty)) valid = false
      return { lotId: dates ? null : lotId, unitId, qty, ...(damageFrom === undefined ? {} : { damageFrom }) }
    })
    valid &&= !!(itemId && to && entryUnit && positiveQuantity(qty))
    if (tracking(row) === 'none' && (row.original?.qty !== qty || row.original?.entryUnit !== entryUnit || row.original?.itemId !== itemId)) {
      const factor = entryUnit === baseUnit(row) ? '1' : row.item?.conversions.find(unit => unit.entryUnit === entryUnit)?.factor
      const quantity = factor === undefined ? null : baseQuantity(qty, factor)
      valid &&= quantity !== null && positiveQuantity(quantity)
      if (quantity !== null) allocations = [emptyAllocation(quantity)]
    }
    return { itemId, qty, entryUnit, to, allocations }
  })
  emit('buffer', { ...props.input, ...metadata(), ...attribution.value, lines }, valid,
    { destination: destination.value, clock: clock.value, clockOffset: clockOffset.value, newLots })
}

function positiveQuantity(qty: string) {
  return /^(?:0|[1-9]\d{0,14})(?:\.\d{1,6})?$/.test(qty) && /[1-9]/.test(qty)
}

watch([source, receiptPurpose, note, donorId, clock, clockOffset, amount, currency, evidence], updateDirty, { deep: true })
watch(() => props.savedVersion, () => {
  initialLines = editableLines()
  originalAttribution = JSON.stringify(attribution.value)
  originalMetadata = JSON.stringify(metadata())
  originalClock = clock.value
  rows.value.forEach((row, index) => { row.original = props.input.lines[index] })
  dirty.value = false
})

function destinationFor(row: Row) {
  return row.line.to || destination.value
}

function defaultChanged() {
  defaultRevision++
  for (const row of rows.value) {
    if (row.line.to) continue
    row.revision++
    if (staged.value?.rowKey === row.key) staged.value = undefined
  }
  updateDirty()
}

function findOption(row: Row) {
  return items.value.find(item => item.id === row.line.itemId) ?? row.option
}

function baseUnit(row: Row) {
  return row.item?.baseUnit ?? findOption(row)?.baseUnit ?? props.display?.items[row.line.itemId]?.baseUnit
}

function tracking(row: Row) {
  if (row.item) return row.item.tracking
  if (row.line.allocations.some(allocation => allocation.lotId)) return 'lot'
  if (row.line.allocations.some(allocation => allocation.unitId)) return 'serial'
  return 'none'
}

function search() {
  if (busy.value) return
  const lookup = props.editor.bind()
  if (!lookup) return
  lookupError.value = ''
  const params = new URLSearchParams()
  if (itemQ !== '') params.set('itemQ', itemQ)
  const url = props.savedVersion === undefined ? '/movements/new/receipt' : `/drafts/${props.id}`
  router.get(`${url}${params.size ? `?${params}` : ''}`, {}, {
    only: ['session', 'itemOptions', 'placeOptions'],
    replace: true,
    preserveState: true,
    preserveScroll: true,
    onStart: () => { searching.value = true },
    onFinish: () => { searching.value = false; lookup.finish() },
    onCancel: () => { lookup.cancel('已取消物品搜索。') },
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

function pickEvidence(file: File | null | undefined) {
  evidenceBinding?.finish()
  upload.value = file ?? undefined
  evidenceBinding = upload.value ? props.editor.bind() : undefined
  uploadKey = crypto.randomUUID()
}

function cancelEvidence() {
  upload.value = undefined
  evidenceBinding?.finish()
  evidenceBinding = undefined
}

async function uploadEvidence() {
  if (!upload.value || uploading.value) return
  const binding = evidenceBinding ?? props.editor.bind()
  if (!binding) return
  uploading.value = true
  try {
    const staged = await stagedImage(upload.value, props.session, uploadKey)
    if (binding.valid() && !evidence.value.some(item => item.uploadId === staged.uploadId)) {
      evidence.value = [...evidence.value, { ...staged, required: true }]
      cancelEvidence()
    }
  } catch (failure) {
    const error = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
    if (!handleAccessError(error)) emit('validation', error)
  } finally {
    binding.finish()
    evidenceBinding = upload.value ? props.editor.bind() : undefined
    uploading.value = false
  }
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

function openPicker(row: Row, open: boolean) {
  if (open) {
    activeRow.value = row.key
    selectedRow.value = row.key
    lookupError.value = ''
  } else if (selectedRow.value === row.key) {
    selectedRow.value = undefined
    lookup.value?.abort()
  }
}

async function chooseItem(row: Row, option: PickerRow) {
  if (disabled.value || option.item.id === row.line.itemId) return
  const binding = bindTarget(row)
  if (!binding) return
  const controller = new AbortController()
  lookup.value = controller
  preparing.value = true
  lookupError.value = ''
  try {
    const { signal } = controller
    const current = await readPicker({ mode: 'receipt', itemId: option.item.id, placeId: destinationFor(row) }, signal)
    if (!current.rows.length) throw new ApiError(409, 'PICKER_UNAVAILABLE')
    const item = await api<ReceiptItem>(`/items/${option.item.id}`, { signal })
    if (item.retired) throw new ApiError(409, 'PICKER_UNAVAILABLE')
    if (!signal.aborted && binding.valid()) {
      selectItem(row, item)
      openPicker(row, false)
    }
  } catch (failure) {
    if (!controller.signal.aborted && binding.valid()) lookupError.value = pickerError(failure)
  } finally {
    lookup.value = undefined
    preparing.value = false
    binding.finish()
  }
}

function itemOption(item: ReceiptItem): ItemOption {
  return { ...item, entryUnits: [item.baseUnit, ...item.conversions.map(unit => unit.entryUnit)] }
}

function selectItem(row: Row, item: ReceiptItem, option = itemOption(item)) {
  row.option = option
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
  activeRow.value = row.key
  updateDirty()
  return rows.value[rows.value.length - 1]!
}

function toggleItemForm() {
  makingItemFor.value = makingItemFor.value === undefined ? activeRow.value ?? rows.value[0]?.key : undefined
}

function beginCreate() {
  if (disabled.value || creatingItem.value) return
  const row = rows.value.find(candidate => candidate.key === makingItemFor.value)
  const message = '物品已创建，但原明细已变更或移除，请手动选择新物品。'
  const binding = row ? bindTarget(row, undefined, message) : props.editor.bind(() => message)
  if (!binding) return
  creatingItem.value = true
  return {
    apply(item: CatalogItem) {
      const option = itemOption(item)
      createdItems.value = [option, ...createdItems.value]
      makingItemFor.value = undefined
      if (binding.valid() && row) selectItem(row, item, option)
    },
    finish() {
      creatingItem.value = false
      binding.finish()
    },
  }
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

function bindTarget(row: Row, allocation?: Allocation, staleMessage?: string) {
  // An empty override means this row follows the common default.
  const key = row.key
  const revision = row.revision
  const allocationKey = allocation?.key
  const override = row.line.to
  const place = destinationFor(row)
  const defaultVersion = defaultRevision
  scanStatus.value = ''

  return props.editor.bind(() => {
    if (!rows.value.some(candidate => candidate.key === key) || row.line.to !== override || destinationFor(row) !== place
      || (!override && defaultVersion !== defaultRevision)) {
      return staleMessage ?? '扫描时的明细已移除或库位已变更，请重新扫描。'
    }
    if (row.revision !== revision || (allocationKey !== undefined && !row.line.allocations.some(candidate => candidate.key === allocationKey))) {
      return staleMessage ?? '扫描时的明细或分配已变更，请重新查找。'
    }
  })
}

function beginAllocationLookup(row: Row, allocation: Allocation): ScanSession | undefined {
  if (disabled.value) return
  const binding = bindTarget(row, allocation)
  if (!binding) return
  return {
    ...binding,
    apply: match => pickAllocation(row, allocation, match),
    needsSelection: match => duplicateLot(row, allocation, match) !== undefined,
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
  const binding = bindTarget(row, blankLot)
  if (!binding) return
  const place = destinationFor(row)
  return {
    ...binding,
    apply: (match, signal) => scanned(row, blankLot, match, place, binding.valid, signal),
  }
}

async function scanned(row: Row, allocation: Allocation | undefined, match: ScanMatch, place: string, valid: () => boolean, signal: AbortSignal) {
  if (match.type === 'place') {
    if (!places.value.some(place => place.id === match.id && place.selectable)) {
      scanStatus.value = '此库位不可用于入库。'
      return false
    }
    placePicked(row, match.id)
    return true
  }
  if (match.type === 'lot') {
    if (tracking(row) !== 'lot' || row.line.itemId !== match.itemId) {
      scanStatus.value = '请先选择对应物品并添加一条批次分配。'
    } else if (row.line.allocations.some(other => other.lotId === match.id)) {
      scanStatus.value = '此批次已在此项明细中。'
    } else if (allocation) {
      assignAllocation(allocation, match, 'lot')
      changed(row)
      return true
    } else scanStatus.value = '请先选择对应物品并添加一条批次分配。'
    return false
  }
  const itemId = match.type === 'item' ? match.id : match.itemId
  if (!itemId) return false
  try {
    const item = await getItem(itemId, signal)
    if (signal.aborted || !valid()) return false
    if (!item || item.retired || (match.type === 'unit' && item.tracking !== 'serial')) {
      scanStatus.value = '此物品不可用于入库。'
      return false
    }
    if (match.type === 'item' && item.tracking === 'serial') {
      scanStatus.value = '请扫描物品的单件编码。'
      return false
    }
    if (match.type === 'unit') {
      if (!places.value.some(candidate => candidate.id === place && candidate.selectable)) {
        scanStatus.value = '请先选择可用的入库库位。'
        return false
      }
      const unit = await api<{ state: string }>(`/units/tracked/${match.id}`, { signal })
      if (signal.aborted || !valid()) return false
      if (unit.state !== 'never_stocked') {
        scanStatus.value = '此单件已有库存履历，无法再次入库。'
        return false
      }
    }

    if (rows.value.length >= 1000 || rows.value.reduce((total, candidate) => total + candidate.line.allocations.length, 0) >= 5000) {
      scanStatus.value = '入库明细已满。'
      return false
    }
    if (match.type === 'unit' && rows.value.some(candidate => candidate.line.allocations.some(other => other.unitId === match.id))) {
      scanStatus.value = '此单件已在明细中。'
      return false
    }
    const added = addRow()
    added.line.to = row.line.to
    selectItem(added, item)
    if (match.type === 'unit') {
      assignAllocation(added.line.allocations[0]!, match, 'unit')
      changed(added)
    }
    staged.value = { rowKey: added.key, sourceKey: row.key }
    scanStatus.value = '已暂存一件。请保存草稿。'
    return true
  } catch (failure) {
    if (!signal.aborted && valid() && !(failure instanceof ApiError && failure.status === 401 && handleAccessError(failure))) {
      scanStatus.value = '无法暂存，请重新扫描。'
    }
    return false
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

function duplicateLot(row: Row, allocation: Allocation, match: ScanMatch) {
  if (match.type !== 'lot' || match.itemId !== row.line.itemId) return
  return row.line.allocations.find(other => other !== allocation && !other.dates && other.lotId === match.id)
}

function pickAllocation(row: Row, allocation: Allocation, match: ScanMatch) {
  const type = tracking(row) === 'lot' ? 'lot' : 'unit'
  if (match.type !== type || row.line.itemId !== match.itemId
    || (type === 'unit' && rows.value.some(candidate => candidate.line.allocations.some(other => other !== allocation && other.unitId === match.id)))) {
    scanStatus.value = '此批次或单件与当前分配不符，或已选用。'
    return false
  }
  const existing = duplicateLot(row, allocation, match)
  if (existing) {
    const qty = addQuantity(existing.qty, allocation.qty)
    if (!qty) {
      scanStatus.value = '无法合并批次，请检查分配数量。'
      return false
    }
    existing.qty = qty
    row.line.allocations = row.line.allocations.filter(other => other !== allocation)
  } else {
    assignAllocation(allocation, match, type)
  }
  allocationPicker.value = undefined
  scanStatus.value = ''
  changed(row)
  return true
}

async function setNewDates(row: Row, allocation: Allocation) {
  if (disabled.value) return
  if (allocation.dates) {
    allocation.dates = undefined
    changed(row)
    return
  }
  if (allocation.generated) {
    const binding = bindTarget(row, allocation)
    if (!binding) return
    preparing.value = true
    try {
      const dates = await api<LotEvidence>(`/lots/${allocation.generated.lotId}`)
      if (!binding.valid()) return
      allocation.dates = lotEvidence(dates)
    } catch (failure) {
      if (!binding.valid()) return
      const problem = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
      if (problem.status === 404) allocation.dates = emptyLotEvidence()
      else {
        if (!handleAccessError(problem)) emit('validation', problem)
        return
      }
    } finally {
      preparing.value = false
      binding.finish()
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

function save() {
  if (!dirty.value || disabled.value || props.conflicted) return
  return props.editor.run(async navigate => {
    if (!validMetadata()) {
      emit('validation', new ApiError(422, 'INVALID_FIELD', '/input'))
      return
    }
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
      if (line.entryUnit !== baseUnit(row)) {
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
    if (await props.saveDraft(navigate, { ...props.input, ...metadata(), ...attribution.value, lines }, newLots, preference)) staged.value = undefined
  })
}
</script>

<template>
  <div class="stack">
    <StagePickerReview :busy="stage.busy.value" :message="stage.message.value" :count="stage.resolved.value.length"
      @accept="stage.accept" @cancel="stage.cancel" />
    <div class="stack">
      <LoanCountTime id="receipt-clock" v-model:civil="clock" v-model:offset="clockOffset" label="生效时间" :disabled="disabled" />
      <h2>操作物资</h2>
      <p class="muted">登记每项物资的数量、批次与存放位置。</p>
      <DestinationDefault v-model="destination" :places="places" :disabled="disabled" @update:model-value="defaultChanged" />
      <div class="actions">
        <UButton class="touch" type="button" color="neutral" variant="outline" icon="i-lucide-package-plus"
          :disabled="disabled || rows.length >= 1000" @click="addRow">添加物品</UButton>
      </div>
    </div>
    <EditorDisclosure label="扫描入库明细" description="扫码添加">
      <ScanLookup :disabled="disabled" :begin="beginScan" :context="activeRow" />
      <UButton v-if="staged !== undefined" class="touch w-fit" type="button" color="neutral" variant="outline"
        :disabled="disabled" @click="undo">撤销暂存</UButton>
    </EditorDisclosure>
    <p v-if="scanStatus" class="muted" role="status">{{ scanStatus }}</p>
    <div v-if="catalogOptions" class="stack">
      <UButton class="touch w-fit" type="button" color="neutral" variant="outline" :disabled="disabled || creatingItem" :aria-expanded="makingItemFor !== undefined"
        @click="toggleItemForm">{{ makingItemFor !== undefined ? '关闭新建物品' : '在入库草稿中创建物品' }}</UButton>
      <ItemForm v-if="makingItemFor !== undefined" :session="session" :options="catalogOptions" :disabled="disabled" :begin-create="beginCreate" />
    </div>
    <form class="stack" aria-label="编辑入库草稿" @submit.prevent="save">
    <fieldset v-for="(row, index) in rows" :key="row.key" class="panel stack" :disabled="disabled" :aria-label="`第 ${index + 1} 项`" @focusin="activeRow = row.key">
      <h3>第 {{ index + 1 }} 项</h3>

      <UFormField label="物品" :error="invalid(index, 'itemId') ? '请选择物品。' : undefined">
        <component :is="phone ? UDrawer : UModal" :open="selectedRow === row.key" title="选择入库物品"
          description="可按物品名称或编码查找。" :ui="{
            overlay: 'z-[var(--layer-overlay)]',
            ...(phone ? {
              content: 'z-[var(--layer-overlay)] w-dvw max-w-full h-[calc(100dvh-env(safe-area-inset-top))]',
              container: 'min-h-0 min-w-0 flex-1 overflow-hidden', body: 'min-h-0 overflow-auto',
              footer: 'relative z-10 shrink-0 bg-default pb-[env(safe-area-inset-bottom)]',
            } : { content: 'z-[var(--layer-overlay)]', body: 'stack' }),
          }"
          @update:open="openPicker(row, $event)">
          <UButton type="button" color="neutral" variant="outline" class="touch w-full justify-start break-anywhere">
            {{ findOption(row)?.name || display?.items[row.line.itemId]?.name || '选择物品' }}
          </UButton>
          <template #body>
            <OperatorPickerMenu v-if="selectedRow === row.key" mode="receipt" :place-id="destinationFor(row)"
              :initial-query="itemQ" :disabled="preparing" @select="chooseItem(row, $event)" />
            <UAlert v-if="lookupError" color="warning" :title="lookupError" />
          </template>
          <template #footer>
            <UButton type="button" color="neutral" variant="outline" class="touch" @click="openPicker(row, false)">取消</UButton>
          </template>
        </component>
      </UFormField>

      <PlacePicker :model-value="destinationFor(row)" :field-name="`place-${row.key}`" :places="places"
        :fallback="display?.places[destinationFor(row)]?.label"
        :disabled="disabled" :invalid="invalid(index, 'to')" @update:model-value="placePicked(row, $event)" />
      <UButton v-if="destination && row.line.to" class="touch w-fit" type="button" color="neutral" variant="outline"
        @click="placePicked(row, '')">此项使用默认库位</UButton>

      <div class="fields">
        <EditorSelect :id="`entry-unit-${row.key}`" v-model="row.line.entryUnit" label="录入单位"
          :items="[...new Set([row.line.entryUnit, ...(findOption(row)?.entryUnits ?? [])].filter(Boolean))].map(value => ({ value, label: unitName(value) }))"
          placeholder="请先选择物品" :disabled="disabled" :required="!!row.line.itemId"
          :error="invalid(index, 'entryUnit') ? '请选择录入单位。' : undefined" @update:model-value="changed(row)" />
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
          <LotDates v-if="allocation.dates" v-model="allocation.dates" :disabled="disabled" @update:model-value="changed(row)" />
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

    <EditorDisclosure label="补充记录" description="活动、人员、备注与附件">
      <div class="fields">
        <FieldInput id="receipt-source" v-model="source" label="来源" :disabled="disabled" />
        <FieldInput id="receipt-purpose" v-model="receiptPurpose" label="用途" :disabled="disabled" />
        <FieldInput id="receipt-donor" v-model="donorId" label="捐赠人编号" :disabled="disabled" />
        <FieldInput id="receipt-note" v-model="note" label="备注" :disabled="disabled" />
        <FieldInput id="receipt-value" v-model="amount" label="申报金额" inputmode="decimal" :disabled="disabled" />
        <FieldInput id="receipt-currency" v-model="currency" label="货币代码（如 USD）" :disabled="disabled" />
      </div>
      <UFormField label="入库凭证">
        <UFileUpload id="receipt-evidence" :model-value="upload" accept="image/jpeg,image/png" label="选择图片（JPEG 或 PNG）"
          :description="upload?.name" layout="list" :preview="false" :disabled="disabled || uploading" @update:model-value="pickEvidence" />
      </UFormField>
      <div class="actions">
        <UButton class="touch w-fit" type="button" :disabled="disabled || uploading || !upload" @click="uploadEvidence">暂存凭证</UButton>
        <UButton v-if="upload" class="touch w-fit" type="button" color="neutral" variant="outline" :disabled="disabled || uploading"
          @click="cancelEvidence">取消所选图片</UButton>
      </div>
      <div v-for="(item, index) in evidence" :key="item.uploadId" class="actions">
        <span>{{ item.filename }}</span>
        <UCheckbox v-model="item.required" label="必需" :disabled="disabled || uploading" />
        <UButton class="touch" type="button" color="neutral" variant="outline" :disabled="disabled || uploading"
          @click="evidence.splice(index, 1)">移除凭证</UButton>
      </div>
      <OperationAttribution v-model="attribution" operation="receipt" :place-ids="attributionPlaces"
        :editor="editor" :disabled="disabled" @update:model-value="updateDirty" />
    </EditorDisclosure>
    <EditorActions :count="rows.length">
      <UButton class="touch" type="submit" color="neutral" variant="outline" :disabled="disabled || !dirty || blocking > 0 || conflicted">
        {{ busy ? '正在保存…' : '保存草稿' }}
      </UButton>
      <slot name="actions" />
    </EditorActions>
    </form>
  </div>
</template>
