<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { ApiError, errorMessage } from '../../api'
import type { ReportQuery, View } from '../../reportBrowse'
import type { Session } from '../../wire'
import {
  encodeSelectionId, preflightSelection, selectionActions, selectionLabels, stageHandoff,
  type SelectionAction, type SelectionRow, type SelectionRowId, type StageHandoff,
} from './stageSelection'

const props = defineProps<{
  session: Session
  view: View
  query?: ReportQuery
  rowIds: readonly SelectionRowId[]
  allowedActions?: readonly string[]
}>()
const emit = defineEmits<{
  cancel: []
  remove: [rowIds: SelectionRowId[]]
  invalidated: [error: ApiError]
  stage: [handoff: StageHandoff]
}>()

const actions = computed(() => selectionActions(props.view, props.query)
  .filter(value => !props.allowedActions || props.allowedActions.includes(value))
  .map(value => ({ value, label: selectionLabels[value] })))
const action = ref<SelectionAction>()
const ids = computed(() => new Map(props.rowIds.map(id => [encodeSelectionId(id), id])))
const context = computed(() => JSON.stringify([
  props.session.accountId, props.session.expiresAt, props.view, props.query, [...ids.value.keys()],
]))
const busy = ref(false)
const open = ref(false)
const failure = ref<ApiError>()
const rows = ref<Map<string, SelectionRow>>()
let pending: AbortController | undefined
const unavailable = computed(() => [...(rows.value?.values() ?? [])].filter(row => row.status === 'unavailable'))
const ready = computed(() => rows.value && action.value && unavailable.value.length === 0
  ? stageHandoff(action.value, rows.value.values()) : undefined)
const requiresNarrowing = computed(() => ready.value?.kind === 'editor'
  && (ready.value.action === 'repair' || ready.value.action === 'dispose'))
const message = computed(() => failure.value?.status === 413 ? '所选范围过大，请缩小范围后重试。'
  : failure.value ? errorMessage(failure.value) : '')
const confirmButtonUi = { base: 'hover:bg-[var(--brand-hover)] active:bg-[var(--brand-hover)]' }

function clear() {
  pending?.abort()
  pending = undefined
  busy.value = false
  open.value = false
  rows.value = undefined
  failure.value = undefined
}

watch([context, action], clear, { flush: 'sync' })
watch(actions, options => {
  if (!options.some(option => option.value === action.value)) action.value = options[0]?.value
}, { immediate: true, flush: 'sync' })
onBeforeUnmount(clear)

async function check() {
  if (!props.query || !action.value || ids.value.size === 0 || busy.value) return
  clear()
  const request = new AbortController()
  pending = request
  busy.value = true
  try {
    const result = await preflightSelection(props.view, action.value, props.query, [...ids.value.keys()], request.signal)
    if (pending !== request) return
    rows.value = result
    open.value = true
  } catch (error) {
    if (pending !== request) return
    const problem = error instanceof ApiError ? error : new ApiError(0, 'NETWORK')
    failure.value = problem
    if ([401, 403, 404].includes(problem.status)) emit('invalidated', problem)
  } finally {
    if (pending === request) {
      pending = undefined
      busy.value = false
    }
  }
}

function removeUnavailable() {
  const remove = unavailable.value.flatMap(row => {
    const id = ids.value.get(row.rowId)
    return id === undefined ? [] : [id]
  })
  clear()
  emit('remove', remove)
}

function cancel() {
  clear()
  emit('cancel')
}

function proceed() {
  const handoff = ready.value
  if (!handoff?.options.length || requiresNarrowing.value) return
  clear()
  emit('stage', handoff)
}
</script>

<template>
  <div class="browse-notice flex flex-wrap items-center gap-2">
    <span role="status">已选择 {{ ids.size }} 项</span>
    <USelect v-if="actions.length > 1" v-model="action" :items="actions" aria-label="选择操作" :disabled="!query" />
    <UModal :open="open" title="检查所选项目" description="请在操作表单中核对明细后提交。"
      @update:open="value => { if (!value) clear() }">
      <UButton class="touch" type="button" :ui="confirmButtonUi" :disabled="!query || !action || ids.size === 0" :loading="busy"
        @click="check">{{ action ? selectionLabels[action] : '检查所选项目' }}</UButton>
      <template #body>
        <p v-if="unavailable.length" role="status">{{ unavailable.length }} 项当前不可用。移除后可重新检查。</p>
        <template v-else-if="ready">
          <p>已核对 {{ ids.size }} 项，共 {{ ready.options.length }} 条可用明细。</p>
          <p v-if="requiresNarrowing" role="status">每次可处理 100 条损坏来源。请返回并缩小选择范围。</p>
          <p v-if="ready.options.some(option => option.mode === 'approval')">部分明细需要审批。</p>
        </template>
      </template>
      <template #footer>
        <UButton v-if="unavailable.length" class="touch" type="button" :ui="confirmButtonUi" @click="removeUnavailable">移除不可用项目</UButton>
        <UButton v-else class="touch" type="button" :ui="confirmButtonUi" :disabled="!ready?.options.length || requiresNarrowing" @click="proceed">继续填写</UButton>
        <UButton class="touch" type="button" color="neutral" variant="ghost" @click="clear">返回</UButton>
      </template>
    </UModal>
    <UButton type="button" color="neutral" variant="ghost" @click="cancel">取消选择</UButton>
    <UAlert v-if="message" class="basis-full" color="error" variant="soft" :title="message" role="alert" />
  </div>
</template>
