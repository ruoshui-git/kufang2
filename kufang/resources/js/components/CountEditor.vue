<script setup lang="ts">
import BrowseCover from './browse/BrowseCover.vue'
import type { Cover } from './media/itemImageViewer'
import { useEditorUnitName } from './editors/editorUnitName'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import EditorActions from './editors/EditorActions.vue'
import EditorDisclosure from './editors/EditorDisclosure.vue'
import EditorSelect from './editors/EditorSelect.vue'
import FieldInput from './editors/EditorText.vue'
import LoanCountTime from './LoanCountTime.vue'
import ScanLookup from './ScanLookup.vue'
import CountDamageSources from './CountDamageSources.vue'
import { readPickerHoldings } from '../operatorPicker'
import { placeName, queryPath } from '../admin'
import { ApiError, api, errorMessage, handleAccessError } from '../api'
import { conditions, siteTime } from '../locale'
import { editorTime, effectiveTime, holdingIdentity, holdingKey, quantityLessThan, useEditorPage, validQuantity } from '../loanCount'
import type { EditorHolding, LoanCountOptions, LoanCountWorkflow } from '../loanCount'
import type { ScanSession } from '../editorAsync'
import type { CountDraftInput, Display, HoldingKey, PageRows, ReceiptItem, ScanMatch } from '../wire'

const unitName = useEditorUnitName()

const { workflow, options, display } = defineProps<{ workflow: LoanCountWorkflow; options: LoanCountOptions; display?: Display }>()
type Observation = CountDraftInput['observations'][number]
type Recovery = { civil: string; offset: string; started: boolean; drafts: Observation[]; findings: EditorHolding[] }
const original = workflow.input.value as CountDraftInput
const requestedRenewal = new URLSearchParams(window.location.search).get('renewVersion')
const canRenew = computed(() => workflow.canConfirm.value && requestedRenewal !== null
  && requestedRenewal === String(workflow.saved.value?.version))
const local = workflow.local.value as Recovery | undefined
const time = editorTime(original.observedAt)
const civil = ref(local?.civil ?? time.civil)
const offset = ref(local?.offset ?? time.offset)
const placeIds = ref([...original.placeIds])
const started = ref(local?.started ?? placeIds.value.length > 0)
const after = computed(() => effectiveTime(civil.value, offset.value, original.observedAt))
const edits = ref(new Map((local?.drafts ?? original.observations).map(row => [holdingIdentity(row.key), row])))
const findings = ref(local?.findings ?? [])
const details = ref(new Map<string, EditorHolding>())
const findingPlace = ref(placeIds.value[0] ?? '')
const findingCondition = ref<HoldingKey['condition']>('fit')
const found = ref<{ key: HoldingKey; item: ReceiptItem; trace: ScanMatch }>()
const foundMessage = ref('')
const selectedPlace = ref('')
const q = ref('')
const size = ref('50')
const scan = ref<Partial<Record<'placeId' | 'itemId' | 'unitId' | 'lotId', string>>>({})
const selectedRows = computed(() => [...edits.value.values()].filter(row => row.qty !== ''))
const { locked, blocking } = workflow.editor
const baselineTime = ref<string>()
const { page, busy, message, load } = useEditorPage<EditorHolding & { thumbnail?: Cover | null }>('/operator/picker', () => ({
  mode: 'count', placeIds: placeIds.value.join(','), placeId: selectedPlace.value,
  observedAt: after.value, q: q.value, limit: size.value, ...scan.value,
}), workflow.editor, {
  async read(url, signal) {
    const result = await readPickerHoldings(url, signal)
    if (!signal.aborted) baselineTime.value = result.observedAt
    return result
  },
})
const visibleRows = computed<(EditorHolding & { thumbnail?: Cover | null })[]>(() => [...page.value.rows, ...findings.value.filter(row =>
  !page.value.rows.some(current => holdingIdentity(current) === holdingIdentity(row)))])
watch(page, () => {
  for (const row of page.value.rows) details.value.set(holdingIdentity(row), row)
})
const canSave = computed(() => started.value && after.value !== undefined && selectedRows.value.length > 0
  && [...edits.value.values()].every(row => row.qty !== '' || !row.reason)
  && selectedRows.value.every(row => validQuantity(row.qty, true) && (!row.key.unitId || Number(row.qty) <= 1)
    && (row.damageFrom ?? []).every(use => validQuantity(use.qty))))
const canStart = computed(() => placeIds.value.length > 0 && after.value !== undefined)

function buffer() {
  const observations = selectedRows.value.map(row => ({ ...row, damageFrom: (row.damageFrom ?? []).filter(source => source.qty !== '') }))
  workflow.update({ placeIds: [...placeIds.value].sort(), observedAt: after.value ?? null, observations },
    { valid: canSave.value, local: { civil: civil.value, offset: offset.value, started: started.value,
      drafts: [...edits.value.values()], findings: findings.value } })
}
watch([civil, offset], buffer)
function choose(place: string) {
  placeIds.value = placeIds.value.includes(place) ? placeIds.value.filter(id => id !== place) : [...placeIds.value, place]
  buffer()
}
function start() {
  if (!canStart.value) return
  started.value = true
  findingPlace.value = placeIds.value[0] ?? ''
  buffer()
  void load()
}
function edit(key: HoldingKey, input: Partial<Observation>) {
  const id = holdingIdentity(key)
  const row = { ...edits.value.get(id) ?? { key: holdingKey(key), qty: '', reason: null, damageFrom: [] }, ...input }
  const baseline = details.value.get(id)?.qty
  if (input.qty === '' || input.qty !== undefined && baseline !== undefined && validQuantity(input.qty, true) && !quantityLessThan(input.qty, baseline)) {
    row.damageFrom = []
  }
  if (row.qty === '' && !row.reason) edits.value.delete(id)
  else edits.value.set(id, row)
  buffer()
}

async function search() {
  scan.value = {}
  await load()
}
function locate(): ScanSession | undefined {
  const filter = JSON.stringify([q.value, selectedPlace.value, size.value, scan.value])
  const binding = workflow.editor.bind(() => filter === JSON.stringify([q.value, selectedPlace.value, size.value, scan.value])
    ? undefined : '筛选条件已变更，请重新扫描。')
  if (!binding) return
  return { ...binding, apply: async match => {
    const field = { item: 'itemId', place: 'placeId', lot: 'lotId', unit: 'unitId' } as const
    if (match.type === 'place' && !placeIds.value.includes(match.id)) return false
    q.value = ''
    selectedPlace.value = ''
    scan.value = { [field[match.type]]: match.id }
    await load()
    await nextTick()
    const matches = visibleRows.value.filter(row => row[field[match.type]] === match.id)
    if (matches.length === 1) document.getElementById(`count-edit-${matches[0]!.holdingId}`)?.focus()
    return matches.length > 0
  } }
}
function find(): ScanSession | undefined {
  const place = findingPlace.value
  const condition = findingCondition.value
  const binding = workflow.editor.bind(() => place === findingPlace.value && condition === findingCondition.value
    ? undefined : '发现物品的库位或状态已变更，请重新扫描。')
  if (!binding) return
  found.value = undefined
  foundMessage.value = ''
  return { ...binding, apply: async (match, signal) => {
    const itemId = match.type === 'item' ? match.id : match.itemId
    if (!itemId) return false
    const item = await api<ReceiptItem>(`/items/${itemId}`, { signal })
    if (!binding.valid()) return false
    const trace = { none: 'item', lot: 'lot', serial: 'unit' } as const
    if (match.type !== trace[item.tracking]) {
      foundMessage.value = '请扫描此物品的批次或单件编码。'
      return false
    }
    const key = { placeId: place, itemId, condition, lotId: match.type === 'lot' ? match.id : null,
      unitId: match.type === 'unit' ? match.id : null }
    found.value = { key, item, trace: match }
    return true
  } }
}
watch([findingPlace, findingCondition], () => { found.value = undefined })
async function addFinding() {
  const candidate = found.value
  if (!candidate || locked.value) return
  const { key, item, trace } = candidate
  const identity = holdingIdentity(key)
  const binding = workflow.editor.bind(() => found.value === candidate ? undefined : '发现物品已变更，请重新扫描。')
  if (!binding) return
  try {
    const current = await api<PageRows<EditorHolding>>(queryPath('/counts/holdings', {
      placeIds: placeIds.value.join(','), placeId: key.placeId, itemId: key.itemId,
      lotId: key.lotId, unitId: key.unitId, observedAt: after.value,
    }))
    if (!binding.valid()) return
    const known = current.rows.find(row => holdingIdentity(row) === identity)
    if (known) {
      selectedPlace.value = key.placeId
      scan.value = { itemId: key.itemId }
      q.value = ''
      await load()
    } else if (!findings.value.some(row => holdingIdentity(row) === identity)) {
      const row: EditorHolding = { ...key, holdingId: crypto.randomUUID(), qty: '0', baseUnit: item.baseUnit,
        itemName: item.name, itemCode: item.code, expiry: 'none', lotCode: key.lotId ? trace.code : null, assetTag: key.unitId ? trace.code : null }
      findings.value.push(row)
      details.value.set(identity, row)
      buffer()
    }
  } catch (failure) {
    const error = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
    if (error.status === 401 && handleAccessError(error)) return
    if (!binding.valid()) return
    foundMessage.value = errorMessage(error)
    return
  } finally {
    binding.finish()
  }
  found.value = undefined
  await nextTick()
  const row = visibleRows.value.find(entry => holdingIdentity(entry) === identity)
  if (row) document.getElementById(`count-edit-${row.holdingId}`)?.focus()
}
function observationLabel(key: HoldingKey) {
  const row = details.value.get(holdingIdentity(key))
  const name = row?.itemName ?? display?.items[key.itemId]?.name ?? '已记录物品'
  const trace = row?.assetTag ?? row?.lotCode ?? (key.unitId ? display?.units[key.unitId] : key.lotId ? display?.lots[key.lotId] : null)
  return trace ? `${name} · ${trace}` : name
}
function location(key: HoldingKey) {
  return placeName(options.places.find(place => place.id === key.placeId) ?? display?.places[key.placeId])
}
async function renew() {
  if (!canRenew.value) return
  await workflow.editor.run(async navigate => {
    if (await workflow.persist()) navigate(`/drafts/${workflow.id.value}`, true)
  })
}
async function review() {
  const result = await workflow.review()
  if (result && 'countId' in result) {
    await workflow.editor.run(async navigate => { navigate(`/counts/${result.countId}`) })
  }
}
onMounted(() => {
  for (const row of findings.value) details.value.set(holdingIdentity(row), row)
  if (started.value) void load()
  if (local) buffer()
})
</script>

<template>
  <fieldset class="stack" :disabled="locked">
    <section v-if="!started" class="panel stack">
      <h2>设置盘点范围</h2>
      <UEmpty v-if="!options.places.length" title="当前没有可盘点的库位" />
      <ul class="stack" aria-label="盘点库位">
        <li v-for="place in options.places" :key="place.id">
          <UCheckbox :model-value="placeIds.includes(place.id)" :label="placeName(place)" :disabled="locked"
            :ui="{ root: 'touch items-center' }" @update:model-value="choose(place.id)" />
        </li>
      </ul>
      <LoanCountTime v-model:civil="civil" v-model:offset="offset" label="盘点时间" :disabled="locked"
        automatic-label="生成审核时自动记录盘点时间。" />
      <UButton class="touch w-fit" type="button" :disabled="!canStart" @click="start">开始盘点</UButton>
    </section>
    <template v-else>
      <section class="panel stack">
        <h2>本次盘点范围</h2>
        <p>{{ placeIds.map(id => placeName(options.places.find(place => place.id === id))).join('、') }}</p>
        <p>{{ civil || '生成审核时确定盘点时间' }}</p>
        <p v-if="baselineTime">账面基准 <time :datetime="baselineTime">{{ siteTime(baselineTime) }}</time></p>
        <p>仅把已填写的数量交给审核。留空表示未盘点，输入 0 表示实盘为零。</p>
      </section>
      <section class="panel stack">
        <h2>筛选盘点明细</h2>
        <div class="fields">
          <FieldInput id="count-filter" v-model="q" label="物品编码或名称" type="search" @keydown.enter.prevent="search" />
          <EditorSelect id="count-place" v-model="selectedPlace" label="显示库位" :disabled="locked"
            :items="[{ value: '', label: '所有选定库位' },
              ...placeIds.map(value => ({ value, label: placeName(options.places.find(place => place.id === value)) }))]"
            @update:model-value="search" />
          <EditorSelect id="count-page-size" v-model="size" label="每页明细" :disabled="locked"
            :items="['10', '25', '50'].map(value => ({ value, label: value }))" @update:model-value="search" />
        </div>
        <UButton class="touch w-fit" type="button" color="neutral" variant="outline" :disabled="busy" @click="search">筛选盘点</UButton>
        <p v-if="message" role="status">{{ message }}</p>
      </section>
      <EditorDisclosure label="扫描定位盘点明细">
        <ScanLookup :disabled="locked" :begin="locate" />
      </EditorDisclosure>
      <EditorDisclosure label="添加零账面发现">
        <div class="fields">
          <EditorSelect id="finding-place" v-model="findingPlace" label="发现库位" :disabled="locked"
            :items="placeIds.map(value => ({ value, label: placeName(options.places.find(place => place.id === value)) }))" />
          <EditorSelect id="finding-condition" v-model="findingCondition" label="发现状态" :disabled="locked"
            :items="[{ value: 'fit', label: conditions.fit }, { value: 'damaged', label: conditions.damaged }]" />
        </div>
        <ScanLookup :disabled="locked" :begin="find" />
        <p v-if="foundMessage" role="status">{{ foundMessage }}</p>
        <UButton v-if="found" class="touch w-fit" type="button" @click="addFinding">添加发现 {{ found.item.name }}</UButton>
      </EditorDisclosure>
      <ul class="stack" aria-label="盘点录入明细">
        <li v-for="row in visibleRows" :key="holdingIdentity(row)" class="panel stack">
          <div class="flex items-center gap-2">
            <BrowseCover v-if="row.thumbnail" :cover="row.thumbnail" :name="row.itemName" :place-id="row.placeId" class="shrink-0" />
            <h3>{{ observationLabel(row) }}</h3>
          </div>
          <p>{{ row.itemCode }} · {{ location(row) }} · {{ conditions[row.condition] }}</p>
          <p>账面 {{ row.qty }} {{ unitName(row.baseUnit) }}</p>
          <div class="fields">
            <FieldInput :id="`count-edit-${row.holdingId}`" :model-value="edits.get(holdingIdentity(row))?.qty ?? ''"
              :label="`${row.itemName}实盘数量`" inputmode="decimal" @update:model-value="edit(row, { qty: $event })" />
            <FieldInput :id="`count-reason-${row.holdingId}`" :model-value="edits.get(holdingIdentity(row))?.reason ?? ''"
              :label="`${row.itemName}盘点原因`" @update:model-value="edit(row, { reason: $event || null })" />
          </div>
          <CountDamageSources v-if="row.condition === 'damaged' && quantityLessThan(edits.get(holdingIdentity(row))?.qty ?? '', row.qty)"
            :holding="holdingKey(row)" :editor="workflow.editor" :sources="edits.get(holdingIdentity(row))?.damageFrom ?? []"
            @update="edit(row, { damageFrom: $event })" />
        </li>
      </ul>
      <UButton v-if="page.nextCursor" class="touch w-fit" type="button" color="neutral" variant="outline"
        :disabled="busy" @click="load(page.nextCursor)">下一页库存</UButton>
      <section class="panel stack">
        <h2>已录入 {{ selectedRows.length }} 项</h2>
        <ul class="stack" aria-label="已录入盘点数量">
          <li v-for="(row, index) in selectedRows" :key="holdingIdentity(row.key)" class="stack">
            <p>{{ observationLabel(row.key) }} · {{ location(row.key) }} · {{ row.qty }}</p>
            <div v-if="!visibleRows.some(visible => holdingIdentity(visible) === holdingIdentity(row.key))" class="fields">
              <FieldInput :id="`count-saved-qty-${index}`" :model-value="row.qty" :label="`${observationLabel(row.key)}已录数量`"
                inputmode="decimal" @update:model-value="edit(row.key, { qty: $event })" />
              <FieldInput :id="`count-saved-reason-${index}`" :model-value="row.reason ?? ''" :label="`${observationLabel(row.key)}已录原因`"
                @update:model-value="edit(row.key, { reason: $event || null })" />
            </div>
            <UButton class="touch w-fit" type="button" color="neutral" variant="outline" @click="edit(row.key, { qty: '', reason: null })">
              清除 {{ observationLabel(row.key) }}实盘
            </UButton>
          </li>
        </ul>
      </section>
      <EditorActions :count="selectedRows.length">
        <UButton class="touch" type="button" color="neutral" variant="outline"
          :disabled="!canSave || !workflow.dirty.value || !!blocking" @click="workflow.save">保存盘点草稿</UButton>
        <UButton v-if="canRenew" class="touch" type="button" :disabled="!!blocking" @click="renew">保存新版本以重新审核</UButton>
        <UButton v-else class="touch" type="button" :disabled="!workflow.canConfirm.value || !!blocking" @click="review">生成盘点审核</UButton>
        <slot name="actions" />
      </EditorActions>
    </template>
  </fieldset>
</template>
