<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3'
import { computed, onMounted, ref } from 'vue'
import FieldInput from './FieldInput.vue'
import PlacePicker from './PlacePicker.vue'
import { ApiError, api, handleAccessError } from '../api'
import { unitName } from '../locale'
import { baseQuantity } from '../receiptQuantity'
import type { ItemOption, PlaceOption, ReceiptInput, ReceiptItem, ReceiptLine } from '../wire'

const props = defineProps<{
  id: string
  input: ReceiptInput
  itemOptions?: ItemOption[]
  placeOptions?: PlaceOption[]
  busy: boolean
  error?: ApiError
}>()
const emit = defineEmits<{
  save: [input: ReceiptInput]
  validation: [error: ApiError]
}>()

type Row = {
  key: number
  line: ReceiptLine
  original?: ReceiptLine
  option?: ItemOption
  item?: ReceiptItem
}

let nextKey = 0
function emptyAllocation(qty = '1'): ReceiptLine['allocations'][number] {
  return { lotId: null, unitId: null, qty }
}
const rows = ref<Row[]>(props.input.lines.map(line => ({
  key: nextKey++,
  line: { ...line, allocations: line.allocations.map(allocation => ({ ...allocation })) },
  original: line,
})))
const initialLines = JSON.stringify(props.input.lines)
const dirty = defineModel<boolean>('dirty', { required: true })
const selectedRow = ref<number>()
const page = usePage()
const itemQ = ref(new URL(page.url, window.location.origin).searchParams.get('itemQ') ?? '')
const searching = ref(false)
const preparing = ref(false)
const lookupError = ref('')
const disabled = computed(() => props.busy || searching.value || preparing.value)
const items = computed(() => props.itemOptions ?? [])
const places = computed(() => props.placeOptions ?? [])

onMounted(() => {
  if (props.itemOptions === undefined || props.placeOptions === undefined) search()
})

function updateDirty() {
  dirty.value = JSON.stringify(rows.value.map(({ line }) => line)) !== initialLines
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
    row.option = option
    row.item = item
    row.line.itemId = item.id
    row.line.entryUnit = item.baseUnit
    row.line.allocations = [emptyAllocation()]
    updateDirty()
  } finally {
    preparing.value = false
  }
}

function addRow() {
  const row: Row = {
    key: nextKey++,
    line: { itemId: '', entryUnit: '', to: '', qty: '1', allocations: [emptyAllocation()] },
  }
  rows.value.push(row)
  selectedRow.value = row.key
  updateDirty()
}

function invalid(index: number, field: string) {
  return props.error?.field === `/input/lines/${index}/${field}`
}

async function save() {
  if (!dirty.value || disabled.value) return
  preparing.value = true
  try {
    const lines: ReceiptLine[] = []
    for (const [index, row] of rows.value.entries()) {
      const { line, original } = row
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
    emit('save', { ...props.input, lines })
  } finally {
    preparing.value = false
  }
}
</script>

<template>
  <form class="stack" aria-label="编辑入库草稿" @submit.prevent="save">
    <h2>入库明细</h2>
    <fieldset v-for="(row, index) in rows" :key="row.key" class="panel stack" :disabled="disabled">
      <legend>第 {{ index + 1 }} 项</legend>

      <div class="field">
        <span class="font-semibold">物品</span>
        <UButton type="button" color="neutral" variant="outline" class="touch w-full justify-start break-anywhere"
          :aria-expanded="selectedRow === row.key" :aria-controls="`item-lookup-${row.key}`"
          @click="selectedRow = selectedRow === row.key ? undefined : row.key">
          {{ findOption(row)?.name || row.line.itemId || '选择物品' }}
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
              {{ row.option?.name ?? row.line.itemId }}
            </option>
            <option v-for="item in items" :key="item.id" :value="item.id">{{ item.name }} · {{ item.code }}</option>
          </select>
        </div>
      </div>

      <PlacePicker v-model="row.line.to" :field-name="`place-${row.key}`" :places="places"
        :disabled="disabled" :invalid="invalid(index, 'to')" @update:model-value="updateDirty" />

      <div class="fields">
        <div class="field">
          <label :for="`entry-unit-${row.key}`">录入单位</label>
          <select :id="`entry-unit-${row.key}`" v-model="row.line.entryUnit" class="touch" required
            :aria-invalid="invalid(index, 'entryUnit') || undefined"
            :aria-describedby="invalid(index, 'entryUnit') ? 'draft-error' : undefined" @change="updateDirty">
            <option v-if="!row.line.entryUnit" value="" disabled>请先选择物品</option>
            <option v-for="unit in new Set([row.line.entryUnit, ...(findOption(row)?.entryUnits ?? [])].filter(Boolean))"
              :key="unit" :value="unit">{{ unitName(unit) }}</option>
          </select>
        </div>
        <FieldInput :id="`qty-${row.key}`" v-model="row.line.qty" label="数量" inputmode="decimal" required
          :invalid="invalid(index, 'qty')" :aria-describedby="invalid(index, 'qty') ? 'draft-error' : undefined"
          @update:model-value="updateDirty" />
      </div>

      <div v-if="tracking(row) !== 'none'" class="stack">
        <h3>{{ tracking(row) === 'lot' ? '按批次分配' : '按单件分配' }}</h3>
        <div v-for="(allocation, number) in row.line.allocations" :key="number" class="fields">
          <FieldInput :id="`allocation-id-${row.key}-${number}`"
            :model-value="(tracking(row) === 'lot' ? allocation.lotId : allocation.unitId) ?? ''"
            :label="tracking(row) === 'lot' ? '批次编号' : '单件编号'" required
            :invalid="invalid(index, `allocations/${number}/${tracking(row) === 'lot' ? 'lotId' : 'unitId'}`)"
            @update:model-value="value => {
              if (tracking(row) === 'lot') allocation.lotId = value
              else allocation.unitId = value
              updateDirty()
            }" />
          <FieldInput v-if="tracking(row) === 'lot'" :id="`allocation-qty-${row.key}-${number}`"
            v-model="allocation.qty" label="分配数量（基本单位）" inputmode="decimal" required
            :invalid="invalid(index, `allocations/${number}/qty`)" @update:model-value="updateDirty" />
          <UButton v-if="row.line.allocations.length > 1" class="touch self-end" type="button" color="neutral" variant="outline"
            @click="row.line.allocations.splice(number, 1); updateDirty()">移除此分配</UButton>
        </div>
        <UButton class="touch w-fit" type="button" color="neutral" variant="outline"
          @click="row.line.allocations.push(emptyAllocation()); updateDirty()">添加分配</UButton>
      </div>

      <UButton v-if="rows.length > 1" class="touch w-fit" type="button" color="neutral" variant="outline"
        @click="rows.splice(index, 1); updateDirty()">移除此项</UButton>
    </fieldset>

    <div class="actions">
      <UButton class="touch" type="button" color="neutral" variant="outline" :disabled="disabled || rows.length >= 1000"
        @click="addRow">添加物品</UButton>
      <UButton class="touch" type="submit" :disabled="disabled || !dirty">
        {{ busy ? '正在保存…' : '保存草稿' }}
      </UButton>
    </div>
  </form>
</template>
