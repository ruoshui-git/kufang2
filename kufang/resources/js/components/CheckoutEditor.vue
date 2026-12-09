<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import StagePickerReview from './editors/StagePickerReview.vue'
import EditorActions from './editors/EditorActions.vue'
import EditorDate from './editors/EditorDate.vue'
import EditorSelect from './editors/EditorSelect.vue'
import FieldInput from './editors/EditorText.vue'
import MovementSource from './MovementSource.vue'
import LoanCountTime from './LoanCountTime.vue'
import type { StageHandoff } from './browse/stageSelection'
import { pickerHolding, useStagedOptions } from '../operatorPicker'
import { placeName } from '../admin'
import { useEditorUnitName } from './editors/editorUnitName'
import { editorTime, effectiveTime, quantityLessThan, useEditorPage, validQuantity } from '../loanCount'
import type { EditorHolding, LoanCountOptions, LoanCountWorkflow } from '../loanCount'
import type { MovementSourceRow } from '../movement'
import type { Activity, CheckoutInput, Display, Member } from '../wire'

const unitName = useEditorUnitName()

const { workflow, options, display, stage } = defineProps<{ workflow: LoanCountWorkflow; options: LoanCountOptions; display?: Display; stage?: StageHandoff | null }>()
type Line = CheckoutInput['lines'][number]
type Recovery = { civil: string; offset: string; destination: string }
const original = workflow.input.value as CheckoutInput
const local = workflow.local.value as Recovery | undefined
const start = editorTime(original.effectiveAt)
const civil = ref(local?.civil ?? start.civil)
const offset = ref(local?.offset ?? start.offset)
const origin = ref(local?.destination ?? original.lines[0]?.from ?? options.places[0]?.id ?? '')
const memberId = ref(original.memberId ?? '')
const dueOn = ref(original.dueOn ?? '')
const activityId = ref(original.activityId ?? '')
const rows = ref<{ line: Line; holding?: EditorHolding }[]>(original.lines.map(line => ({ line })))
const borrower = ref('')
const activity = ref('')
const after = computed(() => effectiveTime(civil.value, offset.value, original.effectiveAt))
const scope = computed(() => [...new Set(rows.value.map(row => row.line.from))].sort().join(','))
const { locked, blocking } = workflow.editor
const staged = useStagedOptions(stage ?? null, () => true, pickerHolding, rows => {
  for (const row of rows) add(row)
})
const members = useEditorPage<Member>('/people/members', () => ({
  placeId: rows.value[0]?.line.from ?? origin.value, q: borrower.value,
}), workflow.editor)
const activities = useEditorPage<Activity>('/activities', () => ({
  placeIds: scope.value, operation: 'lend', q: activity.value,
}), workflow.editor)

const { page: memberPage, busy: memberBusy, message: memberMessage, load: loadMembers } = members
const { page: activityPage, busy: activityBusy, message: activityMessage, load: loadActivities } = activities
const disabled = computed(() => locked.value || staged.busy.value)
const valid = computed(() => !!memberId.value && after.value !== undefined && rows.value.length > 0
  && rows.value.every(({ line }) => validQuantity(line.qty) && line.allocations.every(allocation => validQuantity(allocation.qty))))
const itemLabel = (row: { line: Line; holding?: EditorHolding }) => row.holding?.itemName ?? display?.items[row.line.itemId]?.name ?? '已选物品'

function buffer() {
  workflow.update({ ...original, memberId: memberId.value, effectiveAt: after.value ?? null,
    dueOn: dueOn.value || null, activityId: activityId.value || null, lines: rows.value.map(row => row.line) },
  { valid: valid.value, local: { civil: civil.value, offset: offset.value, destination: origin.value } })
}
watch([memberId, dueOn, activityId, civil, offset, origin], buffer)
watch(scope, () => {
  if (scope.value) void loadActivities()
}, { flush: 'sync' })

function alreadySelected(stock: EditorHolding) {
  return rows.value.some(({ line }) => line.from === stock.placeId && line.itemId === stock.itemId
    && line.allocations.some(allocation => allocation.lotId === stock.lotId && allocation.unitId === stock.unitId))
}
function add(holding: EditorHolding) {
  if (locked.value || alreadySelected(holding) || rows.value.length >= 1000) return
  const qty = quantityLessThan(holding.qty, '1') ? holding.qty : '1'
  rows.value.push({ holding, line: {
    itemId: holding.itemId, from: holding.placeId, entryUnit: holding.baseUnit, qty,
    allocations: [{ lotId: holding.lotId, unitId: holding.unitId, qty }], loanAllocationIds: [crypto.randomUUID()],
  } })
  buffer()
}
function selectSource(source: MovementSourceRow) {
  add({
    ...source, holdingId: [source.placeId, source.itemId, source.condition, source.lotId, source.unitId].join('-'),
    qty: source.remaining, lotCode: source.lotId ? source.trace : null, assetTag: source.unitId ? source.trace : null,
  })
}
function quantity(line: Line) {
  line.allocations[0]!.qty = line.qty
  buffer()
}
function remove(index: number) {
  rows.value.splice(index, 1)
  buffer()
}
onMounted(() => {
  if (origin.value) void loadMembers()
  if (scope.value) void loadActivities()
  if (local) buffer()
})
</script>

<template>
  <StagePickerReview :busy="staged.busy.value" :message="staged.message.value" :count="staged.resolved.value.length"
        @accept="staged.accept" @cancel="staged.cancel" />
  <fieldset class="stack" :disabled="disabled">
    <LoanCountTime v-model:civil="civil" v-model:offset="offset" label="借出时间" :disabled="disabled" :editor="workflow.editor" />
    <p v-if="!options.places.length" role="status">当前没有可办理借出的库位。</p>
    <MovementSource v-else v-model:place="origin" :places="options.places" place-label="借出库位" condition="fit"
      :allow-damaged="false" mode="lend" :fefo="false" :as-of="null" :editor="workflow.editor" :disabled="disabled" @select="selectSource" />
    <section v-if="rows.length" class="stack">
      <h2>已选借出明细</h2>
      <ol class="stack" aria-label="已选借出明细">
        <li v-for="({line, holding}, index) in rows" :key="line.loanAllocationIds.join(',')" class="panel stack">
          <h3>{{ itemLabel({line, holding}) }}</h3>
          <p>{{ placeName(options.places.find(place => place.id === line.from) ?? display?.places[line.from]) }}</p>
          <ul class="stack">
            <li v-for="(allocation, position) in line.allocations" :key="position">
              {{ holding?.assetTag ?? holding?.lotCode ?? (allocation.unitId ? display?.units[allocation.unitId] : allocation.lotId ? display?.lots[allocation.lotId] : '') }}
              · {{ allocation.qty }} {{ unitName(holding?.baseUnit ?? display?.items[line.itemId]?.baseUnit ?? line.entryUnit) }}
            </li>
          </ul>
          <FieldInput v-if="line.allocations.length === 1 && !line.allocations[0]?.unitId &&
              line.entryUnit === (holding?.baseUnit ?? display?.items[line.itemId]?.baseUnit ?? line.entryUnit)"
            :id="`checkout-quantity-${index}`" v-model="line.qty" :label="`第 ${index + 1} 项借出数量`" inputmode="decimal"
            @update:model-value="quantity(line)" />
          <p v-else>借出数量 {{ line.qty }} {{ unitName(line.entryUnit) }}</p>
          <UButton class="touch w-fit" type="button" color="neutral" variant="outline" @click="remove(index)">移除第 {{ index + 1 }} 项</UButton>
        </li>
      </ol>
    </section>
    <section class="panel stack">
      <h2>借用人和日期</h2>
      <div class="fields">
        <FieldInput id="checkout-member-search" v-model="borrower" label="搜索借用人" type="search" @keydown.enter.prevent="loadMembers()" />
        <EditorSelect id="checkout-member" v-model="memberId" label="借用人" placeholder="选择借用人"
          :disabled="disabled" :editor="workflow.editor" required
          :items="[...(memberId && !memberPage.rows.some(row => row.id === memberId) ? [{ value: memberId, label: '已选借用人' }] : []),
            ...memberPage.rows.map(row => ({ value: row.id, label: row.displayName }))]" />
      </div>
      <div class="actions">
        <UButton class="touch" type="button" color="neutral" variant="outline" :disabled="memberBusy || !origin" @click="loadMembers()">查找借用人</UButton>
        <UButton v-if="memberPage.nextCursor" class="touch" type="button" color="neutral" variant="outline"
          :disabled="memberBusy" @click="loadMembers(memberPage.nextCursor)">下一页借用人</UButton>
      </div>
      <p v-if="memberMessage" role="status">{{ memberMessage }}</p>
      <div v-if="scope" class="stack">
        <div class="fields">
          <FieldInput id="checkout-activity-search" v-model="activity" label="搜索活动" type="search" @keydown.enter.prevent="loadActivities()" />
          <EditorSelect id="checkout-activity" v-model="activityId" label="活动" :disabled="disabled" :editor="workflow.editor"
            :items="[{ value: '', label: '未指定' },
              ...(activityId && !activityPage.rows.some(row => row.id === activityId) ? [{ value: activityId, label: '已选活动' }] : []),
              ...activityPage.rows.map(row => ({ value: row.id, label: row.label }))]" />
        </div>
        <div class="actions">
          <UButton class="touch" type="button" color="neutral" variant="outline" :disabled="activityBusy" @click="loadActivities()">查找活动</UButton>
          <UButton v-if="activityPage.nextCursor" class="touch" type="button" color="neutral" variant="outline"
            :disabled="activityBusy" @click="loadActivities(activityPage.nextCursor)">下一页活动</UButton>
        </div>
        <p v-if="activityMessage" role="status">{{ activityMessage }}</p>
      </div>
      <EditorDate id="checkout-due" v-model="dueOn" label="应还日期" :disabled="disabled" :editor="workflow.editor" />
    </section>
    <EditorActions :count="rows.length">
      <UButton class="touch w-fit" type="button" color="neutral" variant="outline"
        :disabled="disabled || !!blocking || !valid || !workflow.dirty.value" @click="workflow.save">保存借出草稿</UButton>
      <slot name="actions" />
    </EditorActions>
  </fieldset>
</template>
