<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, onScopeDispose, ref } from 'vue'
import Shell from '../OperatorShell.vue'
import { ApiError, api, errorMessage, handleAccessError, useCommand } from '../api'
import { rememberPrintJob, type PrintJob } from '../printJobs'
import type { PrintDocument, Session } from '../wire'

const props = defineProps<{ document: PrintDocument; session: Session }>()
const { busy, error, showError, submit } = useCommand(() => props.session)
const job = ref<PrintJob>()
let checkTimer: number | undefined
const documentNames: Record<string, string> = {
  receipt: '入库单', issue: '出库单', transfer: '调拨单', checkout: '借出单', distribution: '出库单',
  settle: '归还结算单', settlement: '归还结算单', count: '盘点单', damage: '损坏登记单',
  repair: '修复单', dispose: '处置单', loss: '盘亏单', stock_loss: '盘亏单',
  reverse: '撤销单', correction: '更正单', provenance: '补充说明单', custody_recovery: '收回单',
  opening: '期初单', opening_declaration: '期初单',
}
const documentTitle = computed(() => documentNames[props.document.type] ?? '业务单据')
const displayDetails = computed(() => Object.fromEntries(Object.entries(props.document.details)
  .map(([label, value]) => [label === '原始凭证' ? '原始单据' : label, value])))
// Split cells into rows that fit inside Letter's printable area. Keep
// explicit line breaks in the size estimate and preserve the screen rows.
function fragments(value: string): string[] {
  const parts: string[] = []
  let part = ''
  let size = 0
  for (const character of value) {
    const weight = character === '\n' ? 12 : 1
    if (size + weight > 120) {
      parts.push(part)
      part = ''
      size = 0
    }
    part += character
    size += weight
  }
  parts.push(part)
  return parts
}

const printRows = computed(() => props.document.rows.flatMap(row => {
  const cells = row.map(fragments)
  const label = cells[0]?.[0] ?? ''
  return Array.from({ length: Math.max(...cells.map(cell => cell.length)) }, (_, index) =>
    cells.map((cell, column) => {
      if (index === 0) return cell[0]
      if (column === 0) return [label, cell[index]].filter(Boolean).join('\n')
      if (column === 3 || column === 4) return [cell[0], cell[index]].filter(Boolean).join('\n')
      return cell[index] ?? ''
    }),
  )
}))

function print() { window.print() }

async function check() {
  if (!job.value || job.value.status !== 'queued') return
  try {
    job.value = await api<PrintJob>(`/print-jobs/${job.value.id}`)
    if (job.value.status === 'queued') checkTimer = window.setTimeout(() => { void check() }, 1800)
  } catch (failure) {
    const problem = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
    if (!handleAccessError(problem)) await showError(problem)
  }
}
async function queue() {
  const { kind, id, version, reviewDigest } = props.document
  const result = await submit<PrintJob>('/print-jobs', { kind, id, expectedVersion: version, reviewDigest })
  if (result) {
    job.value = result
    rememberPrintJob(props.session.accountId, result.id)
    void check()
  }
}
onScopeDispose(() => window.clearTimeout(checkTimer))
</script>

<template>
  <Head :title="documentTitle" />
  <Shell :session="session">
    <article class="stack record-print">
      <p class="page-mark">{{ document.stateLabel }}</p>
      <h1>{{ document.kind === 'event' ? `${documentTitle} ${document.id}` : documentTitle }}</h1>
      <p>{{ document.kind === 'event' ? `${documentTitle} · ${document.stateLabel}` : document.stateLabel }}</p>
      <dl class="details panel">
        <dt>编号</dt><dd>{{ document.id }}</dd>
        <dt>生效时间</dt><dd>{{ document.effectiveAt ?? '待入账' }}</dd>
        <template v-if="document.version !== null"><dt>保存版本</dt><dd>{{ document.version }}</dd></template>
        <template v-if="document.reviewDigest"><dt>审核摘要</dt><dd>{{ document.reviewDigest }}</dd></template>
        <template v-for="(value, label) in displayDetails" :key="label"><dt>{{ label }}</dt><dd class="verbatim">{{ value }}</dd></template>
      </dl>
      <div v-if="document.rows.length" class="table-scroll" tabindex="0" role="region" aria-label="单据明细">
        <table>
          <thead><tr><th v-for="heading in document.headings" :key="heading" scope="col">{{ heading }}</th></tr></thead>
          <tbody class="record-screen-rows"><tr v-for="(row, index) in document.rows" :key="index">
            <td v-for="(value, column) in row" :key="column">{{ value }}</td>
          </tr></tbody>
          <tbody class="record-paper-rows"><tr v-for="(row, index) in printRows" :key="index">
            <td v-for="(value, column) in row" :key="column">{{ value }}</td>
          </tr></tbody>
        </table>
      </div>
      <p class="record-signature">签名 ___________________________&nbsp;&nbsp; 日期 __________________</p>
    </article>
    <div class="actions print-action">
      <UButton class="touch" type="button" @click="print">打印单据</UButton>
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
