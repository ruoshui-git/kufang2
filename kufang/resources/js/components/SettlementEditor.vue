<script setup lang="ts">
import { usePage } from '@inertiajs/vue3'
import { computed, onMounted, onScopeDispose, ref, watch } from 'vue'
import StagePickerReview from './editors/StagePickerReview.vue'
import EditorActions from './editors/EditorActions.vue'
import EditorSelect from './editors/EditorSelect.vue'
import FieldInput from './editors/EditorText.vue'
import LoanCountTime from './LoanCountTime.vue'
import type { StageHandoff } from './browse/stageSelection'
import { pickerError, readPicker, useStagedOptions } from '../operatorPicker'
import { placeName, queryPath } from '../admin'
import { api, ApiError, handleAccessError } from '../api'
import { useEditorUnitName } from './editors/editorUnitName'
import { editorTime, effectiveTime, quantityLessThan, settlementOutcomes, useEditorPage, validQuantity } from '../loanCount'
import type { LoanAllocationOption, LoanCountOptions, LoanCountWorkflow } from '../loanCount'
import type { PageRows, SettlementInput } from '../wire'

const unitName = useEditorUnitName()

const { workflow, options, stage } = defineProps<{ workflow: LoanCountWorkflow; options: LoanCountOptions; stage?: StageHandoff | null }>()
type Line = SettlementInput['lines'][number]
type Row = { key: string; id: string; line?: Line; option?: LoanAllocationOption; message?: string; loading?: boolean }
type Recovery = { civil: string; offset: string; selected: { id: string; line?: Line }[] }
const original = workflow.input.value as SettlementInput
const local = workflow.local.value as Recovery | undefined
const initial = editorTime(original.effectiveAt)
const civil = ref(local?.civil ?? initial.civil)
const offset = ref(local?.offset ?? initial.offset)
const selections = local?.selected ?? original.lines.map(line => ({ id: line.loanAllocationId, line }))
const rows = ref<Row[]>(selections.map(row => ({ ...row, key: crypto.randomUUID() })))
const seeded = !workflow.saved.value && !local && selections.length > 0
const after = computed(() => effectiveTime(civil.value, offset.value, original.effectiveAt))
const { locked, blocking } = workflow.editor
const q = ref('')
const placeId = ref('')
const lookups = new Map<string, (message?: string) => void>()
type Candidate = Pick<LoanAllocationOption, 'id' | 'memberName' | 'itemName' | 'assetTag' | 'lotCode' | 'origin'>
const inertiaPage = usePage()
const { page, busy, message, load } = useEditorPage<Candidate>('',
  () => ({ q: q.value.trim(), placeId: placeId.value }), workflow.editor, {
    async read(query, signal) {
      if (!new URLSearchParams(query).has('q')) return api<PageRows<Candidate>>(`/loans/eligible${query}`, { signal })

      const headers = new Headers({
        Accept: 'application/json',
        'X-Inertia': 'true',
        'X-Inertia-Partial-Component': inertiaPage.component,
        'X-Inertia-Partial-Data': 'settlementCandidates',
      })
      if (inertiaPage.version) headers.set('X-Inertia-Version', inertiaPage.version)
      // Read from the current editor after the first save replaces its URL.
      const response = await fetch(`${window.location.pathname}${query}`, {
        headers, signal, credentials: 'same-origin', cache: 'no-store', redirect: 'error',
      })
      if (response.status === 409) {
        const location = response.headers.get('X-Inertia-Location')
        if (location === '/login') throw new ApiError(401, 'UNAUTHENTICATED')
        if (location && !signal.aborted) window.location.reload()
      }
      const payload = await response.json().catch(() => null)
      if (!response.ok) throw new ApiError(response.status, payload?.error?.code ?? 'REQUEST_FAILED', payload?.error?.field)
      const candidates: PageRows<Candidate> | undefined = payload?.props?.settlementCandidates
      if (!candidates) throw new ApiError(502, 'RESPONSE_UNREADABLE')
      return candidates
    },
  })
const staged = useStagedOptions(stage ?? null, () => true, async (choice, signal) => {
  if (typeof choice.key !== 'string') throw new ApiError(502, 'RESPONSE_UNREADABLE')
  return readAllocation(choice.key, signal)
}, allocations => {
  for (const option of allocations) rows.value.push({
    id: option.id, key: crypto.randomUUID(), option, line: allocationLine(option, null),
  })
  buffer()
})
const disabled = computed(() => locked.value || staged.busy.value)
const lines = computed(() => rows.value.flatMap(row => row.line ? [row.line] : []))
const valid = computed(() => after.value !== undefined && lines.value.length > 0 && lines.value.length === rows.value.length
    && rows.value.every(row => row.option?.eligible && row.line?.memberId === row.option.memberId
      && row.line.lotId === row.option.lotId && row.line.unitId === row.option.unitId
      && !quantityLessThan(row.option.remaining, row.line.qty))
    && lines.value.every(line => validQuantity(line.qty) && (!line.unitId || Number(line.qty) === 1)
      && (line.outcome === 'lost' || !!line.to)))

function buffer() {
  workflow.update({ ...original, effectiveAt: after.value ?? null, lines: lines.value }, {
    valid: valid.value, local: { civil: civil.value, offset: offset.value, selected: rows.value.map(({ id, line }) => ({ id, line })) },
  })
}
watch([civil, offset], buffer)

function save() {
  buffer()
  return workflow.save()
}

async function readNativeAllocation(id: string, signal: AbortSignal) {
  const response = await api<PageRows<LoanAllocationOption>>(queryPath('/loans/eligible', { allocationId: id }), { signal })
  return response.rows[0]
}

async function readAllocation(id: string, signal: AbortSignal) {
  const option = await readNativeAllocation(id, signal)
  if (!option?.eligible) throw new ApiError(409, 'PICKER_UNAVAILABLE')
  if (option.activity) {
    try {
      const { activity } = await api<{ activity: NonNullable<LoanAllocationOption['activity']> }>(
        `/operator/activities/${option.activity.id}`, { signal },
      )
      return { ...option, activity }
    } catch (failure) {
      if (signal.aborted || failure instanceof ApiError && failure.status === 401) throw failure
      // The activity caption is optional even when the native allocation remains eligible.
      return { ...option, activity: null }
    }
  }
  return option
}

function allocationLine(option: LoanAllocationOption, destination: string | null): Line {
  return {
    loanAllocationId: option.id, memberId: option.memberId, lotId: option.lotId, unitId: option.unitId,
    outcome: 'returned', qty: option.remaining, to: destination,
  }
}

async function resolve(row: Row, bufferWhenLoaded = true) {
  const controller = new AbortController()
  const binding = workflow.editor.bind(() => rows.value.some(existing => existing.key === row.key)
    ? undefined : '此借用明细已移除。', { abort: () => controller.abort() })
  if (!binding) return
  lookups.set(row.key, binding.cancel)
  row.loading = true
  row.message = undefined
  try {
    const { signal } = controller
    const current = await readPicker({ mode: 'settle', allocationId: row.id }, signal)
    if (!current.rows.length) throw new ApiError(409, 'PICKER_UNAVAILABLE')
    const option = await readAllocation(row.id, signal)
    if (!binding.valid()) return
    row.option = option
    if (!row.line) row.line = allocationLine(option, options.places.some(place => place.id === option.origin.id) ? option.origin.id : null)
  } catch (failure) {
    if (failure instanceof ApiError && failure.status === 401 && handleAccessError(failure)) return
    if (!binding.valid()) return
    row.option = undefined
    row.message = pickerError(failure)
  } finally {
    row.loading = false
    lookups.delete(row.key)
    binding.finish()
    if ((bufferWhenLoaded || workflow.dirty.value) && rows.value.some(existing => existing.key === row.key)) buffer()
  }
}

function choose(id: string) {
  if (locked.value || rows.value.length >= 1000) return
  rows.value.push({ id, key: crypto.randomUUID() })
  const row = rows.value.at(-1)!
  buffer()
  void resolve(row)
}
function remove(row: Row) {
  rows.value = rows.value.filter(candidate => candidate.key !== row.key)
  lookups.get(row.key)?.('已取消已移除明细的查找。')
  buffer()
}
function updateOutcome(row: Row) {
  if (!row.line) return
  if (row.line.outcome === 'lost') row.line.to = null
  else if (!row.line.to) {
    const origin = row.option?.origin.id
    if (options.places.some(place => place.id === origin)) row.line.to = origin ?? null
  }
  buffer()
}
onMounted(() => {
  for (const row of rows.value) void resolve(row, !seeded)
  const selected = new URLSearchParams(window.location.search).get('allocation')
  if (!rows.value.length && selected && /^[0-9a-f-]{36}$/.test(selected)) choose(selected)
  void load()
})
onScopeDispose(() => { for (const cancel of lookups.values()) cancel() })
</script>

<template>
  <StagePickerReview :busy="staged.busy.value" :message="staged.message.value" :count="staged.resolved.value.length"
        @accept="staged.accept" @cancel="staged.cancel" />
  <fieldset class="stack" :disabled="disabled">
    <LoanCountTime v-model:civil="civil" v-model:offset="offset" label="结算时间" :disabled="disabled" :editor="workflow.editor" />
    <section class="panel stack">
      <h2>查找待结算明细</h2>
      <div class="fields">
        <FieldInput id="settlement-search" v-model="q" label="借用人、活动或物品" type="search" @keydown.enter.prevent="load()" />
        <EditorSelect id="settlement-origin" v-model="placeId" label="原库位" :disabled="disabled" :editor="workflow.editor"
          :items="[{ value: '', label: '所有库位' }, ...options.places.map(place => ({ value: place.id, label: placeName(place) }))]"
          @update:model-value="load()" />
      </div>
      <UButton class="touch w-fit" type="button" color="neutral" variant="outline" :disabled="busy" @click="load()">查找借用明细</UButton>
      <p v-if="message" role="status">{{ message }}</p>
      <ul class="stack" aria-label="可结算明细">
        <li v-for="row in page.rows" :key="row.id" class="actions">
          <UButton class="touch break-anywhere" type="button" color="neutral" variant="outline"
            :disabled="rows.some(selected => selected.id === row.id)" @click="choose(row.id)">
            选择 {{ row.memberName }} · {{ row.itemName }} · {{ row.assetTag ?? row.lotCode ?? placeName(row.origin) }}
          </UButton>
        </li>
      </ul>
      <UButton v-if="page.nextCursor" class="touch w-fit" type="button" color="neutral" variant="outline" :disabled="busy"
        @click="load(page.nextCursor)">下一页借用明细</UButton>
    </section>
    <section class="stack">
      <h2>选定结算明细</h2>
      <ol class="stack" aria-label="已选结算明细">
        <li v-for="(row, index) in rows" :key="row.key" class="panel stack">
          <h3>第 {{ index + 1 }} 项<span v-if="row.option"> · {{ row.option.memberName }} · {{ row.option.itemName }}</span></h3>
          <p v-if="row.loading" role="status">正在载入借用明细…</p>
          <p v-if="row.message" role="status">{{ row.message }}</p>
          <template v-if="row.option">
            <dl class="details">
              <dt>原活动</dt><dd>{{ row.option.activity?.label ?? '—' }}</dd>
              <dt>原库位</dt><dd>{{ placeName(row.option.origin) }}</dd>
              <template v-if="row.option.assetTag"><dt>单件编号</dt><dd>{{ row.option.assetTag }}</dd></template>
              <template v-if="row.option.lotCode"><dt>批次</dt><dd>{{ row.option.lotCode }}</dd></template>
              <dt>待结算</dt><dd>{{ row.option.remaining }} {{ unitName(row.option.baseUnit) }}</dd>
            </dl>
            <a v-if="row.option.checkoutId" class="touch text-link" :href="`/loans/${row.option.checkoutId}`">查看原借出记录</a>
          </template>
          <div v-if="row.line && row.option?.eligible" class="fields">
            <FieldInput :id="`settlement-quantity-${row.key}`" v-model="row.line.qty" :label="`第 ${index + 1} 项结算数量`"
              inputmode="decimal" :disabled="!!row.line.unitId" @update:model-value="buffer" />
            <EditorSelect :id="`settlement-outcome-${row.key}`" v-model="row.line.outcome"
              label="结算结果" :disabled="disabled" :editor="workflow.editor"
              :items="[{ value: 'returned', label: settlementOutcomes.returned }, { value: 'damaged', label: settlementOutcomes.damaged }, { value: 'lost', label: settlementOutcomes.lost }]"
              @update:model-value="updateOutcome(row)" />
            <EditorSelect v-if="row.line.outcome !== 'lost'" :id="`settlement-to-${row.key}`" :model-value="row.line.to ?? ''"
              label="归还库位" :disabled="disabled" :editor="workflow.editor" placeholder="选择库位"
              :items="[{ value: '', label: '选择库位' }, ...options.places.map(place => ({ value: place.id, label: placeName(place) }))]"
              @update:model-value="row.line.to = $event || null; buffer()" />
          </div>
          <div class="actions">
            <UButton v-if="row.message && !row.option" class="touch" type="button" color="neutral" variant="outline" @click="resolve(row)">重试明细</UButton>
            <UButton v-if="row.option?.eligible && !row.option.unitId" class="touch" type="button" color="neutral" variant="outline"
              @click="choose(row.id)">拆分结算</UButton>
            <UButton class="touch" type="button" color="neutral" variant="outline" @click="remove(row)">移除第 {{ index + 1 }} 项</UButton>
          </div>
        </li>
      </ol>
    </section>
    <EditorActions :count="rows.length">
      <UButton class="touch w-fit" type="button" color="neutral" variant="outline"
        :disabled="disabled || !!blocking || !valid || !!workflow.saved.value && !workflow.dirty.value" @click="save">保存结算草稿</UButton>
      <slot name="actions" />
    </EditorActions>
  </fieldset>
</template>
