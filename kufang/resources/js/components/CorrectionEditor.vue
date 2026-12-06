<script setup lang="ts">
import { computed, ref } from 'vue'
import { conditions } from '../locale'
import { holdingIdentity, validQuantity } from '../loanCount'
import type { useDraftEditor } from '../draftEditor'
import type { CorrectionInput, EventRecord, HoldingKey } from '../wire'

const { record, workflow } = defineProps<{ record: EventRecord; workflow: ReturnType<typeof useDraftEditor> }>()
const original = workflow.input.value as CorrectionInput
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
const valid = computed(() => record.eligibleActions.includes(mode.value) && !!reason.value.trim()
  && (mode.value !== 'adjust' || adjustments.value.length > 0
    && adjustments.value.every(row => validQuantity(row.delta.replace(/^-/, '')))))

function buffer() {
  workflow.update({ ...original, correction: { ...original.correction, mode: mode.value, reason: reason.value,
    adjustments: adjustments.value } }, { valid: valid.value })
}

function save() {
  buffer()
  return workflow.save()
}
</script>

<template>
  <p v-if="!record.eligibleActions.length">此凭证没有当前可用的更正方式。</p>
  <form v-else class="panel stack" @submit.prevent="save">
    <fieldset class="stack" :disabled="workflow.editor.locked.value">
      <div class="field">
        <label for="correction-mode">更正方式</label>
        <select id="correction-mode" v-model="mode" class="touch" @change="buffer">
          <option v-if="!record.eligibleActions.includes(mode)" :value="mode" disabled>{{ actions[mode] }}（当前不可用）</option>
          <option v-for="action in record.eligibleActions" :key="action" :value="action">{{ actions[action] }}</option>
        </select>
      </div>
      <div class="field">
        <label for="correction-reason">更正原因</label>
        <textarea id="correction-reason" v-model="reason" class="touch" required @input="buffer" />
      </div>
      <template v-if="mode === 'adjust'">
        <p>以基本单位输入有正负号的数量变化。</p>
        <div v-for="([id, row], index) in [...options]" :key="id" class="field">
          <label :for="`correction-row-${index}`">
            {{ row.item }} · {{ record.places.find(place => place.id === row.key.placeId)?.path.join(' / ') ?? row.key.placeId }}
            · {{ conditions[row.key.condition] }}<template v-if="row.trace"> · {{ row.trace }}</template>
          </label>
          <input :id="`correction-row-${index}`" v-model="deltas[id]" class="touch" inputmode="decimal" @input="buffer" />
        </div>
      </template>
      <UButton class="touch w-fit" type="submit" :disabled="!valid || !workflow.dirty.value">保存更正草稿</UButton>
    </fieldset>
  </form>
</template>
