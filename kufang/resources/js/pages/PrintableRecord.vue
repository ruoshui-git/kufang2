<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { onScopeDispose, ref } from 'vue'
import Shell from '../OperatorShell.vue'
import { ApiError, api, errorMessage, handleAccessError, useCommand } from '../api'
import type { PrintDocument, Session } from '../wire'

type Job = { id: string; status: 'queued' | 'ready' | 'failed'; errorCode?: string | null }
const props = defineProps<{ document: PrintDocument; session: Session }>()
const { busy, error, showError, submit } = useCommand(() => props.session)
const job = ref<Job>()
let checkTimer: number | undefined
function print() { window.print() }

async function check() {
  if (!job.value || job.value.status !== 'queued') return
  try {
    job.value = await api<Job>(`/print-jobs/${job.value.id}`)
    if (job.value.status === 'queued') checkTimer = window.setTimeout(() => { void check() }, 1800)
  } catch (failure) {
    const problem = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
    if (!handleAccessError(problem)) await showError(problem)
  }
}
async function queue() {
  const { kind, id, version, reviewDigest } = props.document
  const result = await submit<Job>('/print-jobs', { kind, id, expectedVersion: version, reviewDigest })
  if (result) {
    job.value = result
    void check()
  }
}
onScopeDispose(() => window.clearTimeout(checkTimer))
</script>

<template>
  <Head :title="document.title" />
  <Shell :session="session">
    <article class="stack record-print">
      <p class="page-mark">{{ document.stateLabel }}</p>
      <h1>{{ document.kind === 'event' ? `业务凭证 ${document.id}` : document.title }}</h1>
      <p>{{ document.kind === 'event' ? `${document.title} · ${document.stateLabel}` : document.stateLabel }}</p>
      <dl class="details panel">
        <dt>编号</dt><dd>{{ document.id }}</dd>
        <dt>生效时间</dt><dd>{{ document.effectiveAt ?? '待入账' }}</dd>
        <template v-if="document.version !== null"><dt>保存版本</dt><dd>{{ document.version }}</dd></template>
        <template v-if="document.reviewDigest"><dt>审核摘要</dt><dd>{{ document.reviewDigest }}</dd></template>
        <template v-for="(value, label) in document.details" :key="label"><dt>{{ label }}</dt><dd class="verbatim">{{ value }}</dd></template>
      </dl>
      <div v-if="document.rows.length" class="table-scroll" tabindex="0" role="region" aria-label="凭证明细">
        <table>
          <thead><tr><th v-for="heading in document.headings" :key="heading" scope="col">{{ heading }}</th></tr></thead>
          <tbody><tr v-for="(row, index) in document.rows" :key="index">
            <td v-for="(value, column) in row" :key="column">{{ value }}</td>
          </tr></tbody>
        </table>
      </div>
      <p class="record-signature">签名 ___________________________&nbsp;&nbsp; 日期 __________________</p>
    </article>
    <div class="actions print-action">
      <UButton class="touch" type="button" @click="print">打印凭证</UButton>
      <UButton class="touch" type="button" color="neutral" variant="outline" :disabled="busy || job?.status === 'queued'" @click="queue">生成 PDF</UButton>
      <a v-if="job?.status === 'ready'" class="touch text-link" :href="`/api/v1/print-jobs/${job.id}/pdf`">下载 PDF</a>
    </div>
    <p v-if="job?.status === 'queued'" class="print-action" role="status">PDF 正在生成。</p>
    <p v-if="job?.status === 'failed'" class="error print-action" role="alert">
      PDF 生成失败。{{ job.errorCode === 'STALE_VERSION' ? '请重新打开保存版本。' : '' }}
    </p>
    <p v-if="error" ref="errorSummary" tabindex="-1" class="error print-action" role="alert">{{ errorMessage(error) }}</p>
    <UButton v-if="error && job?.status === 'queued'" class="touch print-action" type="button" @click="check">重新检查 PDF</UButton>
  </Shell>
</template>
