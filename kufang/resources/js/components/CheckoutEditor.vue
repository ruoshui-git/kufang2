<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import StagePickerReview from './editors/StagePickerReview.vue'
import FieldInput from './FieldInput.vue'
import LoanCountTime from './LoanCountTime.vue'
import type { StageHandoff } from './browse/stageSelection'
import { pickerHolding, readPickerHoldings, useStagedOptions } from '../operatorPicker'
import { placeName } from '../admin'
import { unitName } from '../locale'
import { editorTime, effectiveTime, quantityLessThan, useEditorPage, validQuantity } from '../loanCount'
import type { EditorHolding, LoanCountOptions, LoanCountWorkflow } from '../loanCount'
import type { Activity, CheckoutInput, Display, Member } from '../wire'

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
const q = ref('')
const borrower = ref('')
const activity = ref('')
const after = computed(() => effectiveTime(civil.value, offset.value, original.effectiveAt))
const scope = computed(() => [...new Set(rows.value.map(row => row.line.from))].sort().join(','))
const { locked, blocking } = workflow.editor
const stock = useEditorPage<EditorHolding>('/operator/picker', () => ({ mode: 'lend', placeId: origin.value, q: q.value }),
  workflow.editor, { read: readPickerHoldings })
const staged = useStagedOptions(stage ?? null, () => true, pickerHolding, rows => {
  for (const row of rows) add(row)
})
const members = useEditorPage<Member>('/people/members', () => ({
  placeId: rows.value[0]?.line.from ?? origin.value, q: borrower.value,
}), workflow.editor)
const activities = useEditorPage<Activity>('/activities', () => ({
  placeIds: scope.value, operation: 'lend', q: activity.value,
}), workflow.editor)

const { page: stockPage, busy: stockBusy, message: stockMessage, load: loadStock } = stock
const { page: memberPage, busy: memberBusy, message: memberMessage, load: loadMembers } = members
const { page: activityPage, busy: activityBusy, message: activityMessage, load: loadActivities } = activities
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
function quantity(line: Line) {
  line.allocations[0]!.qty = line.qty
  buffer()
}
function remove(index: number) {
  rows.value.splice(index, 1)
  buffer()
}
onMounted(() => {
  if (origin.value) {
    void loadStock()
    void loadMembers()
  }
  if (scope.value) void loadActivities()
  if (local) buffer()
})
</script>

<template>
  <StagePickerReview :busy="staged.busy.value" :message="staged.message.value" :count="staged.resolved.value.length"
        @accept="staged.accept" @cancel="staged.cancel" />
  <fieldset class="stack" :disabled="locked || staged.busy.value">
    <p v-if="!options.places.length" role="status">当前没有可办理借出的库位。</p>
    <section v-else class="panel stack">
      <h2>借出库存</h2>
      <div class="fields">
        <div class="field">
          <label for="checkout-origin">借出库位</label>
          <select id="checkout-origin" v-model="origin" class="touch" @change="loadStock()">
            <option v-for="place in options.places" :key="place.id" :value="place.id">{{ placeName(place) }}</option>
          </select>
        </div>
        <FieldInput id="checkout-search" v-model="q" label="物品编码或名称" type="search" @keydown.enter.prevent="loadStock()" />
      </div>
      <UButton class="touch w-fit" type="button" color="neutral" variant="outline" :disabled="stockBusy" @click="loadStock()">查找借出库存</UButton>
      <p v-if="stockMessage" role="status">{{ stockMessage }}</p>
      <ul class="stack" aria-label="可借库存">
        <li v-for="row in stockPage.rows" :key="row.holdingId">
          <UButton class="touch break-anywhere" type="button" color="neutral" variant="outline" :disabled="alreadySelected(row)" @click="add(row)">
            添加 {{ row.itemName }} · {{ row.assetTag ?? row.lotCode ?? row.itemCode }} · 可借 {{ row.qty }} {{ unitName(row.baseUnit) }}
          </UButton>
        </li>
      </ul>
      <UButton v-if="stockPage.nextCursor" class="touch w-fit" type="button" color="neutral" variant="outline"
        :disabled="stockBusy" @click="loadStock(stockPage.nextCursor)">下一页借出库存</UButton>
    </section>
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
        <div class="field">
          <label for="checkout-member">借用人</label>
          <select id="checkout-member" v-model="memberId" class="touch" required>
            <option value="">选择借用人</option>
            <option v-if="memberId && !memberPage.rows.some(row => row.id === memberId)" :value="memberId">已选借用人</option>
            <option v-for="row in memberPage.rows" :key="row.id" :value="row.id">{{ row.displayName }}</option>
          </select>
        </div>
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
          <div class="field">
            <label for="checkout-activity">活动</label>
            <select id="checkout-activity" v-model="activityId" class="touch">
              <option value="">未指定</option>
              <option v-if="activityId && !activityPage.rows.some(row => row.id === activityId)" :value="activityId">已选活动</option>
              <option v-for="row in activityPage.rows" :key="row.id" :value="row.id">{{ row.label }}</option>
            </select>
          </div>
        </div>
        <div class="actions">
          <UButton class="touch" type="button" color="neutral" variant="outline" :disabled="activityBusy" @click="loadActivities()">查找活动</UButton>
          <UButton v-if="activityPage.nextCursor" class="touch" type="button" color="neutral" variant="outline"
            :disabled="activityBusy" @click="loadActivities(activityPage.nextCursor)">下一页活动</UButton>
        </div>
        <p v-if="activityMessage" role="status">{{ activityMessage }}</p>
      </div>
      <FieldInput id="checkout-due" v-model="dueOn" label="应还日期" type="date" />
      <LoanCountTime v-model:civil="civil" v-model:offset="offset" label="借出时间" hint="留空时使用入账时间。" />
      <UButton class="touch w-fit" type="button" :disabled="!!blocking || !valid || !workflow.dirty.value" @click="workflow.save">保存借出草稿</UButton>
    </section>
  </fieldset>
</template>
