<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { ref } from 'vue'
import Shell from '../OperatorShell.vue'
import EventMedia from '../components/media/EventMedia.vue'
import type { EventMediaData } from '../media'
import { ApiError, errorMessage, handleAccessError, useCommand } from '../api'
import { stagedImage } from '../recordEvidence'
import { conditions, kindName, recordStates, siteTime, unitName } from '../locale'
import type { EventRecord, Session } from '../wire'

const props = defineProps<{ data: EventRecord; session: Session; media?: EventMediaData | null }>()
const { error, showError, submit } = useCommand(() => props.session)
const file = ref<File>()
const uploading = ref(false)
const staged = ref<{ uploadId: string; filename: string }>()
let uploadKey = crypto.randomUUID()
const eventPath = `/events/${props.data.posted.eventId}`
const back = new URLSearchParams(window.location.search).get('back') ?? ''
const historyPath = /^\/events(?:\?|#|$)/.test(back) ? back : '/events'
const relationship: Record<string, string> = { original: '原始凭证', reverse: '撤销', correction: '更正', provenance: '补充说明',
  replacement: '替代凭证', replaced_correction: '被替代的更正', opening_predecessor: '前一份期初凭证',
  opening_successor: '后一份期初凭证', custody_recovery: '收回物品' }
const peopleRoles: Record<string, string> = { activity: '活动', recorder: '录入人', handler: '经手人', witness: '见证人' }

function select(event: Event) {
  file.value = (event.target as HTMLInputElement).files?.[0]
  staged.value = undefined
  uploadKey = crypto.randomUUID()
}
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
</script>

<template>
  <Head title="业务凭证" />
  <Shell :session="session">
    <h1>{{ kindName(data.posted.kind) }}凭证 {{ data.posted.eventId }}</h1>
    <div class="actions">
      <a class="touch text-link" :href="historyPath">业务记录</a>
      <a class="touch text-link" :href="`${eventPath}/print`">打印凭证</a>
      <a v-if="data.eligibleActions.length" class="touch text-link" :href="`${eventPath}/correct`">更正凭证</a>
    </div>
    <dl class="panel details">
      <dt>状态</dt><dd>{{ recordStates[data.state] }}</dd>
      <dt>操作人</dt><dd>{{ data.actorId }}</dd>
      <template v-if="data.approverId"><dt>审批人</dt><dd>{{ data.approverId }}</dd></template>
      <dt>生效时间</dt><dd>{{ siteTime(data.posted.effectiveAt) }}</dd>
      <dt>记录时间</dt><dd>{{ siteTime(data.posted.recordedAt) }}</dd>
      <template v-if="data.reason"><dt>原因</dt><dd class="verbatim">{{ data.reason }}</dd></template>
      <template v-if="data.note"><dt>备注</dt><dd class="verbatim">{{ data.note }}</dd></template>
      <template v-if="data.source"><dt>来源</dt><dd>{{ data.source }}</dd></template>
      <template v-if="data.receiptPurpose"><dt>用途</dt><dd>{{ data.receiptPurpose }}</dd></template>
      <template v-if="data.donorId"><dt>捐赠人</dt><dd>{{ data.donorId }}</dd></template>
      <template v-if="data.declared"><dt>申报金额</dt><dd>{{ data.declared.amount }} {{ data.declared.currency }}</dd></template>
      <template v-for="(person, role) in data.attribution" :key="role">
        <template v-if="person"><dt>{{ peopleRoles[role] }}</dt><dd>{{ person.label }}</dd></template>
      </template>
      <dt>入账库位</dt><dd><ul><li v-for="row in data.places" :key="row.id">{{ row.path.join(' / ') }}</li></ul></dd>
    </dl>
    <section v-if="data.lines.length" class="stack">
      <h2>物品明细</h2>
      <ol class="stack">
        <li v-for="(line, index) in data.lines" :key="index" class="panel stack">
          <h3>{{ line.itemName }}</h3>
          <p>{{ line.entryQty }} {{ unitName(line.entryUnit) }} × {{ line.factor }} = {{ line.baseQty }} {{ unitName(line.baseUnit) }}</p>
          <ul class="stack">
            <li v-for="(row, n) in line.allocations" :key="n">
              <p>{{ row.qty }} {{ unitName(line.baseUnit) }}<template v-if="row.lotCode"> · 批次 {{ row.lotCode }} · 版本 {{ row.lotRevision }}</template>
                <template v-if="row.assetTag"> · 单件 {{ row.assetTag }}</template></p>
              <p v-if="row.expiryLast">有效期 {{ row.expiryFirst }} 至 {{ row.expiryLast }}</p>
              <p v-for="leg in row.legs" :key="`${leg.placeId}:${leg.condition}`">{{ place(leg.placeId) }} · {{ conditions[leg.condition] }} · {{ leg.delta }}</p>
              <p v-if="row.loan" class="break-anywhere">
                借用人 {{ row.loan.borrowerId }} · {{ place(row.loan.sourcePlaceId) }}
                <span v-if="row.loan.activity"> · {{ row.loan.activity.label }}</span>
                <a v-if="row.loan.checkoutId && row.loan.checkoutId !== data.posted.eventId" class="touch text-link" :href="`/loans/${row.loan.checkoutId}`">借出凭证</a>
              </p>
            </li>
          </ul>
        </li>
      </ol>
    </section>
    <section v-if="data.count" class="panel stack">
      <h2>盘点结果</h2>
      <p>{{ siteTime(data.count.observedAt) }}</p>
      <ul class="stack">
        <li v-for="(row, index) in data.count.rows" :key="index">
          {{ row.itemName }} · {{ place(row.key.placeId) }} · 账面 {{ row.baseline }} · 实存 {{ row.observed ?? '—' }}
          · 差异 {{ row.difference ?? '—' }} {{ unitName(row.baseUnit) }}
          <p v-if="row.reason">{{ row.reason }}</p>
        </li>
      </ul>
    </section>
    <section v-if="data.opening" class="panel stack">
      <h2>期初库存</h2>
      <template v-for="(rows, name) in { '替换前': data.opening.before, '替换后': data.opening.target }" :key="name">
        <h3>{{ name }}</h3>
        <p v-if="!rows.length">无库存</p>
        <ul v-else><li v-for="(row, index) in rows" :key="index">{{ row.key.itemId }} · {{ place(row.key.placeId) }} · {{ row.qty }}</li></ul>
      </template>
      <template v-if="data.opening.source">
        <p>导入计划 {{ data.opening.source.planId }} · 版本 {{ data.opening.source.version }}</p>
        <ul class="stack">
          <li v-for="source in data.opening.source.observations" :key="source.id">来源记录 {{ source.id }} · 版本 {{ source.revision }}</li>
          <li v-for="evidence in data.opening.source.evidence" :key="`${evidence.digest}:${evidence.filename}`">
            {{ evidence.filename }} · <span class="break-anywhere">{{ evidence.digest }}</span>
          </li>
        </ul>
      </template>
    </section>
    <section v-if="data.links.length" class="stack">
      <h2>关联凭证</h2>
      <ul class="stack">
        <li v-for="link in data.links" :key="`${link.relation}:${link.id}`" class="panel">
          <a class="touch text-link" :href="`/events/${link.id}`">{{ relationship[link.relation] ?? '关联凭证' }} {{ link.id }}</a>
          <p>{{ siteTime(link.effectiveAt) }} · {{ link.actorId }}</p>
          <p v-if="link.reason">{{ link.reason }}</p>
        </li>
      </ul>
    </section>
    <EventMedia v-if="media" :data="media" :session="session" :signed="data.attachments" />
    <section v-if="!media && data.attachments.length" class="stack">
      <h2>凭证附件</h2>
      <ul class="stack">
        <li v-for="attachment in data.attachments" :key="attachment.id" class="panel">
          <a class="touch text-link break-anywhere" :href="`/api/v1/attachments/${attachment.id}/original`">{{ attachment.filename }}</a>
          <p v-if="attachment.attachedAt">签署副本 · {{ siteTime(attachment.attachedAt) }} · {{ attachment.actorId }}</p>
        </li>
      </ul>
    </section>
    <section v-if="data.canAttachSignedCopy" class="stack">
      <form class="panel stack" @submit.prevent="attach">
        <label for="signed-copy">附加签署副本（JPEG 或 PNG）</label>
        <input id="signed-copy" class="touch" type="file" accept="image/jpeg,image/png" :disabled="uploading" @change="select" />
        <p v-if="error" ref="errorSummary" class="error" tabindex="-1" role="alert">{{ errorMessage(error) }}</p>
        <UButton class="touch w-fit" type="submit" :disabled="!file || uploading">{{ uploading ? '正在上传…' : '添加签署副本' }}</UButton>
      </form>
    </section>
  </Shell>
</template>
