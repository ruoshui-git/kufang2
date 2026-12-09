<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3'
import { computed, reactive, ref, useTemplateRef, watch } from 'vue'
import Shell from '../OperatorShell.vue'
import DestinationDefault from '../components/DestinationDefault.vue'
import StagePickerReview from '../components/editors/StagePickerReview.vue'
import EditorActions from '../components/editors/EditorActions.vue'
import EditorDisclosure from '../components/editors/EditorDisclosure.vue'
import EditorEffectiveTime from '../components/editors/EditorEffectiveTime.vue'
import EditorHeader from '../components/editors/EditorHeader.vue'
import EditorSelect from '../components/editors/EditorSelect.vue'
import FieldInput from '../components/editors/EditorText.vue'
import EditorWorkspace from '../components/editors/EditorWorkspace.vue'
import { destinations, stockLinks } from '../operatorRoutes'
import MovementSource from '../components/MovementSource.vue'
import OperationAttribution from '../components/OperationAttribution.vue'
import { quantityLessThan } from '../loanCount'
import { movementPickerSources } from '../movementPicker'
import { useStagedOptions } from '../operatorPicker'
import { takeStageHandoff } from '../stageHandoff'
import { placeName } from '../admin'
import { errorMessage, useCommand } from '../api'
import { useDraftEditor } from '../draftEditor'
import { conditions, siteTime, unitName } from '../locale'
import { localInstants, movementTitle, siteInput, traceLabel } from '../movement'
import type { MovementKind, MovementLine, MovementOptions, MovementSourceRow } from '../movement'
import { addQuantity, baseQuantity } from '../receiptQuantity'
import { operationAttribution } from '../trace'
import type { ApprovalDraftReview, Draft, DraftInitial, DraftInput, HoldingKey, OperationAttribution as Attribution, PlaceSummary, ReceiptItem, Session } from '../wire'

const props = defineProps<{
  session: Session
  initial?: DraftInitial
  data?: Draft
  movementOptions: MovementOptions
  rememberedDestination?: PlaceSummary | null
  review?: { version: number; approval: ApprovalDraftReview | null }
}>()

type Input = Attribution & {
  effectiveAt: string | null
  note?: string | null
  purpose?: 'distribution' | 'loss' | 'dispose'
  lines: MovementLine[]
}

const start = (props.data ?? props.initial)!
const initialInput = start.input as Input
const kind = start.kind as MovementKind
const workflow = useDraftEditor({ session: () => props.session, initial: props.initial, saved: props.data, onSaved: rememberDestination })
const { editor, saved, dirty, recovery, conflict, error, unavailable, canConfirm, ready, hasSaveToRetry } = workflow
const { locked, blocking, notice, navigationRetry, retryNavigation } = editor
const preference = useCommand(() => props.session)
const movementErrorSummary = useTemplateRef<HTMLElement>('movementErrorSummary')
const operation = initialInput.purpose === 'loss' || initialInput.purpose === 'dispose' ? initialInput.purpose : kind
const title = movementTitle[operation]
const operationDisplay = {
  issue: { icon: 'i-lucide-arrow-up-from-line', description: '选择来源库存并记录出库数量。' },
  transfer: { icon: 'i-lucide-arrow-right-left', description: '选择来源库存并指定目标库位。' },
  damage: { icon: 'i-lucide-package-x', description: '选择受损物资并记录损坏数量。' },
  repair: { icon: 'i-lucide-wrench', description: '选择待修物资并记录修复数量。' },
  loss: { icon: 'i-lucide-package-minus', description: '核对遗失物资的来源及数量。' },
  dispose: { icon: 'i-lucide-trash-2', description: '选择待处置物资并记录处置原因。' },
}[operation]
const back = computed(() => saved.value ? '/drafts' : operation === 'repair' || canPropose ? stockLinks[3].to : destinations.movements.href)
const isIssue = operation === 'issue'
const canPropose = operation === 'loss' || operation === 'dispose'
const seed = !props.data && (operation === 'issue' || operation === 'transfer')
  ? takeStageHandoff(usePage().url, operation) : null
const staged = useStagedOptions(seed, () => ready.value, movementPickerSources, groups => {
  if (saved.value || recovery.value || conflict.value || unavailable.value) return
  for (const entries of groups) {
    for (const { source, item, expiry } of entries) add(source, item, expiry, true)
  }
})
const attribution = ref(operationAttribution(initialInput))
const receiptPlaces = props.movementOptions.places
const sourcePlace = ref(receiptPlaces.length === 1 ? receiptPlaces[0]!.id : '')
const condition = ref<HoldingKey['condition']>(kind === 'repair' ? 'damaged' : 'fit')
const remembered = ref(props.rememberedDestination?.id ?? '')
const destination = ref(remembered.value)
const note = ref(initialInput.note ?? '')
const originalAt = ref(initialInput.effectiveAt)
const effective = ref(initialInput.effectiveAt ? siteInput(initialInput.effectiveAt) : '')
const offset = ref(initialInput.effectiveAt ? new Date(initialInput.effectiveAt).toISOString() : '')
const display = reactive({
  items: { ...props.movementOptions.display.items },
  places: { ...props.movementOptions.display.places },
  lots: { ...props.movementOptions.display.lots },
  units: { ...props.movementOptions.display.units },
})
const conversions = reactive({ ...props.movementOptions.conversions })
const lotExpiries = reactive({ ...props.movementOptions.lotExpiries })
const rows = ref(initialInput.lines.map(makeRow))
const disabled = computed(() => !ready.value || staged.busy.value || locked.value || !!conflict.value || !!recovery.value || !!saved.value?.eventId)
const instants = computed(() => effective.value ? localInstants(effective.value) : [])
const timeValid = computed(() => !effective.value || !!wireTime())
const attached = ref(props.review?.approval)
const attachedVersion = ref(props.review?.version)
const approvalId = ref(crypto.randomUUID())
const approval = computed(() => attachedVersion.value === saved.value?.version ? attached.value : undefined)
const shownError = computed(() => error.value ?? preference.error.value)
watch([shownError, locked], ([problem, busy]) => {
  if (problem && !busy) movementErrorSummary.value?.focus()
}, { flush: 'post' })
watch(() => saved.value?.version, () => { approvalId.value = crypto.randomUUID() })

function makeRow(line: MovementLine) {
  return {
    id: crypto.randomUUID(), line: JSON.parse(JSON.stringify(line)) as MovementLine,
    maximum: undefined as string | undefined, followsDefault: false,
  }
}

function wireTime() {
  if (!effective.value) return null
  const original = originalAt.value
  if (original && effective.value === siteInput(original) && (!offset.value || offset.value === new Date(original).toISOString())) return original
  return instants.value.length === 1 ? instants.value[0]! : instants.value.find(instant => instant === offset.value) ?? null
}

function entryOptions(line: MovementLine) {
  const item = display.items[line.itemId]
  const base = item?.baseUnit ?? line.entryUnit
  const choices = [{ entryUnit: base, factor: '1' }, ...(conversions[line.itemId] ?? [])]
  return choices.filter((entry, index) => choices.findIndex(option => option.entryUnit === entry.entryUnit) === index)
}
function lineCondition(line: MovementLine) {
  return line.condition ?? (kind === 'repair' ? 'damaged' : 'fit')
}
function baseUnit(line: MovementLine) {
  return display.items[line.itemId]?.baseUnit ?? line.entryUnit
}
function decimal(quantity: string, scale = 6) {
  if (!/^(?:0|[1-9]\d{0,14})(?:\.\d+)?$/.test(quantity)) return null
  return baseQuantity(quantity, '1', scale)
}
function quantityFor(line: MovementLine) {
  const entryScale = props.movementOptions.unitScales[line.entryUnit]
  const qty = decimal(line.qty, entryScale)
  const conversion = entryOptions(line).find(entry => entry.entryUnit === line.entryUnit)
  const scale = props.movementOptions.unitScales[baseUnit(line)]
  return qty && conversion ? baseQuantity(qty, conversion.factor, scale) : null
}
function total(values: string[], scale = 6) {
  let sum = '0'
  for (const value of values) {
    const quantity = decimal(value, scale)
    if (!quantity || quantity === '0') return null
    const next = addQuantity(sum, quantity)
    if (!next) return null
    sum = next
  }
  return sum
}
function validLine(line: MovementLine) {
  const expected = quantityFor(line)
  const scale = props.movementOptions.unitScales[baseUnit(line)]
  return !!expected && expected !== '0' && (kind !== 'transfer' || !!line.to && line.to !== line.from)
    && total(line.allocations.map(allocation => allocation.qty), scale) === expected
    && line.allocations.every(allocation => (!allocation.unitId || decimal(allocation.qty) === '1')
      && (lineCondition(line) === 'fit' || total((allocation.damageFrom ?? []).map(portion => portion.qty), scale) === decimal(allocation.qty, scale)))
}
const valid = computed(() => rows.value.length > 0 && rows.value.length <= 1000 && timeValid.value
  && !note.value.includes('\0') && rows.value.every(row => validLine(row.line)))
const canSave = computed(() => hasSaveToRetry.value || (valid.value
  && (!saved.value || dirty.value || (kind === 'transfer' && destination.value !== remembered.value))))
const attributionPlaces = computed(() => [...new Set(rows.value.flatMap(({ line }) => [line.from, ...(line.to ? [line.to] : [])]))].sort())

function buffer() {
  const next: Input = {
    ...initialInput, ...attribution.value, note: note.value || null,
    effectiveAt: wireTime(), lines: rows.value.map(({ line }) => line),
  }
  workflow.update(next as DraftInput, {
    valid: valid.value, local: { effective: effective.value, offset: offset.value, destination: destination.value },
  })
}
async function save() {
  if (!canSave.value) return
  if (!hasSaveToRetry.value) buffer()
  await editor.run(async navigate => {
    const existing = saved.value
    if (dirty.value || hasSaveToRetry.value) {
      if (!await workflow.persist(navigate)) return
    } else if (!await rememberDestination()) return

    if (existing && kind === 'transfer' && destination.value === remembered.value) {
      navigate('/drafts/' + existing.id, true)
    }
  })
}
async function rememberDestination() {
  if (kind !== 'transfer' || remembered.value === destination.value) return true
  const result = await preference.submit('/preferences/destinations/transfer', { placeId: destination.value || null }, 'PUT')
  if (!result) return false
  remembered.value = destination.value
  return true
}

function changeDestination(value: string) {
  destination.value = value
  for (const { line, followsDefault } of rows.value) {
    if (followsDefault) line.to = value === line.from ? '' : value
  }
  buffer()
}
function chooseDestination(row: ReturnType<typeof makeRow>, value: string) {
  row.followsDefault = value === ''
  row.line.to = row.followsDefault && destination.value !== row.line.from ? destination.value : value
  buffer()
}
function defaultDestinationLabel(line: MovementLine) {
  if (!destination.value || destination.value === line.from) return '请选择目标库位'
  const place = receiptPlaces.find(option => option.id === destination.value)
  return '使用默认目标库位 · ' + placeName(place)
}
function allDestinations(line: MovementLine) {
  const choices = receiptPlaces.filter(place => place.id !== line.from)
  const existing = line.to && display.places[line.to]
  if (existing && !choices.some(place => place.id === existing.id)) return [{ ...existing, selectable: false }, ...choices]
  return choices
}

function add(source: MovementSourceRow, item: ReceiptItem, expiry: string | null, rechecked = false) {
  if ((!rechecked && disabled.value) || rows.value.length >= 1000) return
  const { itemId, placeId, lotId, unitId, baseUnit: entryUnit, arrivalId } = source
  display.items[itemId] = { name: item.name, code: item.code, baseUnit: entryUnit }
  const place = receiptPlaces.find(option => option.id === placeId)
  if (place) display.places[placeId] = place
  if (lotId) {
    display.lots[lotId] = source.trace
    lotExpiries[lotId] = expiry
  }
  if (unitId) display.units[unitId] = source.trace
  conversions[itemId] = item.conversions
  const qty = quantityLessThan(source.remaining, '1') ? source.remaining : '1'
  const line: MovementLine = {
    itemId, from: placeId, entryUnit, qty,
    allocations: [{ lotId, unitId, qty, ...(arrivalId ? { damageFrom: [{ deltaId: arrivalId, qty }] } : {}) }],
  }
  if (kind === 'transfer' || kind === 'issue') line.condition = source.condition
  if (kind === 'transfer') line.to = destination.value !== placeId ? destination.value : ''
  if (kind === 'damage' || kind === 'repair') line.to = placeId
  if (isIssue) line.confirmExpired = false
  rows.value.push({ ...makeRow(line), maximum: source.remaining, followsDefault: kind === 'transfer' })
  buffer()
}
function editQty(line: MovementLine, value: string) {
  line.qty = value
  const allocation = line.allocations.length === 1 ? line.allocations[0] : undefined
  if (allocation && (allocation.damageFrom?.length ?? 0) < 2) {
    const base = quantityFor(line)
    if (base !== null) {
      allocation.qty = base
      const portion = allocation.damageFrom?.[0]
      if (portion) portion.qty = base
    }
  }
  buffer()
}
function remove(index: number) {
  rows.value.splice(index, 1)
  buffer()
}
function expired(line: MovementLine) {
  const civilDate = effective.value.slice(0, 10) || siteInput(new Date().toISOString()).slice(0, 10)
  return line.allocations.some(({ lotId }) => lotId && lotExpiries[lotId] && civilDate > lotExpiries[lotId]!)
}
function expiryChanged() {
  offset.value = ''
  for (const { line } of rows.value) {
    if (line.confirmExpired) line.confirmExpired = false
  }
  buffer()
}

async function reload() {
  await workflow.reload()
  if (!unavailable.value) location.replace(`/drafts/${workflow.id.value}`)
}
function reapply() {
  workflow.reapply()
  const input = workflow.input.value as Input
  const local = workflow.local.value as { effective?: string; offset?: string; destination?: string } | undefined
  originalAt.value = input.effectiveAt
  rows.value = input.lines.map(makeRow)
  note.value = input.note ?? ''
  effective.value = local?.effective ?? (input.effectiveAt ? siteInput(input.effectiveAt) : '')
  offset.value = local?.offset ?? (input.effectiveAt ? new Date(input.effectiveAt).toISOString() : '')
  destination.value = local?.destination ?? remembered.value
  attribution.value = operationAttribution(input)
  buffer()
}
async function propose() {
  const result = await workflow.review(approvalId.value)
  if (result && 'approvalId' in result) {
    attached.value = result
    attachedVersion.value = saved.value?.version
  }
}
const errorText = computed(() => {
  const problem = shownError.value
  if (!problem) return ''
  const labels: Record<string, string> = {}
  const line = /^\/lines\/(\d+)/.exec(problem.field ?? '')
  if (line && problem.field) labels[problem.field] = `第 ${Number(line[1]) + 1} 项`
  return problem.code === 'EXPIRED_CONFIRMATION_REQUIRED'
    ? `${line ? labels[problem.field!] + ' · ' : ''}请确认发放已过期批次。`
    : errorMessage(problem, labels)
})
</script>

<template>
  <Head :title="saved ? `审核${title}草稿` : title" />
  <Shell :session="session" :title="saved ? `审核${title}草稿` : title">
    <EditorHeader :title="saved ? `审核${title}草稿` : title" :back="back" v-bind="operationDisplay" />
    <UEmpty v-if="unavailable" title="草稿不可用" description="找不到此草稿，或您已失去查看权限。" />
    <EditorWorkspace v-else :count="rows.length">
      <StagePickerReview :busy="staged.busy.value" :message="staged.message.value" :count="staged.resolved.value.length"
        @accept="staged.accept" @cancel="staged.cancel" />
      <section v-if="saved?.eventId" class="panel stack">
        <p>此草稿已入账。</p>
        <a class="text-link touch" :href="`/events/${saved.eventId}/print`">打印凭证</a>
      </section>
      <template v-else>
        <form class="stack" aria-label="编辑库存草稿" @submit.prevent="save">
          <EditorEffectiveTime id="movement-effective" v-model="effective" :disabled="disabled" :invalid="!timeValid" @update:model-value="expiryChanged">
            <p v-if="!instants.length" role="status">该时刻在纽约当地不存在，请选择其他时间。</p>
            <EditorSelect v-else-if="instants.length > 1" id="movement-offset" v-model="offset" :disabled="disabled"
              label="重复的当地时间，请选择时区偏移" placeholder="请选择一个时刻"
              :items="instants.map(value => ({ value, label: `${siteTime(value)} · ${value.slice(11, 19)} UTC` }))" @update:model-value="buffer" />
          </EditorEffectiveTime>
          <DestinationDefault v-if="kind === 'transfer'" :model-value="destination" :places="receiptPlaces" :disabled="disabled"
            @update:model-value="changeDestination" />
          <MovementSource v-model:place="sourcePlace" :places="receiptPlaces" :condition="condition" :allow-damaged="kind === 'transfer' || canPropose"
            :mode="operation" :fefo="isIssue" :as-of="wireTime()" :editor="editor" :disabled="disabled"
            @condition="condition = $event" @select="(source, item, expiry) => add(source, item, expiry)" />
          <section v-if="rows.length" class="stack" aria-labelledby="line-title">
            <h2 id="line-title">{{ kind === 'transfer' ? '调拨明细' : '作业明细' }}</h2>
            <fieldset v-for="(row, index) in rows" :key="row.id" class="panel stack" :disabled="disabled" :aria-label="display.items[row.line.itemId]?.name ?? '物品'">
              <h3 class="break-anywhere">{{ display.items[row.line.itemId]?.name ?? '物品' }}</h3>
              <p class="break-anywhere">{{ placeName(display.places[row.line.from]) }} · {{ conditions[lineCondition(row.line)] }}</p>
              <div class="fields">
                <FieldInput :id="`movement-qty-${row.id}`" :model-value="row.line.qty" label="录入数量" inputmode="decimal"
                  @update:model-value="editQty(row.line, $event)" />
                <EditorSelect :id="`movement-unit-${row.id}`" v-model="row.line.entryUnit" label="录入单位" :disabled="disabled"
                  :items="[...new Set([row.line.entryUnit, ...entryOptions(row.line).map(unit => unit.entryUnit)])].map(value => ({ value, label: unitName(value) }))"
                  @update:model-value="editQty(row.line, row.line.qty)" />
                <EditorSelect v-if="kind === 'transfer'" :id="`transfer-to-${row.id}`" label="目标库位" :disabled="disabled"
                  :model-value="row.followsDefault ? '' : row.line.to ?? ''"
                  :items="[{ value: '', label: defaultDestinationLabel(row.line) },
                    ...allDestinations(row.line).map(place => ({ value: place.id, label: placeName(place), disabled: !place.selectable }))]"
                  @update:model-value="chooseDestination(row, $event)" />
              </div>
              <p v-if="row.maximum">查找时可用 {{ row.maximum }} {{ unitName(baseUnit(row.line)) }}</p>
              <p v-if="row.line.to && (kind === 'damage' || kind === 'repair')" class="break-anywhere">
                目标库位 {{ placeName(display.places[row.line.to]) }} · {{ conditions[kind === 'damage' ? 'damaged' : 'fit'] }}
              </p>
              <ul class="stack" aria-label="基本单位分配">
                <li v-for="(allocation, allocationIndex) in row.line.allocations" :key="allocationIndex" class="stack">
                  <p class="break-anywhere">{{ traceLabel(display, allocation) || '基本单位' }} · {{ allocation.qty }} {{ unitName(baseUnit(row.line)) }}</p>
                  <FieldInput v-if="row.line.allocations.length > 1 || (allocation.damageFrom?.length ?? 0) > 1"
                    :id="`allocation-${row.id}-${allocationIndex}`" v-model="allocation.qty" label="分配数量（基本单位）" inputmode="decimal" @update:model-value="buffer" />
                  <template v-for="(portion, portionIndex) in allocation.damageFrom" :key="portion.deltaId">
                    <FieldInput v-if="(allocation.damageFrom?.length ?? 0) > 1 || row.line.allocations.length > 1"
                      :id="`portion-${row.id}-${allocationIndex}-${portionIndex}`" v-model="portion.qty"
                      :label="`损坏批段 ${portion.deltaId} 的数量`" inputmode="decimal" @update:model-value="buffer" />
                    <p v-else>损坏批段 {{ portion.deltaId }} · {{ portion.qty }}</p>
                  </template>
                </li>
              </ul>
              <UCheckbox v-if="isIssue && (expired(row.line) || row.line.confirmExpired || (error?.code === 'EXPIRED_CONFIRMATION_REQUIRED' && error.field === `/lines/${index}/confirmExpired`))"
                :model-value="!!row.line.confirmExpired" label="确认发放此明细中的已过期批次" :disabled="disabled"
                @update:model-value="row.line.confirmExpired = $event === true; buffer()" />
              <UButton class="touch w-fit" type="button" color="neutral" variant="outline" @click="remove(index)">移除此项</UButton>
            </fieldset>
          </section>
          <EditorDisclosure label="补充记录" :description="kind === 'transfer' ? '活动、人员与备注' : undefined">
            <FieldInput id="movement-note" v-model="note" :label="isIssue ? '发放用途或备注' : '原因或备注'"
              :disabled="disabled" @update:model-value="buffer" />
            <OperationAttribution v-if="kind === 'transfer'" :model-value="attribution" operation="transfer" :place-ids="attributionPlaces"
              :editor="editor" :disabled="disabled" @update:model-value="attribution = $event; buffer()" />
          </EditorDisclosure>
          <p v-if="saved && dirty" class="muted">保存当前修改后再审核入账。</p>
          <EditorActions :count="rows.length">
            <UButton class="touch" type="submit" color="neutral" variant="outline"
              :disabled="disabled || !!blocking || !canSave">保存草稿</UButton>
            <template v-if="!(saved && !dirty && approval)">
              <UButton v-if="error?.code !== 'APPROVAL_REQUIRED'" class="touch" type="button" :disabled="!canConfirm || locked || !!blocking || dirty"
                @click="workflow.confirm">确认入账</UButton>
              <UButton v-if="canPropose && saved && !dirty" class="touch" type="button" color="neutral" variant="outline"
                :disabled="!canConfirm || locked || !!blocking" @click="propose">提交审批</UButton>
            </template>
            <UButton v-else-if="approval" class="touch" color="neutral" variant="outline" :to="`/approvals/${approval.approvalId}`" external>查看审批</UButton>
          </EditorActions>
        </form>
      </template>
      <p v-if="shownError" ref="movementErrorSummary" tabindex="-1" class="error" role="alert">{{ errorText }}</p>
      <p v-if="notice" role="status">{{ notice }}</p>
      <div v-if="conflict || recovery" class="panel stack">
        <p v-if="conflict">草稿已更新至版本 {{ conflict.version }}。</p>
        <p v-else>此浏览器中有尚未保存的修改。</p>
        <div class="actions">
          <a v-if="saved" class="text-link touch" :href="`/drafts/${saved.id}`" @click.prevent="reload">重新加载草稿</a>
          <UButton v-else class="touch" type="button" :disabled="locked" @click="workflow.reload">放弃本机修改</UButton>
          <UButton v-if="conflict?.status !== 'posted'" class="touch" type="button" :disabled="locked" @click="reapply">恢复本机修改</UButton>
        </div>
      </div>
      <UButton v-if="navigationRetry" class="touch w-fit" type="button" @click="retryNavigation">继续打开记录</UButton>
      <template #summary>
        <p v-if="!rows.length" class="muted">尚未添加物品</p>
        <ul v-else class="stack" aria-label="明细摘要">
          <li v-for="row in rows" :key="row.id" class="break-anywhere">
            {{ display.items[row.line.itemId]?.name ?? '物品' }} · {{ row.line.qty }} {{ unitName(row.line.entryUnit) }}
          </li>
        </ul>
        <section v-if="saved" class="stack" aria-labelledby="review-version">
          <h3 id="review-version">入账审核 · 版本 {{ saved.version }}</h3>
          <p v-if="(saved.input as Input).note" class="break-anywhere">{{ (saved.input as Input).note }}</p>
          <p v-if="(saved.input as Input).effectiveAt">生效时间 {{ siteTime((saved.input as Input).effectiveAt!) }}</p>
          <a v-if="!dirty && !saved.eventId" class="text-link touch" :href="`/drafts/${saved.id}/print`">打印草稿</a>
        </section>
      </template>
    </EditorWorkspace>
  </Shell>
</template>
