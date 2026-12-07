<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import Shell from '../OperatorShell.vue'
import { ApiError, api, handleAccessError, useCommand } from '../api'
import ExportTotals from '../components/ExportTotals.vue'
import { exportError, exportStatuses, exportViews, pendingExport, type ExportJob } from '../exportJobs'
import { siteTime } from '../locale'
import type { Session } from '../wire'

const props = defineProps<{ data: ExportJob; session: Session }>()
const job = ref<ExportJob | null>(props.data)
const pollError = ref('')
const { busy, error, submit } = useCommand(() => props.session)
let timer: ReturnType<typeof setTimeout> | undefined
let polling: AbortController | undefined

function stop() {
  clearTimeout(timer)
  polling?.abort()
}
function schedule() {
  if (job.value && pendingExport(job.value)) timer = setTimeout(refresh, 1500)
}
watch(() => props.data, data => {
  stop()
  job.value = data
  pollError.value = ''
  schedule()
})
onMounted(schedule)
onBeforeUnmount(stop)

async function refresh() {
  stop()
  const controller = new AbortController()
  polling = controller
  try {
    const result = await api<ExportJob>(`/exports/${props.data.id}`, { signal: controller.signal })
    if (controller.signal.aborted) return
    job.value = result
    pollError.value = ''
  } catch (failure) {
    if (controller.signal.aborted) return
    if (failure instanceof ApiError && (failure.status === 401 || failure.status === 404 || failure.status === 403)) {
      job.value = null
      handleAccessError(failure)
    } else {
      pollError.value = exportError('NETWORK')
    }
  } finally {
    if (!controller.signal.aborted) schedule()
  }
}

async function retry() {
  const result = await submit<{ id: string }>(`/exports/${props.data.id}/retry`, {})
  if (result) router.visit(`/exports/${result.id}`)
}
</script>

<template>
  <Head title="导出详情" />
  <Shell :session="session">
    <Link href="/exports" class="text-link touch">返回导出任务</Link>
    <h1>导出详情</h1>
    <template v-if="job">
      <dl class="details panel">
        <dt>任务编号</dt><dd class="long">{{ job.id }}</dd>
        <dt>状态</dt><dd><span role="status">{{ exportStatuses[job.status] }}</span></dd>
        <dt>进度</dt><dd><progress aria-label="导出进度" :value="job.progress" max="100" /> {{ job.progress }}%</dd>
        <template v-if="job.attempt > 0"><dt>尝试次数</dt><dd>{{ job.attempt }}</dd></template>
        <template v-if="job.retryOf">
          <dt>原任务</dt><dd><Link class="text-link touch long" :href="`/exports/${job.retryOf}`">{{ job.retryOf }}</Link></dd>
        </template>
        <template v-if="job.manifest">
          <dt>报表</dt><dd>{{ exportViews[job.manifest.query.view] }}</dd>
          <dt>生效截止</dt><dd><time :datetime="job.manifest.asOf">{{ siteTime(job.manifest.asOf) }}</time></dd>
          <dt>校验值（SHA-256）</dt><dd class="long"><code>{{ job.manifest.digest }}</code></dd>
        </template>
      </dl>
      <ExportTotals v-if="job.totals" :totals="job.totals" />
      <p v-if="pollError" role="status">{{ pollError }}</p>
      <button v-if="pendingExport(job)" type="button" class="secondary touch" @click="refresh">刷新进度</button>
      <p v-if="job.errorCode" role="alert">{{ exportError(job.errorCode) }}</p>
      <p v-if="error" ref="errorSummary" class="error" role="alert" tabindex="-1">{{ exportError(error.code) }}</p>
      <button v-if="job.status === 'failed'" class="touch" :disabled="busy" type="button" @click="retry">重新导出</button>
      <div v-if="job.downloadUrl" class="download-links">
        <a class="text-link touch" :href="job.downloadUrl" download>下载导出文件</a>
        <a v-if="job.summaryUrl" class="text-link touch" :href="job.summaryUrl" download>下载汇总 CSV</a>
      </div>
    </template>
  </Shell>
</template>

<style scoped>
.long { overflow-wrap: anywhere; }
.download-links { display: flex; flex-wrap: wrap; gap: 1rem; }
</style>
