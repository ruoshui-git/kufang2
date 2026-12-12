<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import type { TableColumn } from '@nuxt/ui'
import { numericColumn } from '../components/tableColumns'
import { computed, ref, watch } from 'vue'
import Shell from '../OperatorShell.vue'
import DetailHeader from '../components/DetailHeader.vue'
import ListDate from '../components/ListDate.vue'
import IntakeEvidenceList from '../components/IntakeEvidenceList.vue'
import EventMedia from '../components/media/EventMedia.vue'
import type { EventMediaData } from '../media'
import { ApiError, errorMessage, handleAccessError, useCommand } from '../api'
import { stagedImage } from '../recordEvidence'
import { conditions, recordStates } from '../locale'
import { detailUnitName } from '../components/detailLabels'
import type { EventRecord, Session } from '../wire'

const props = defineProps<{ data: EventRecord; session: Session; media?: EventMediaData | null;
  unitLabels: Record<string, string>; openingUnitLabels?: Record<string, string> }>()
const { error, showError, submit } = useCommand(() => props.session)
const file = ref<File>()
const uploading = ref(false)
const staged = ref<{ uploadId: string; filename: string }>()
let uploadKey = crypto.randomUUID()
const eventPath = `/events/${props.data.posted.eventId}`
const back = new URLSearchParams(window.location.search).get('back') ?? ''
const historyPath = /^\/browse\/movements(?:\?|#|$)/.test(back) ? back : '/browse/movements?profile=operator'
const relationship: Record<string, string> = { original: '原始单据', reverse: '撤销', correction: '更正', provenance: '补充说明',
  replacement: '替代单据', replaced_correction: '被替代的更正', opening_predecessor: '前一份期初单',
  opening_successor: '后一份期初单', custody_recovery: '收回物品' }
const peopleRoles: Record<string, string> = { activity: '活动', recorder: '录入人', handler: '经手人', witness: '见证人' }

watch(file, () => {
  staged.value = undefined
  uploadKey = crypto.randomUUID()
}, { flush: 'sync' })
async function attach() {
  if (!file.value || uploading.value) return
  uploading.value = true
  try {
    staged.value ??= await stagedImage(file.value, props.session, uploadKey)
    if (await submit(`${eventPath}/signed-evidence`, staged.value)) window.location.replace(window.location.href)
    else if (error.value?.code === 'FILE_REQUIRED') {
      staged.value = undefined
      uploadKey = crypto.randomUUID()
    }
  } catch (failure) {
    const problem = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
    if (!handleAccessError(problem)) await showError(problem)
  } finally {
    uploading.value = false
  }
}
function place(id: string) {
  return props.data.places.find(row => row.id === id)?.path.join(' / ') ?? id
}
const documentNames: Record<string, string> = { receipt: '入库单', issue: '出库单', transfer: '调拨单', checkout: '借出单', distribution: '出库单', settle: '归还结算单', settlement: '归还结算单', damage: '损坏登记单', repair: '修复单', count: '盘点单', opening: '期初单', opening_declaration: '期初单', reverse: '撤销单', correction: '更正单', provenance: '补充说明单', custody_recovery: '收回单', dispose: '处置单', loss: '盘亏单', stock_loss: '盘亏单' }
const title = computed(() => `${documentNames[props.data.posted.kind] ?? '业务单据'} ${props.data.posted.eventId}`)
const unit = (code: string) => detailUnitName(code, props.unitLabels)
const allocationColumns: TableColumn<EventRecord['lines'][number]['allocations'][number]>[] = [
  { id: 'trace', header: '批次 / 单件' }, { id: 'legs', header: '库位与变化' }, numericColumn('qty', '数量'),
]
const countColumns: TableColumn<NonNullable<EventRecord['count']>['rows'][number]>[] = [
  { accessorKey: 'itemName', header: '物品', meta: { class: { td: 'whitespace-normal min-w-28' } } }, { id: 'place', header: '库位' },
  numericColumn('baseline', '账面'), numericColumn('observed', '实存'), numericColumn('difference', '差异'), { id: 'reason', header: '原因' },
]
const openingColumns: TableColumn<NonNullable<EventRecord['opening']>['before'][number]>[] = [
  { id: 'item', header: '物品' }, { id: 'place', header: '库位' }, { id: 'condition', header: '状态' }, numericColumn('qty', '数量'),
]
const linkColumns: TableColumn<EventRecord['links'][number]>[] = [
  { id: 'id', header: '单据' }, { id: 'effectiveAt', header: '生效时间' }, { accessorKey: 'actorId', header: '操作人' }, { id: 'reason', header: '原因' },
]
</script>

<template>
  <Head :title="title" />
  <Shell :session="session" :title="title">
    <DetailHeader :title="title" :back="{ label: '业务记录', to: historyPath }"
      :primary="{ label: '打印单据', to: `${eventPath}/print`, icon: 'i-lucide-printer' }"
      :actions="data.eligibleActions.length ? [{ label: '更正单据', to: `${eventPath}/correct`, external: true, icon: 'i-lucide-pencil' }] : []" />
    <UCard data-detail-event-summary>
      <dl class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <div><dt>状态</dt><dd><UBadge :color="data.state === 'posted' ? 'primary' : 'neutral'" variant="soft">{{ recordStates[data.state] }}</UBadge></dd></div>
        <div><dt>操作人</dt><dd class="break-anywhere">{{ data.actorId }}</dd></div>
        <div><dt>生效时间</dt><dd><ListDate :value="data.posted.effectiveAt" show-time /></dd></div>
        <div><dt>记录时间</dt><dd><ListDate :value="data.posted.recordedAt" show-time /></dd></div>
        <div v-if="data.approverId"><dt>审批人</dt><dd class="break-anywhere">{{ data.approverId }}</dd></div>
        <div v-if="data.source"><dt>来源</dt><dd class="break-anywhere">{{ data.source }}</dd></div>
        <div v-if="data.receiptPurpose"><dt>用途</dt><dd class="break-anywhere">{{ data.receiptPurpose }}</dd></div>
        <div v-if="data.donorId"><dt>捐赠人</dt><dd class="break-anywhere">{{ data.donorId }}</dd></div>
        <div v-if="data.declared"><dt>申报金额</dt><dd>{{ data.declared.amount }} {{ data.declared.currency }}</dd></div>
        <template v-for="(person, role) in data.attribution" :key="role">
          <div v-if="person"><dt>{{ peopleRoles[role] }}</dt><dd class="break-anywhere">{{ person.label }}</dd></div>
        </template>
        <div v-if="data.places.length" class="col-span-full"><dt>入账库位</dt><dd><ul class="flex flex-wrap gap-x-4 gap-y-1">
          <li v-for="row in data.places" :key="row.id"><ULink :to="`/places/${row.id}`" external class="text-link">{{ row.path.join(' / ') }}</ULink></li>
        </ul></dd></div>
        <div v-if="data.reason" class="col-span-full"><dt>原因</dt><dd class="verbatim">{{ data.reason }}</dd></div>
        <div v-if="data.note" class="col-span-full"><dt>备注</dt><dd class="verbatim">{{ data.note }}</dd></div>
      </dl>
    </UCard>
    <UCard v-if="data.lines.length" data-detail-event-lines>
      <template #header><h2>物品明细</h2></template>
      <ol class="grid gap-4 divide-y divide-default">
        <li v-for="(line, index) in data.lines" :key="index" class="min-w-0 space-y-2 pb-4 last:pb-0">
          <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h3 class="break-anywhere">{{ line.itemName }}</h3>
            <p class="tabular-nums">{{ line.entryQty }} {{ unit(line.entryUnit) }}<template v-if="line.entryUnit !== line.baseUnit || line.factor !== '1'">
              × {{ line.factor }} = {{ line.baseQty }} {{ unit(line.baseUnit) }}
            </template></p>
          </div>
          <UTable v-if="line.allocations.length" :data="line.allocations" :columns="allocationColumns" :caption="line.itemName"
            role="region" :aria-label="line.itemName" tabindex="0" :ui="{ caption: 'sr-only' }">
            <template #trace-cell="{ row }">
              <p v-if="row.original.lotCode">批次 {{ row.original.lotCode }} · 版本 {{ row.original.lotRevision }}</p>
              <p v-if="row.original.assetTag">单件 {{ row.original.assetTag }}</p>
              <p v-if="row.original.expiryFirst">有效期 <ListDate :value="row.original.expiryFirst" /><template v-if="row.original.expiryLast && row.original.expiryLast !== row.original.expiryFirst"> 至 <ListDate :value="row.original.expiryLast" /></template></p>
              <span v-if="!row.original.lotCode && !row.original.assetTag">—</span>
            </template>
            <template #legs-cell="{ row }">
              <p v-for="leg in row.original.legs" :key="`${leg.placeId}:${leg.condition}`">{{ place(leg.placeId) }} · {{ conditions[leg.condition] }} · {{ leg.delta }} {{ unit(line.baseUnit) }}</p>
              <p v-if="row.original.loan" class="break-anywhere">
                借用人 {{ row.original.loan.borrowerId }} · {{ place(row.original.loan.sourcePlaceId) }}
                <template v-if="row.original.loan.activity"> · {{ row.original.loan.activity.label }}</template>
                <ULink v-if="row.original.loan.checkoutId && row.original.loan.checkoutId !== data.posted.eventId" :to="`/loans/${row.original.loan.checkoutId}`" external class="text-link">借出单</ULink>
              </p>
            </template>
            <template #qty-cell="{ row }">{{ row.original.qty }} {{ unit(line.baseUnit) }}</template>
          </UTable>
        </li>
      </ol>
    </UCard>
    <UCard v-if="data.count">
      <template #header><h2>盘点结果</h2></template>
      <p class="mb-2 text-muted"><ListDate :value="data.count.observedAt" show-time /></p>
      <UTable v-if="data.count.rows.length" :data="data.count.rows" :columns="countColumns" caption="盘点结果"
        role="region" aria-label="盘点结果" tabindex="0" :ui="{ caption: 'sr-only' }">
        <template #place-cell="{ row }">{{ place(row.original.key.placeId) }}</template>
        <template #baseline-cell="{ row }">{{ row.original.baseline }} {{ unit(row.original.baseUnit) }}</template>
        <template #observed-cell="{ row }">{{ row.original.observed === null ? '—' : `${row.original.observed} ${unit(row.original.baseUnit)}` }}</template>
        <template #difference-cell="{ row }">{{ row.original.difference === null ? '—' : `${row.original.difference} ${unit(row.original.baseUnit)}` }}</template>
        <template #reason-cell="{ row }">{{ row.original.reason ?? '—' }}</template>
      </UTable>
      <UEmpty v-else icon="i-lucide-clipboard-check" title="暂无盘点明细" />
    </UCard>
    <UCard v-if="data.opening">
      <template #header><h2>期初库存</h2></template>
      <div class="stack">
        <section v-for="(rows, name) in { '替换前': data.opening.before, '替换后': data.opening.target }" :key="name" class="stack">
          <h3>{{ name }}</h3>
          <UTable v-if="rows.length" :data="rows" :columns="openingColumns" :caption="name"
            role="region" :aria-label="name" tabindex="0" :ui="{ caption: 'sr-only' }">
            <template #item-cell="{ row }">{{ row.original.key.itemId }}</template>
            <template #place-cell="{ row }">{{ place(row.original.key.placeId) }}</template>
            <template #condition-cell="{ row }">{{ conditions[row.original.key.condition] }}</template>
            <template #qty-cell="{ row }">{{ row.original.qty }} {{ openingUnitLabels?.[row.original.key.itemId] }}</template>
          </UTable>
          <UEmpty v-else icon="i-lucide-package" title="无库存" />
        </section>
      </div>
    </UCard>
    <UCard v-if="data.links.length">
      <template #header><h2>关联单据</h2></template>
      <UTable :data="data.links" :columns="linkColumns" caption="关联单据"
        role="region" aria-label="关联单据" tabindex="0" :ui="{ caption: 'sr-only' }">
        <template #id-cell="{ row }"><ULink :to="`/events/${row.original.id}`" external class="text-link">{{ relationship[row.original.relation] ?? '关联单据' }} {{ row.original.id }}</ULink></template>
        <template #effectiveAt-cell="{ row }"><ListDate :value="row.original.effectiveAt" show-time /></template>
        <template #reason-cell="{ row }">{{ row.original.reason ?? '—' }}</template>
      </UTable>
    </UCard>
    <IntakeEvidenceList parent-type="event" :id="data.posted.eventId" />
    <EventMedia v-if="media" :data="media" :session="session" :signed="data.attachments" />
    <UCard v-if="!media && data.attachments.length">
      <template #header><h2>单据附件</h2></template>
      <ul class="stack">
        <li v-for="attachment in data.attachments" :key="attachment.id">
          <a class="touch text-link break-anywhere" :href="`/api/v1/attachments/${attachment.id}/original`">{{ attachment.filename }}</a>
          <p v-if="attachment.attachedAt">签署副本 · <ListDate :value="attachment.attachedAt" show-time /> · {{ attachment.actorId }}</p>
        </li>
      </ul>
    </UCard>
    <UCard v-if="data.canAttachSignedCopy">
      <template #header><h2>签署副本</h2></template>
      <form class="stack" @submit.prevent="attach">
        <label for="signed-copy" class="sr-only">附加签署副本（JPEG 或 PNG）</label>
        <UFileUpload id="signed-copy" v-model="file" accept="image/jpeg,image/png" label="选择签署副本" description="JPEG 或 PNG"
          layout="list" position="outside" :disabled="uploading" />
        <p v-if="error" ref="errorSummary" class="error" tabindex="-1" role="alert">{{ errorMessage(error) }}</p>
        <UButton class="touch w-fit" type="submit" :disabled="!file" :loading="uploading">添加签署副本</UButton>
      </form>
    </UCard>
  </Shell>
</template>
