<script setup lang="ts">
import { useEditorUnitName } from '../components/editors/editorUnitName'
import { Head, usePage } from '@inertiajs/vue3'
import { createReusableTemplate } from '@vueuse/core'
import { computed, nextTick, ref, shallowRef, watch } from 'vue'
import Shell from '../OperatorShell.vue'
import EditorActions from '../components/editors/EditorActions.vue'
import EditorHeader from '../components/editors/EditorHeader.vue'
import EditorWorkspace from '../components/editors/EditorWorkspace.vue'
import { destinations } from '../operatorRoutes'
import CorrectionEditor from '../components/CorrectionEditor.vue'
import LoanCountEditor from '../components/LoanCountEditor.vue'
import NavigationRetry from '../components/NavigationRetry.vue'
import ReceiptEditor from '../components/ReceiptEditor.vue'
import TransferEditor from '../components/TransferEditor.vue'
import { placeName } from '../admin'
import { api, ApiError, errorMessage, handleAccessError, useCommand } from '../api'
import { takeStageHandoff } from '../stageHandoff'
import { useDraftEditor } from '../draftEditor'
import type { EditorNavigate } from '../editorAsync'
import { conditions, kindName, siteTime } from '../locale'
import type { LoanCountOptions } from '../loanCount'
import type {
  ApprovalDraftReview, CatalogOptions, CountDraftReview, Display, Draft, DraftInitial, EventRecord, GeneratedLotGroup, ItemOption,
  NewDraftLot, PlaceOption, PlaceSummary, ReceiptInput, Session, TransferInput,
} from '../wire'

const unitName = useEditorUnitName()

const props = defineProps<{
  data?: Draft
  initial?: DraftInitial
  session: Session
  itemOptions?: ItemOption[]
  placeOptions?: PlaceOption[]
  display?: Display
  rememberedDestination?: PlaceSummary | null
  generatedLotGroups?: GeneratedLotGroup[]
  canGenerateLots?: boolean
  catalogOptions?: CatalogOptions
  loanCountOptions?: LoanCountOptions
  recoverySource?: string
  back?: string
  originalRecord?: EventRecord
  review?: { version: number; count: CountDraftReview | null; approval: ApprovalDraftReview | null }
}>()
const workflow = useDraftEditor({ session: () => props.session, initial: props.initial, saved: props.data,
  recoverySource: props.recoverySource, onSaved: applyPreference })
const { error: extraError, showError, submit } = useCommand(() => props.session)
const { editor, saved, id, input, conflict, recovery, unavailable, ready, local, hasSaveToRetry } = workflow
const { locked: busy, blocking, notice } = editor
const kind = workflow.kind
const stageAction = kind === 'receipt' ? 'receipt' : kind === 'checkout' ? 'lend' : kind === 'settlement' ? 'settle' : null
const stage = !props.data && stageAction ? takeStageHandoff(usePage().url, stageAction) : null
const staged = computed(() => !saved.value && !local.value && !recovery.value && !conflict.value ? stage : null)
const countEditor = computed(() => kind === 'count' && !!props.loanCountOptions)
const currentDraft = computed(() => saved.value)
const editorInput = ref(input.value)
const editorRevision = ref(0)
const dirty = ref(false)
const error = computed(() => extraError.value ?? workflow.error.value)
const draftError = ref<HTMLElement>()
watch(error, async problem => {
  if (!problem) return
  await nextTick()
  draftError.value?.focus()
})
const title = computed(() => `${currentDraft.value ? '审核' : '新建'}${kindName(kind)}草稿`)
const editorContext: Record<string, { icon: string; description: string; back: string }> = {
  receipt: { icon: 'i-lucide-arrow-down-to-line', description: '登记新到物资及其存放位置。', back: destinations.movements.href },
  checkout: { icon: 'i-lucide-handshake', description: '选择借用人、借出物资和应还日期。', back: destinations.loans.href },
  settlement: { icon: 'i-lucide-undo-2', description: '登记借出物资的归还、损坏或遗失。', back: destinations.loans.href },
  count: { icon: 'i-lucide-clipboard-check', description: '记录实盘数量并复核库存差异。', back: '/browse/counts?profile=operator' },
  correction: { icon: 'i-lucide-file-pen-line', description: '按原始单据选择更正方式并填写原因。', back: destinations.movements.href },
}
const heading = computed(() => ({
  ...(editorContext[kind] ?? { icon: 'i-lucide-arrow-right-left', back: destinations.movements.href }),
  ...(currentDraft.value ? { back: '/drafts' } : props.back ? { back: props.back } : {}),
}))
const [DefineActions, ReviewActions] = createReusableTemplate()
const lines = computed(() => 'lines' in input.value ? input.value.lines : [])
const rowCount = computed(() => 'observations' in input.value ? input.value.observations.length
  : 'correction' in input.value ? input.value.correction.adjustments?.length ?? 0 : lines.value.length)
const correction = computed(() => 'correction' in input.value ? input.value : undefined)
const correctionRecord = shallowRef<EventRecord>()
const correctionError = shallowRef<ApiError>()
const retryRecord = ref(0)
const originalId = computed(() => unavailable.value || currentDraft.value?.status === 'posted' ? undefined : correction.value?.originalId)
watch([originalId, retryRecord], async ([id], _previous, cleanup) => {
  correctionError.value = undefined
  correctionRecord.value = undefined
  if (!id) return
  if (props.originalRecord?.posted.eventId === id) {
    correctionRecord.value = props.originalRecord
    return
  }
  const controller = new AbortController()
  cleanup(() => controller.abort())
  try {
    const record = await api<EventRecord>(`/events/${id}/record`, { signal: controller.signal })
    if (!controller.signal.aborted) correctionRecord.value = record
  } catch (failure) {
    if (failure instanceof ApiError && failure.status === 401 && handleAccessError(failure)) return
    if (!controller.signal.aborted) correctionError.value = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
  }
}, { immediate: true })
const effectiveAt = computed(() => 'effectiveAt' in input.value ? input.value.effectiveAt : correction.value?.correction.effectiveAt)
const pendingPreference = ref<{ placeId: string | null }>()
const remembered = ref(props.rememberedDestination?.id ?? null)
let requestedPreference: { placeId: string | null } | undefined
const countReview = ref(props.review?.count)
const approvalReview = ref(props.review?.approval)
const reviewVersion = ref(props.review?.version)
let approvalAttempt: { version: number; id: string } | undefined
const needsProposal = computed(() => !!correction.value && correction.value.correction.mode !== 'provenance' || kind === 'count'
  || (kind === 'issue' && 'purpose' in input.value && input.value.purpose !== 'distribution'))
const canProceed = computed(() => workflow.canConfirm.value && !dirty.value && !busy.value && !blocking.value && !pendingPreference.value
  && (!correction.value || correctionRecord.value?.eligibleActions.includes(correction.value.correction.mode)))
const editorReady = computed(() => ready.value && (!recovery.value && !conflict.value || kind === 'receipt' && conflict.value?.status === 'draft')
  && !hasSaveToRetry.value && !pendingPreference.value)
const inlineActions = computed(() => editorReady.value && currentDraft.value?.status !== 'posted'
  && (kind === 'receipt' || kind === 'transfer' || !!props.loanCountOptions || !!correctionRecord.value?.eligibleActions.length))
const fields = computed(() => {
  const match = error.value?.field?.match(/^\/input\/lines\/(\d+)\/(itemId|to|entryUnit|qty|allocations)(?:\/|$)/)
  const names = { itemId: '物品', to: '入库库位', entryUnit: '录入单位', qty: '数量', allocations: '分配明细' }
  if (!match || !error.value?.field) return {}
  return { [error.value.field]: `第 ${Number(match[1]) + 1} 项 · ${names[match[2] as keyof typeof names]}` }
})

function bufferReceipt(next: ReceiptInput, valid: boolean, localInput: { destination: string; clock: string; clockOffset: string; newLots: NewDraftLot[] }) {
  extraError.value = undefined
  const destination = localInput.destination || null
  requestedPreference = destination === remembered.value ? undefined : { placeId: destination }
  workflow.update(next, { valid, local: localInput, newLots: localInput.newLots })
}

async function applyPreference() {
  if (!requestedPreference) return
  const result = await submit(`/preferences/destinations/${kind}`, requestedPreference, 'PUT')
  if (!result) {
    pendingPreference.value = requestedPreference
    return false
  }
  remembered.value = requestedPreference.placeId
  requestedPreference = undefined
  pendingPreference.value = undefined
}

async function savePreference(navigate: EditorNavigate) {
  if (!pendingPreference.value) return
  if (await applyPreference() !== false) navigate(`/drafts/${id.value}`, true)
}

async function save(navigate: EditorNavigate, next: ReceiptInput | TransferInput, newLots: NewDraftLot[], preference?: string | null) {
  extraError.value = undefined
  const first = !saved.value
  if (preference !== undefined && preference !== remembered.value) requestedPreference = { placeId: preference }
  if (!await workflow.persist(navigate, next, newLots)) return false
  dirty.value = false
  if (!first && !pendingPreference.value && !newLots.length) navigate(`/drafts/${id.value}`, true)
  return true
}

function saveTransfer(next: TransferInput, preference?: string | null) {
  return editor.run(async navigate => { await save(navigate, next, [], preference) })
}

function remount() {
  extraError.value = undefined
  editorInput.value = input.value
  editorRevision.value++
}
async function reload() {
  await workflow.reload()
  dirty.value = false
  remount()
}
function reapply() {
  workflow.reapply()
  if (kind === 'receipt' || kind === 'transfer') dirty.value = true
  remount()
}
async function reviewCount() {
  const result = await workflow.review()
  if (result && 'countId' in result) {
    countReview.value = result
    reviewVersion.value = saved.value?.version
  }
}
async function propose() {
  const version = saved.value?.version
  if (version === undefined) return
  if (approvalAttempt?.version !== version) approvalAttempt = { version, id: crypto.randomUUID() }
  const result = await workflow.review(approvalAttempt.id)
  if (result && 'approvalId' in result) {
    approvalReview.value = result
    reviewVersion.value = saved.value?.version
  }
}
</script>

<template>
  <Head :title="title" />
  <DefineActions>
        <UButton v-if="!countEditor && !conflict && !recovery" class="touch" type="button" :disabled="!currentDraft || !canProceed || kind === 'count' && (!countReview || reviewVersion !== currentDraft.version)"
          @click="workflow.confirm">{{ busy ? '正在处理…' : '确认入账' }}</UButton>
        <UButton v-if="currentDraft && !countEditor && !conflict && !recovery && needsProposal && (!approvalReview || reviewVersion !== currentDraft.version)" class="touch" type="button"
          color="neutral" variant="outline" :disabled="!canProceed || kind === 'count' && !countReview" @click="propose">提交审批</UButton>
        <a v-if="currentDraft && countEditor && countReview && reviewVersion === currentDraft.version" class="touch text-link"
          :href="`/counts/${countReview.countId}`">查看盘点审核</a>
        <a v-if="currentDraft && approvalReview && reviewVersion === currentDraft.version" class="touch text-link" :href="`/approvals/${approvalReview.approvalId}`">查看审批</a>
        <a v-if="canProceed" class="text-link touch" :href="`/drafts/${id}/print`">打印已保存版本</a>
        <small v-if="blocking" class="muted">请先完成当前操作。</small>
        <small v-else-if="dirty || workflow.dirty.value" class="muted">请先保存更改。</small>
  </DefineActions>
  <Shell :session="session" :title="title">
    <EditorHeader :title="title" v-bind="heading" />
    <UEmpty v-if="unavailable" title="草稿不可用" description="找不到此草稿，或当前账号的访问权限已变更。" />
    <EditorWorkspace v-else :count="rowCount">
      <p v-if="error" id="draft-error" ref="draftError" tabindex="-1" class="error" role="alert">{{ errorMessage(error, fields) }}</p>
      <NavigationRetry :editor="editor" />
      <section v-if="recovery || conflict" class="panel stack" aria-label="草稿恢复">
        <p v-if="conflict" role="status">当前保存版本为 {{ conflict.version }}。可重新加载，或取回此设备中的更改并重新审核。</p>
        <p v-else>此设备中有上次未完成的编辑。</p>
        <div class="actions">
          <a class="touch text-link" :href="`/drafts/${id}`" @click.prevent="reload">重新加载草稿</a>
          <UButton v-if="conflict?.status !== 'posted'" class="touch" type="button" :disabled="busy" @click="reapply">取回本机输入</UButton>
        </div>
      </section>
      <div v-else-if="hasSaveToRetry" class="panel stack" role="status">
        <p>尚未确认草稿是否保存成功。</p>
        <UButton class="touch w-fit" type="button" :disabled="busy" @click="workflow.save">重试保存</UButton>
      </div>
      <div v-else-if="pendingPreference" class="panel stack">
        <p>草稿已保存。请完成默认库位设置。</p>
        <div class="actions">
          <UButton class="touch" type="button" :disabled="busy" @click="editor.run(savePreference)">重试保存默认库位</UButton>
          <a class="touch text-link" :href="`/drafts/${id}`">返回已保存的草稿</a>
        </div>
      </div>
      <template v-if="editorReady">
        <slot v-if="$slots.editor" name="editor" :draft="workflow" />
        <ReceiptEditor v-else-if="kind === 'receipt' && currentDraft?.status !== 'posted'" :id="id" :key="editorRevision"
          v-model:dirty="dirty" :input="editorInput as ReceiptInput" :item-options="itemOptions" :place-options="placeOptions"
          :session="session" :stage="staged" :display="display" :remembered="rememberedDestination" :catalog-options="catalogOptions"
          :generated-lot-groups="generatedLotGroups" :can-generate-lots="canGenerateLots" :editor="editor" :error="error"
          :saved-version="saved?.version" :conflicted="!!conflict"
          :recovered="(local as { destination: string; clock: string; clockOffset?: string; newLots: NewDraftLot[] } | undefined)"
          :save-draft="save" @validation="showError" @buffer="bufferReceipt">
          <template #actions><ReviewActions /></template>
        </ReceiptEditor>
        <TransferEditor v-else-if="currentDraft?.kind === 'transfer' && currentDraft.status === 'draft'" :key="editorRevision" v-model:dirty="dirty"
          :input="editorInput as TransferInput" :places="placeOptions ?? []" :display="display"
          :remembered="rememberedDestination" :editor="editor" :saved-version="saved?.version" @save="saveTransfer"
          @buffer="workflow.update($event, { valid: $event.lines.every(line => line.to !== line.from) })">
          <template #actions><ReviewActions /></template>
        </TransferEditor>
        <LoanCountEditor v-else-if="loanCountOptions && currentDraft?.status !== 'posted'" :key="editorRevision"
          :workflow="workflow" :options="loanCountOptions" :display="display" :stage="staged">
          <template #actions><ReviewActions /></template>
        </LoanCountEditor>
        <template v-else-if="originalId">
          <template v-if="correctionRecord">
            <a class="touch text-link" :href="`/events/${originalId}`">查看原始单据</a>
            <CorrectionEditor :key="editorRevision" :record="correctionRecord" :workflow="workflow">
              <template #actions><ReviewActions /></template>
            </CorrectionEditor>
          </template>
          <div v-else-if="correctionError" class="panel actions">
            <p class="error" role="alert">{{ errorMessage(correctionError) }}</p>
            <UButton class="touch" type="button" @click="retryRecord++">重试载入原始单据</UButton>
          </div>
          <p v-else role="status">正在载入原始单据…</p>
        </template>
        <section v-else-if="lines.length" class="stack" aria-labelledby="draft-lines">
          <h2 id="draft-lines">物品明细</h2>
          <ol class="stack">
            <li v-for="(line, index) in lines" :key="index" class="panel">
              <dl class="details">
                <template v-if="'itemId' in line">
                  <dt>物品</dt><dd>{{ display?.items[line.itemId]?.name ?? line.itemId }}</dd>
                  <dt>数量</dt><dd>{{ line.qty }} {{ unitName(line.entryUnit) }}</dd>
                </template>
                <template v-else><dt>借用明细</dt><dd>{{ line.loanAllocationId }} · {{ line.qty }}</dd></template>
                <template v-if="'from' in line"><dt>来源库位</dt><dd>{{ placeName(display?.places[line.from]) }}</dd></template>
                <template v-if="'to' in line && line.to"><dt>目标库位</dt><dd>{{ placeName(display?.places[line.to]) }}</dd></template>
                <template v-if="'condition' in line"><dt>状态</dt><dd>{{ conditions[line.condition] }}</dd></template>
                <template v-if="'allocations' in line && line.allocations.length">
                  <dt>分配</dt><dd><ul>
                    <li v-for="(allocation, number) in line.allocations" :key="number">
                      {{ allocation.qty }} {{ allocation.lotId ?? allocation.unitId }}
                    </li>
                  </ul></dd>
                </template>
              </dl>
            </li>
          </ol>
        </section>
        <section v-else-if="currentDraft?.kind === 'count'" class="panel stack">
          <h2>盘点记录</h2>
          <ul><li v-for="(row, index) in currentDraft.input.observations" :key="index">{{ row.key.itemId }} · {{ row.qty }}</li></ul>
          <a v-if="countReview && reviewVersion === currentDraft.version" class="touch text-link" :href="`/counts/${countReview.countId}`">查看盘点审核</a>
          <UButton v-else class="touch w-fit" type="button" :disabled="!canProceed" @click="reviewCount">生成盘点审核</UButton>
        </section>
        <section v-else-if="currentDraft?.kind === 'correction'" class="panel stack">
          <h2>更正原因</h2><p class="verbatim">{{ currentDraft.input.correction.reason }}</p>
          <a class="touch text-link" :href="`/events/${currentDraft.input.originalId}`">查看原始单据</a>
        </section>
      </template>

      <p v-if="notice && kind !== 'receipt'" class="muted" role="status">{{ notice }}</p>
      <div v-if="currentDraft?.eventId" class="actions">
        <a class="text-link touch" :href="`/events/${currentDraft.eventId}/print`">查看打印单据</a>
      </div>
      <EditorActions v-else-if="currentDraft && !inlineActions && !recovery && !conflict && !hasSaveToRetry" :count="rowCount">
        <ReviewActions />
      </EditorActions>
      <template #summary>
        <slot name="summary-context" />
        <p v-if="!rowCount" class="muted">尚未添加物品</p>
        <ul v-else-if="lines.length" class="stack" aria-label="明细摘要">
          <li v-for="(line, index) in lines" :key="index" class="break-anywhere">
            <template v-if="'itemId' in line">{{ display?.items[line.itemId]?.name ?? `第 ${index + 1} 项` }} · {{ line.qty }} {{ unitName(line.entryUnit) }}</template>
            <template v-else>第 {{ index + 1 }} 项 · {{ line.qty }}</template>
          </li>
        </ul>
        <p v-else class="muted">{{ rowCount }} 行</p>
        <section v-if="currentDraft" class="stack" aria-label="草稿信息">
          <dl class="details">
            <dt>草稿编号</dt><dd>{{ currentDraft.id }}</dd>
            <dt>版本</dt><dd>{{ currentDraft.version }}</dd>
            <dt>状态</dt><dd>{{ currentDraft.status === 'draft' ? '待入账' : '已入账' }}</dd>
            <dt>生效时间</dt><dd>{{ effectiveAt ? siteTime(effectiveAt) : '入账时生效' }}</dd>
            <template v-if="'note' in currentDraft.input && currentDraft.input.note"><dt>备注</dt><dd class="verbatim">{{ currentDraft.input.note }}</dd></template>
            <template v-if="currentDraft.kind === 'issue'"><dt>用途</dt><dd>{{ kindName(currentDraft.input.purpose) }}</dd></template>
            <template v-if="currentDraft.kind === 'receipt' && currentDraft.input.declared">
              <dt>申报金额</dt><dd>{{ currentDraft.input.declared.amount }} {{ currentDraft.input.declared.currency }}</dd>
            </template>
          </dl>
          <ul v-if="currentDraft.kind === 'receipt' && currentDraft.input.evidence?.length" aria-label="单据附件">
            <li v-for="attachment in currentDraft.input.evidence" :key="attachment.uploadId">
              {{ attachment.filename }}（{{ attachment.required ? '必需' : '可选' }}）
            </li>
          </ul>
        </section>
      </template>
    </EditorWorkspace>
  </Shell>
</template>
