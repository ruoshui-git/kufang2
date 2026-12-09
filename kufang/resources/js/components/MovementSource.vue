<script setup lang="ts">
import { computed, onScopeDispose, ref, watch } from 'vue'
import FieldInput from './FieldInput.vue'
import ScanLookup from './ScanLookup.vue'
import { placeName, queryPath } from '../admin'
import { ApiError, api, errorMessage, handleAccessError } from '../api'
import type { EditorAsync } from '../editorAsync'
import { pickerPath } from '../operatorPicker'
import type { PickerMode, PickerPage } from '../operatorPicker'
import { siteInput } from '../movement'
import { conditions, expiries, unitName } from '../locale'
import type { Arrival, MovementOptions, MovementSourceRow as Source } from '../movement'
import type { HoldingKey, HoldingRow, PageRows, ReceiptItem, ScanMatch } from '../wire'

const props = defineProps<{
  places: MovementOptions['places']
  condition: HoldingKey['condition']
  allowDamaged: boolean
  mode: PickerMode | 'loss'
  fefo: boolean
  asOf: string | null
  editor: EditorAsync
}>()
const emit = defineEmits<{
  select: [row: Source, item: ReceiptItem, expiry: string | null]
  condition: [condition: HoldingKey['condition']]
}>()
const place = ref(props.places.length === 1 ? props.places[0]!.id : '')
const query = ref('')
const rows = ref<Source[]>([])
const next = ref<string | null>(null)
const message = ref('')
const loading = ref(false)
const itemFilter = ref<ScanMatch>()
const suggested = ref(false)
const locked = computed(() => props.editor.locked.value)
let revision = 0
let request: AbortController | undefined

function invalidate() {
  revision++
  const cancelled = loading.value
  request?.abort()
  rows.value = []
  next.value = null
  message.value = cancelled ? '库存筛选已变更，已取消查找。' : ''
  suggested.value = false
}
watch([place, query, () => props.condition, () => props.asOf], invalidate, { flush: 'sync' })
onScopeDispose(invalidate)

async function describe(value: HoldingKey, signal: AbortSignal) {
  if (value.lotId) return (await api<{ code: string }>(`/lots/${value.lotId}`, { signal })).code
  if (value.unitId) return (await api<{ assetTag: string }>(`/units/tracked/${value.unitId}`, { signal })).assetTag
  return ''
}

async function search(cursor?: string | null, fefoItem?: string, scan?: ScanMatch, externalSignal?: AbortSignal) {
  if (locked.value || !place.value) return false
  request?.abort()
  const controller = request = new AbortController()
  const signal = externalSignal ? AbortSignal.any([controller.signal, externalSignal]) : controller.signal
  const current = revision
  const binding = props.editor.bind(() => current !== revision ? '库存筛选已变更，请重新查找。' : undefined)
  if (!binding) return false
  loading.value = true
  message.value = ''
  if (!cursor) rows.value = []
  const target = scan ?? itemFilter.value
  const itemId = fefoItem ?? target?.itemId ?? (target?.type === 'item' ? target.id : undefined)
  const params = { placeId: place.value, itemId }
  const matches = (row: HoldingKey) => row.placeId === place.value
    && (target?.type !== 'lot' || row.lotId === target.id)
    && (target?.type !== 'unit' || row.unitId === target.id)
  try {
    let options: Source[]
    let more: string | null = null
    if (props.condition === 'damaged') {
      const result = await api<PageRows<Arrival>>(queryPath('/damage/pending', { ...params, cursor, limit: '20' }), { signal })
      options = await Promise.all(result.rows.filter(row => matches(row.key)).map(async row => {
        const [item, trace] = await Promise.all([api<ReceiptItem>(`/items/${row.key.itemId}`, { signal }), describe(row.key, signal)])
        return {
          ...row.key, remaining: row.remaining, arrivalId: row.arrivalDeltaId,
          baseUnit: row.baseUnit, expiry: 'none' as const, itemName: item.name, itemCode: item.code, trace,
        }
      }))
      more = result.nextCursor
    } else {
      if (!fefoItem && !props.asOf && props.mode !== 'loss') {
        const result = await api<PickerPage>(pickerPath({
          ...params, mode: props.mode, q: target ? undefined : query.value, cursor, limit: '20',
          lotId: target?.type === 'lot' ? target.id : undefined, unitId: target?.type === 'unit' ? target.id : undefined,
        }), { signal })
        options = await Promise.all(result.rows.flatMap(row => typeof row.key === 'string' || row.key.condition !== 'fit'
          || !matches(row.key) || row.remaining === null ? [] : [{
            ...row.key, itemName: row.item.name, itemCode: row.item.code, remaining: row.remaining, baseUnit: row.baseUnit,
          }]).map(async row => {
          const lot = row.lotId ? await api<{ code: string; last: string | null }>(`/lots/${row.lotId}`, { signal }) : null
          return {
            ...row, trace: lot?.code ?? await describe(row, signal),
            expiry: lot?.last && lot.last < siteInput(new Date().toISOString()).slice(0, 10) ? 'expired' : 'none',
          }
        }))
        more = result.nextCursor
      } else {
        const result = await api<PageRows<HoldingRow>>(
          fefoItem
            ? queryPath('/fefo', { ...params, asOf: props.asOf })
            : queryPath('/holdings', {
              ...params, q: target ? null : query.value, cursor, limit: '20', condition: 'fit', asOf: props.asOf,
              lotId: target?.type === 'lot' ? target.id : undefined, unitId: target?.type === 'unit' ? target.id : undefined,
            }),
          { signal },
        )
        options = await Promise.all(result.rows.filter(matches).slice(0, 20).map(async row => ({
          ...row, remaining: row.qty, trace: await describe(row, signal),
        })))
        more = result.nextCursor ?? null
      }
    }
    if (signal.aborted || !binding.valid()) return false
    rows.value = options
    next.value = more
    suggested.value = !!fefoItem
    if (!options.length) message.value = fefoItem ? '此库位没有可建议的未过期批次。' : '此页没有符合条件的库存。'
    return options.length > 0
  } catch (failure) {
    if (!signal.aborted && binding.valid()) {
      if (failure instanceof ApiError && failure.status === 401 && handleAccessError(failure)) return false
      message.value = failure instanceof ApiError ? errorMessage(failure) : '无法读取库存，请重试。'
    }
    return false
  } finally {
    if (request === controller) loading.value = false
    binding.finish()
  }
}

async function choose(row: Source) {
  if (loading.value || locked.value) return
  const revisionAtStart = revision
  const binding = props.editor.bind(() => revisionAtStart !== revision ? '库存筛选已变更，请重新选择。' : undefined)
  if (!binding) return
  const controller = request = new AbortController()
  loading.value = true
  message.value = ''
  try {
    const signal = controller.signal
    const [item, lot] = await Promise.all([
      api<ReceiptItem>(`/items/${row.itemId}`, { signal }),
      row.lotId ? api<{ last: string | null }>(`/lots/${row.lotId}`, { signal }) : null,
    ])
    if (binding.valid()) {
      if (item.retired) message.value = '此物品已停用。'
      else emit('select', row, item, lot?.last ?? null)
    }
  } catch (failure) {
    if (!controller.signal.aborted && binding.valid()) {
      if (failure instanceof ApiError && failure.status === 401 && handleAccessError(failure)) return
      message.value = failure instanceof ApiError ? errorMessage(failure) : '无法读取物品，请重试。'
    }
  } finally {
    if (request === controller) loading.value = false
    binding.finish()
  }
}

function scanSession() {
  const start = revision
  const binding = props.editor.bind(() => revision !== start ? '库位或筛选已变更，请重新扫码。' : undefined)
  if (!binding) return
  return {
    ...binding,
    async apply(match: ScanMatch, signal: AbortSignal) {
      if (!['item', 'lot', 'unit'].includes(match.type)) {
        message.value = '请选择物品、批次或单件编码。'
        return false
      }
      itemFilter.value = match
      return search(undefined, undefined, match, signal)
    },
  }
}
function find() {
  itemFilter.value = undefined
  void search()
}
</script>

<template>
  <section class="panel stack" aria-labelledby="source-title">
    <h2 id="source-title">查找来源库存</h2>
    <div class="fields">
      <div class="field">
        <label for="stock-place">来源库位</label>
        <select id="stock-place" v-model="place" class="touch" :disabled="locked">
          <option value="">请选择库位</option>
          <option v-for="option in places" :key="option.id" :value="option.id">{{ placeName(option) }}</option>
        </select>
      </div>
      <div v-if="allowDamaged" class="field">
        <label for="stock-condition">来源状态</label>
        <select id="stock-condition" class="touch" :value="condition" :disabled="locked"
          @change="emit('condition', ($event.target as HTMLSelectElement).value as HoldingKey['condition'])">
          <option v-for="(label, value) in conditions" :key="value" :value="value">{{ label }}</option>
        </select>
      </div>
      <FieldInput v-if="condition === 'fit'" id="stock-search" v-model="query" label="物品名称或编码" type="search" :disabled="locked"
        @keydown.enter.prevent="find" />
    </div>
    <UButton class="touch w-fit" type="button" :disabled="locked || loading || !place"
      :ui="{ base: 'hover:bg-[var(--brand-hover)]' }" @click="find">查找库存</UButton>
    <details v-if="place" class="stack">
      <summary class="touch cursor-pointer py-3">按编码查找库存</summary>
      <ScanLookup :disabled="locked || loading" :types="['item', 'lot', 'unit']" :begin="scanSession" />
    </details>
    <p v-if="message" role="status">{{ message }}</p>
    <p v-if="suggested">建议先发放最早到期的批次。您也可以重新查找并选择其他批次。</p>
    <ul v-if="rows.length" class="stack" aria-label="库存选择">
      <li v-for="row in rows" :key="row.arrivalId ?? [row.placeId, row.itemId, row.lotId, row.unitId].join(':')" class="panel stack">
        <p class="break-anywhere">{{ row.itemName }} · {{ row.itemCode }}<template v-if="row.trace"> · {{ row.trace }}</template></p>
        <p>
          {{ row.remaining }} {{ unitName(row.baseUnit) }}
          <template v-if="row.expiry !== 'none'"> · {{ expiries[row.expiry] }}</template>
          <template v-if="row.arrivalId"> · 损坏批段 {{ row.arrivalId }}</template>
        </p>
        <div class="actions">
          <UButton class="touch" type="button" variant="outline" :disabled="locked || loading" @click="choose(row)">加入明细</UButton>
          <UButton v-if="fefo && row.lotId && !suggested" class="touch" type="button" variant="ghost" :disabled="locked || loading"
            @click="search(undefined, row.itemId)">查看先到期批次</UButton>
        </div>
      </li>
    </ul>
    <UButton v-if="next" class="touch w-fit" type="button" variant="outline" :disabled="locked || loading" @click="search(next)">下一页库存</UButton>
  </section>
</template>
