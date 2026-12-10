<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import EditorActions from './editors/EditorActions.vue'
import EditorSelect from './editors/EditorSelect.vue'
import EditorText from './editors/EditorText.vue'
import LoanCountTime from './LoanCountTime.vue'
import { conditions } from '../locale'
import { editorTime, effectiveTime, holdingIdentity, validQuantity } from '../loanCount'
import type { useDraftEditor } from '../draftEditor'
import type { CorrectionInput, EventRecord, HoldingKey } from '../wire'

const { record, workflow } = defineProps<{ record: EventRecord; workflow: ReturnType<typeof useDraftEditor> }>()
const original = workflow.input.value as CorrectionInput
const start = editorTime(original.correction.effectiveAt)
const local = workflow.local.value as { civil?: string; offset?: string } | undefined
const civil = ref(local?.civil ?? start.civil)
const offset = ref(local?.offset ?? start.offset)
const after = computed(() => effectiveTime(civil.value, offset.value, original.correction.effectiveAt))
const { locked, blocking } = workflow.editor
const mode = ref(original.correction.mode)
const reason = ref(original.correction.reason)
const existing = new Map(original.correction.adjustments?.map(row => [holdingIdentity(row.key), row]))
const deltas = ref(Object.fromEntries([...existing].map(([id, row]) => [id, row.delta])))
const actions = { reverse: '撤销原有库存变动', adjust: '记录有增减数量的更正', provenance: '补充说明' }
const options = computed(() => {
  const found = new Map<string, { key: HoldingKey; item: string; trace?: string | null }>()
  for (const [id, row] of existing) found.set(id, { key: row.key, item: row.key.itemId, trace: row.key.unitId ?? row.key.lotId })
  for (const line of record.lines) {
    for (const allocation of line.allocations) {
      for (const leg of allocation.legs) {
        const key = { itemId: line.itemId, placeId: leg.placeId, condition: leg.condition,
          lotId: allocation.lotId, unitId: allocation.unitId }
        found.set(holdingIdentity(key), { key, item: line.itemName, trace: allocation.assetTag ?? allocation.lotCode })
      }
    }
  }
  return found
})
const adjustments = computed(() => mode.value === 'adjust' ? [...options.value].flatMap(([id, { key }]) => {
  const delta = deltas.value[id]
  return delta ? [{ ...existing.get(id), key, delta }] : []
}) : [])
const valid = computed(() => after.value !== undefined && record.eligibleActions.includes(mode.value) && !!reason.value.trim()
  && (mode.value !== 'adjust' || adjustments.value.length > 0
    && adjustments.value.every(row => validQuantity(row.delta.replace(/^-/, '')))))

function buffer() {
  workflow.update({ ...original, correction: { ...original.correction, mode: mode.value, reason: reason.value,
    effectiveAt: after.value ?? null, adjustments: adjustments.value } },
  { valid: valid.value, local: { civil: civil.value, offset: offset.value } })
}

watch([civil, offset], buffer)

function save() {
  buffer()
  return workflow.save()
}
</script>

<template>
  <p v-if="!record.eligibleActions.length">此凭证没有当前可用的更正方式。</p>
  <form v-else class="stack" aria-label="编辑更正草稿" @submit.prevent="save">
    <LoanCountTime v-model:civil="civil" v-model:offset="offset" label="更正时间" :disabled="locked" />
    <EditorSelect id="correction-mode" v-model="mode" label="更正方式" :disabled="locked"
      :items="[...(!record.eligibleActions.includes(mode) ? [{ value: mode, label: actions[mode] + '（当前不可用）', disabled: true }] : []),
        ...record.eligibleActions.map(value => ({ value, label: actions[value] }))]" @update:model-value="buffer" />
    <UFormField label="更正原因" required>
      <UTextarea id="correction-reason" v-model="reason" class="w-full" :ui="{ base: 'touch text-base' }"
        :disabled="locked" required @update:model-value="buffer" />
    </UFormField>
    <template v-if="mode === 'adjust'">
      <p>以基本单位输入有正负号的数量变化。</p>
      <EditorText v-for="([id, row], index) in [...options]" :id="`correction-row-${index}`" :key="id"
        :model-value="deltas[id] ?? ''" :disabled="locked" inputmode="decimal"
        :label="[row.item, record.places.find(place => place.id === row.key.placeId)?.path.join(' / ') ?? row.key.placeId,
          conditions[row.key.condition], row.trace].filter(Boolean).join(' · ')"
        @update:model-value="deltas[id] = $event; buffer()" />
    </template>
    <EditorActions :count="adjustments.length">
      <UButton class="touch w-fit" type="submit" color="neutral" variant="outline"
        :disabled="locked || !!blocking || !valid || !workflow.dirty.value">保存更正草稿</UButton>
      <slot name="actions" />
    </EditorActions>
  </form>
</template>
