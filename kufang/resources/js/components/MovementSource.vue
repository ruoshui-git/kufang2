<script setup lang="ts">
import { useEditorUnitName } from './editors/editorUnitName'
import UDrawer from '@nuxt/ui/components/Drawer.vue'
import UModal from '@nuxt/ui/components/Modal.vue'
import { useMediaQuery } from '@vueuse/core'
import { computed, onScopeDispose, ref, watch } from 'vue'
import EditorDisclosure from './editors/EditorDisclosure.vue'
import EditorSelect from './editors/EditorSelect.vue'
import OperatorPickerMenu from './editors/OperatorPickerMenu.vue'
import ScanLookup from './ScanLookup.vue'
import { placeName, queryPath } from '../admin'
import { ApiError, api, errorMessage, handleAccessError } from '../api'
import type { EditorAsync } from '../editorAsync'
import { pickerError, readPicker } from '../operatorPicker'
import type { PickerMode, PickerRow } from '../operatorPicker'
import { siteInput } from '../movement'
import { conditions, expiries } from '../locale'
import type { Arrival, MovementOptions, MovementSourceRow as Source } from '../movement'
import type { HoldingKey, HoldingRow, PageRows, ReceiptItem, ScanMatch } from '../wire'

const unitName = useEditorUnitName()

const props = defineProps<{
  places: MovementOptions['places']
  condition: HoldingKey['condition']
  allowDamaged: boolean
  mode: PickerMode | 'loss'
  fefo: boolean
  asOf: string | null
  editor: EditorAsync
  disabled?: boolean
  placeLabel?: string
}>()
const emit = defineEmits<{
  select: [row: Source, item: ReceiptItem, expiry: string | null]
  condition: [condition: HoldingKey['condition']]
}>()
const place = defineModel<string>('place', { required: true })
type SourceOption = PickerRow & { source: Source; detail: string }
const phone = useMediaQuery('(max-width: 1023px)')
const open = ref(false)
const candidate = ref<Source>()
const fefoItem = ref<string>()
const pickerMode = computed(() => props.mode === 'loss' ? 'issue' : props.mode)
const pickerErrorMessage = ref('')
let pickerSelection: AbortController | undefined
let pickerBinding: ReturnType<EditorAsync['bind']>
const rows = ref<Source[]>([])
const next = ref<string | null>(null)
const message = ref('')
const loading = ref(false)
const scanFilter = ref<ScanMatch>()
const locked = computed(() => props.disabled || props.editor.locked.value)
let revision = 0
let request: AbortController | undefined

function invalidate() {
  revision++
  const cancelled = loading.value
  request?.abort()
  rows.value = []
  next.value = null
  message.value = cancelled ? '库存筛选已变更，已取消查找。' : ''
  candidate.value = undefined
  fefoItem.value = undefined
  scanFilter.value = undefined
}
watch([place, () => props.condition, () => props.asOf], invalidate, { flush: 'sync' })
onScopeDispose(() => {
  invalidate()
  pickerBinding?.finish()
})

async function describe(value: HoldingKey, signal: AbortSignal) {
  if (value.lotId) return (await api<{ code: string }>(`/lots/${value.lotId}`, { signal })).code
  if (value.unitId) return (await api<{ assetTag: string }>(`/units/tracked/${value.unitId}`, { signal })).assetTag
  return ''
}

async function sourcePage(
  signal: AbortSignal, cursor: string | null, q: string, suggestion?: string, scan?: ScanMatch,
): Promise<{ rows: SourceOption[]; nextCursor: string | null }> {
  const placeId = place.value
  const itemId = suggestion ?? scan?.itemId ?? (scan?.type === 'item' ? scan.id : undefined)
  const matches = (row: HoldingKey) => row.placeId === placeId
    && (scan?.type !== 'lot' || row.lotId === scan.id)
    && (scan?.type !== 'unit' || row.unitId === scan.id)
  const filter = {
    placeId, itemId, cursor, limit: '20',
    lotId: scan?.type === 'lot' ? scan.id : undefined,
    unitId: scan?.type === 'unit' ? scan.id : undefined,
    q: scan ? undefined : q,
  }
  const historicalHolding = props.condition === 'fit' && (!!props.asOf || props.mode === 'loss')

  function option(source: Source, row?: PickerRow): SourceOption {
    const localPlace = props.places.find(value => value.id === source.placeId) ?? null
    return {
      key: source.arrivalId ?? {
        itemId: source.itemId, placeId: source.placeId, lotId: source.lotId,
        unitId: source.unitId, condition: source.condition,
      },
      item: row?.item ?? {
        id: source.itemId, name: source.itemName, code: source.itemCode,
        tracking: source.unitId ? 'serial' : source.lotId ? 'lot' : 'none',
      },
      place: row?.place ?? localPlace, baseUnit: source.baseUnit, entryUnits: row?.entryUnits ?? [],
      remaining: source.remaining, eligibility: row?.eligibility ?? 'direct', thumbnail: row?.thumbnail ?? null,
      source, detail: [source.trace, source.arrivalId && `损坏批段 ${source.arrivalId}`,
        source.expiry !== 'none' && expiries[source.expiry]].filter(Boolean).join(' · '),
    }
  }

  if (props.condition === 'damaged') {
    const page = await api<PageRows<Arrival>>(queryPath('/damage/pending', { placeId, itemId, cursor, limit: '20' }), { signal })
    const rows = await Promise.all(page.rows.filter(row => matches(row.key)).map(async row => {
      const [item, trace] = await Promise.all([api<ReceiptItem>(`/items/${row.key.itemId}`, { signal }), describe(row.key, signal)])
      const source = {
        ...row.key, remaining: row.remaining, arrivalId: row.arrivalDeltaId,
        baseUnit: row.baseUnit, expiry: 'none' as const, itemName: item.name, itemCode: item.code, trace,
      }
      return option(source)
    }))
    // The damage arrival endpoint has no text facet. Filter the returned page, preserving its cursor.
    const term = q.toLocaleLowerCase()
    return { ...page, rows: rows.filter(row => [row.item.name, row.item.code, row.detail].some(value => value.toLocaleLowerCase().includes(term))) }
  }

  if (suggestion || historicalHolding) {
    const page = await api<PageRows<HoldingRow>>(suggestion
      ? queryPath('/fefo', { placeId, itemId, asOf: props.asOf })
      : queryPath('/holdings', { ...filter, condition: 'fit', asOf: props.asOf }), { signal })
    return {
      rows: await Promise.all(page.rows.filter(matches).slice(0, 20).map(async row =>
        option({ ...row, remaining: row.qty, trace: await describe(row, signal) }))),
      nextCursor: page.nextCursor ?? null,
    }
  }

  const page = await readPicker({ ...filter, mode: pickerMode.value }, signal)
  const rows = await Promise.all(page.rows.map(async row => {
    const key = row.key
    if (typeof key === 'string' || row.remaining === null || !matches(key) || key.condition !== props.condition) return null
    const lot = key.lotId ? await api<{ code: string; last: string | null }>(`/lots/${key.lotId}`, { signal }) : null
    return option({
      ...key, itemName: row.item.name, itemCode: row.item.code, remaining: row.remaining, baseUnit: row.baseUnit,
      trace: lot?.code ?? await describe(key, signal),
      expiry: lot?.last && lot.last < siteInput(new Date().toISOString()).slice(0, 10) ? 'expired' : 'none',
    }, row)
  }))
  return { ...page, rows: rows.filter(row => row !== null) }
}

function loadPicker(q: string, cursor: string | null, signal: AbortSignal) {
  return sourcePage(signal, cursor, q, fefoItem.value)
}

function closePicker(value: boolean) {
  if (value) {
    if (open.value) return
    // Autosave can navigate to the saved draft. Wait until the picker closes.
    pickerBinding = props.editor.bind()
    open.value = !!pickerBinding
    return
  }
  open.value = false
  pickerBinding?.finish()
  pickerBinding = undefined
  pickerSelection?.abort()
  candidate.value = undefined
  fefoItem.value = undefined
  pickerErrorMessage.value = ''
}

function selectCandidate(option: SourceOption) {
  candidate.value = option.source
  pickerErrorMessage.value = ''
}

async function searchScan(cursor: string | null, match: ScanMatch, externalSignal?: AbortSignal) {
  if (locked.value || !place.value) return false
  request?.abort()
  const controller = request = new AbortController()
  const signal = externalSignal ? AbortSignal.any([controller.signal, externalSignal]) : controller.signal
  const current = revision
  const binding = props.editor.bind(() => current !== revision ? '库存筛选已变更，请重新扫码。' : undefined)
  if (!binding) return false
  loading.value = true
  message.value = ''
  rows.value = []
  try {
    const page = await sourcePage(signal, cursor, '', undefined, match)
    if (signal.aborted || !binding.valid()) return false
    rows.value = page.rows.map(({ source }) => source)
    next.value = page.nextCursor
    if (!rows.value.length) message.value = '此页没有符合条件的库存。'
    return rows.value.length > 0
  } catch (failure) {
    if (!signal.aborted && binding.valid()) message.value = pickerError(failure)
    return false
  } finally {
    if (request === controller) loading.value = false
    binding.finish()
  }
}

async function choose(row: Source, fromPicker = false) {
  if (loading.value || locked.value) return
  const revisionAtStart = revision
  const binding = props.editor.bind(() => revisionAtStart !== revision ? '库存筛选已变更，请重新选择。' : undefined)
  if (!binding) return
  const controller = request = new AbortController()
  if (fromPicker) pickerSelection = controller
  loading.value = true
  const targetMessage = fromPicker ? pickerErrorMessage : message
  targetMessage.value = ''
  try {
    const signal = controller.signal
    const [item, lot] = await Promise.all([
      api<ReceiptItem>(`/items/${row.itemId}`, { signal }),
      row.lotId ? api<{ last: string | null }>(`/lots/${row.lotId}`, { signal }) : null,
    ])
    if (!signal.aborted && binding.valid()) {
      if (item.retired) targetMessage.value = '此物品已停用。'
      else {
        emit('select', row, item, lot?.last ?? null)
        if (fromPicker) closePicker(false)
      }
    }
  } catch (failure) {
    if (!controller.signal.aborted && binding.valid()) {
      if (failure instanceof ApiError && failure.status === 401 && handleAccessError(failure)) return
      targetMessage.value = failure instanceof ApiError ? errorMessage(failure) : '无法读取物品，请重试。'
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
      scanFilter.value = match
      return searchScan(null, match, signal)
    },
  }
}
</script>

<template>
  <section class="stack grid-cols-1" aria-labelledby="source-title">
    <h2 id="source-title">操作物资</h2>
    <div class="fields">
      <EditorSelect id="stock-place" v-model="place" :label="placeLabel ?? '来源库位'" :disabled="locked" placeholder="请选择库位"
        :items="places.map(option => ({ value: option.id, label: placeName(option) }))" />
      <EditorSelect v-if="allowDamaged" id="stock-condition" :model-value="condition" label="来源状态" :disabled="locked"
        :items="[{ value: 'fit', label: conditions.fit }, { value: 'damaged', label: conditions.damaged }]"
        @update:model-value="emit('condition', $event)" />
    </div>
    <component :is="phone ? UDrawer : UModal" :open="open" title="选择来源库存" description="按物品名称或编码选择库存明细。"
      :ui="{
        overlay: 'z-[var(--layer-overlay)]',
        ...(phone ? {
          content: 'z-[var(--layer-overlay)] w-dvw max-w-full h-[calc(100dvh-env(safe-area-inset-top))]',
          container: 'min-h-0 min-w-0 flex-1 overflow-hidden', body: 'stack min-h-0 content-start overflow-auto',
          footer: 'relative z-10 shrink-0 flex-row justify-end bg-default pb-[env(safe-area-inset-bottom)]',
        } : { content: 'z-[var(--layer-overlay)]', body: 'stack' }),
      }"
      @update:open="closePicker">
      <UButton class="touch w-fit" type="button" color="neutral" variant="outline" icon="i-lucide-package-plus"
        :disabled="locked || loading || !place">添加物品</UButton>
      <template #body>
        <p v-if="fefoItem" class="muted">建议先发放最早到期的批次。</p>
        <OperatorPickerMenu v-if="open" :key="fefoItem ?? 'sources'" :mode="pickerMode" :place-id="place" :load="loadPicker"
          :disabled="locked || loading" @select="selectCandidate" />
        <UAlert v-if="pickerErrorMessage" color="warning" :title="pickerErrorMessage" />
        <div v-if="candidate" class="panel stack" aria-label="已选来源">
          <p class="break-anywhere">{{ candidate.itemName }} · {{ candidate.trace || candidate.itemCode }} · {{ candidate.remaining }} {{ unitName(candidate.baseUnit) }}</p>
          <UButton v-if="fefo && candidate.lotId && !fefoItem" class="touch w-fit" type="button" variant="ghost"
            :disabled="loading" @click="fefoItem = candidate.itemId; candidate = undefined">查看先到期批次</UButton>
        </div>
        <UButton v-if="fefoItem" class="touch w-fit" type="button" variant="ghost" @click="fefoItem = undefined; candidate = undefined">返回库存选择</UButton>
      </template>
      <template #footer>
        <UButton class="touch" type="button" color="neutral" variant="outline" @click="closePicker(false)">取消</UButton>
        <UButton class="touch" type="button" :disabled="locked || loading || !candidate"
          @click="candidate && choose(candidate, true)">加入明细</UButton>
      </template>
    </component>
    <EditorDisclosure v-if="place" label="扫码添加">
      <ScanLookup :disabled="locked || loading" :types="['item', 'lot', 'unit']" :begin="scanSession" />
    </EditorDisclosure>
    <p v-if="message" role="status">{{ message }}</p>
    <ul v-if="rows.length" class="stack" aria-label="扫码库存选择">
      <li v-for="row in rows" :key="row.arrivalId ?? [row.placeId, row.itemId, row.lotId, row.unitId].join(':')" class="panel stack">
        <p class="break-anywhere">{{ row.itemName }} · {{ row.itemCode }}<template v-if="row.trace"> · {{ row.trace }}</template></p>
        <p>
          {{ row.remaining }} {{ unitName(row.baseUnit) }}
          <template v-if="row.expiry !== 'none'"> · {{ expiries[row.expiry] }}</template>
          <template v-if="row.arrivalId"> · 损坏批段 {{ row.arrivalId }}</template>
        </p>
        <div class="actions">
          <UButton class="touch" type="button" variant="outline" :disabled="locked || loading" @click="choose(row)">加入明细</UButton>
          <UButton v-if="fefo && row.lotId" class="touch" type="button" variant="ghost" :disabled="locked || loading"
            @click="fefoItem = row.itemId; closePicker(true)">查看先到期批次</UButton>
        </div>
      </li>
    </ul>
    <UButton v-if="next && scanFilter" class="touch w-fit" type="button" variant="outline" :disabled="locked || loading"
      @click="searchScan(next, scanFilter)">下一页库存</UButton>
  </section>
</template>
