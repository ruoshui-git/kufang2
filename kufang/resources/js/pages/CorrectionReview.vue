<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Shell from '../OperatorShell.vue'
import NavigationRetry from '../components/NavigationRetry.vue'
import { errorMessage } from '../api'
import { useDraftEditor } from '../draftEditor'
import { conditions, kindName } from '../locale'
import type { CorrectionInput, EventRecord, HoldingKey, Session } from '../wire'

const props = defineProps<{ data: EventRecord; session: Session }>()
const originalId = props.data.posted.eventId
const mode = ref<CorrectionInput['correction']['mode']>(props.data.eligibleActions[0] ?? 'provenance')
const reason = ref('')
const deltas = ref<Record<string, string>>({})
const actions = { reverse: '撤销原有库存变动', adjust: '记录有增减数量的更正', provenance: '补充说明' }
const initial: CorrectionInput = { originalId, correction: { mode: mode.value, reason: '', effectiveAt: null } }
const workflow = useDraftEditor({ session: () => props.session, initial: { kind: 'correction', id: crypto.randomUUID(), input: initial } })
const { editor, saved, conflict, recovery, error, unavailable, canConfirm, hasSaveToRetry } = workflow
const { locked: busy } = editor
const approvalId = ref(crypto.randomUUID())
const approval = ref<string>()
const options = computed(() => {
  const found = new Map<string, { key: HoldingKey; item: string; place: string }>()
  for (const line of props.data.lines) {
    for (const alloc of line.allocations) {
      for (const leg of alloc.legs) {
        const key = { itemId: line.itemId, placeId: leg.placeId, condition: leg.condition, lotId: alloc.lotId, unitId: alloc.unitId }
        found.set(JSON.stringify(key), { key, item: line.itemName,
          place: props.data.places.find(place => place.id === leg.placeId)?.path.join(' / ') ?? leg.placeId })
      }
    }
  }
  return found
})
function buffer() {
  const adjustments = mode.value === 'adjust' ? [...options.value].flatMap(([id, { key }]) => {
    const delta = deltas.value[id]
    return delta ? [{ key, delta }] : []
  }) : []
  const valid = !!reason.value.trim() && (mode.value !== 'adjust' || adjustments.length > 0
    && adjustments.every(row => /^-?(?:0|[1-9]\d{0,14})(?:\.\d{1,6})?$/.test(row.delta) && /[1-9]/.test(row.delta)))
  workflow.update({ originalId, correction: { mode: mode.value, reason: reason.value, effectiveAt: null, adjustments } }, { valid })
}
function restore() {
  const input = workflow.input.value as CorrectionInput
  mode.value = input.correction.mode
  reason.value = input.correction.reason
  deltas.value = Object.fromEntries((input.correction.adjustments ?? []).map(row => [JSON.stringify({
    itemId: row.key.itemId, placeId: row.key.placeId, condition: row.key.condition, lotId: row.key.lotId, unitId: row.key.unitId,
  }), row.delta]))
}
async function reload() {
  await workflow.reload()
  restore()
}
function reapply() {
  workflow.reapply()
  restore()
}
async function propose() {
  const result = await workflow.review(approvalId.value)
  if (result && 'approvalId' in result) approval.value = result.approvalId
}
</script>

<template>
  <Head title="更正凭证" />
  <Shell :session="session">
    <h1>更正{{ kindName(data.posted.kind) }}凭证 {{ originalId }}</h1>
    <a class="touch text-link" :href="`/events/${originalId}`">查看原始凭证</a>
    <p v-if="!data.eligibleActions.length">此凭证没有当前可用的更正方式。</p>
    <p v-else-if="unavailable" class="error" role="alert">此草稿不可用，或当前账号的访问权限已变更。</p>
    <template v-else>
      <p v-if="error" class="error" role="alert">{{ errorMessage(error) }}</p>
      <NavigationRetry :editor="editor" />
      <div v-if="recovery || conflict" class="panel actions">
        <p v-if="conflict">当前保存版本 {{ conflict.version }}</p>
        <UButton class="touch" type="button" :disabled="busy" @click="reload">重新加载草稿</UButton>
        <UButton v-if="conflict?.status !== 'posted'" class="touch" type="button" :disabled="busy" @click="reapply">取回本机输入</UButton>
      </div>
      <form v-else class="panel stack" @submit.prevent="buffer(); workflow.save()">
        <fieldset class="stack" :disabled="busy || !!saved?.eventId">
          <div class="field">
            <label for="correction-mode">更正方式</label>
            <select id="correction-mode" v-model="mode" class="touch" @change="buffer">
              <option v-for="action in data.eligibleActions" :key="action" :value="action">{{ actions[action] }}</option>
            </select>
          </div>
          <div class="field">
            <label for="correction-reason">更正原因</label>
            <textarea id="correction-reason" v-model="reason" class="touch" required @input="buffer" />
          </div>
          <template v-if="mode === 'adjust'">
            <p>以基本单位输入有正负号的数量变化。</p>
            <div v-for="([id, row], index) in [...options]" :key="id" class="field">
              <label :for="`correction-row-${index}`">{{ row.item }} · {{ row.place }} · {{ conditions[row.key.condition] }}</label>
              <input :id="`correction-row-${index}`" v-model="deltas[id]" class="touch" inputmode="decimal" @input="buffer" />
            </div>
          </template>
          <UButton class="touch w-fit" type="submit">{{ hasSaveToRetry ? '重试保存' : '保存更正草稿' }}</UButton>
        </fieldset>
      </form>
      <div v-if="saved" class="actions">
        <span>保存版本 {{ saved.version }}</span>
        <UButton class="touch" type="button" :disabled="!canConfirm || busy" @click="workflow.confirm">确认入账</UButton>
        <UButton v-if="mode !== 'provenance' && !approval" class="touch" type="button" color="neutral" variant="outline"
          :disabled="!canConfirm || busy" @click="propose">提交审批</UButton>
        <a v-if="approval" class="touch text-link" :href="`/approvals/${approval}`">查看审批</a>
      </div>
    </template>
  </Shell>
</template>
