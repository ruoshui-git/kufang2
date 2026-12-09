<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { ApiError, api } from '../api'
import { exportError, exportStatuses, pendingExport, type ExportJob, type ExportListData } from '../exportJobs'
import { moreLinks } from '../operatorRoutes'
import { forgetPrintJob, printJobIds, type PrintJob } from '../printJobs'
import { requireLogin } from '../privacy'
import type { Session } from '../wire'

const props = defineProps<{ session: Session }>()
const open = ref(false)
const busy = ref(false)
const failed = ref(false)
const exports = ref<ExportJob[]>([])
const prints = ref<PrintJob[]>([])
const dismissed = ref(new Set<string>())
const exportJobs = computed(() => exports.value.filter(job => !dismissed.value.has(job.id)))
const printJobs = computed(() => prints.value.filter(job => !dismissed.value.has(job.id)))
let request: AbortController | undefined
let timer: ReturnType<typeof setTimeout> | undefined

function stop() {
  request?.abort()
  clearTimeout(timer)
}

async function load() {
  stop()
  if (!open.value) return
  const account = props.session.accountId
  const current = new AbortController()
  request = current
  busy.value = true
  failed.value = false
  try {
    const [jobs, printResults] = await Promise.all([
      api<ExportListData>('/exports?limit=8', { signal: current.signal }),
      Promise.all(printJobIds(account).filter(id => !dismissed.value.has(id)).map(async id => {
        try {
          return await api<PrintJob>(`/print-jobs/${id}`, { signal: current.signal })
        } catch (error) {
          if (error instanceof ApiError && (error.status === 403 || error.status === 404)) {
            forgetPrintJob(account, id)
            return null
          }
          throw error
        }
      })),
    ])
    if (current.signal.aborted) return
    exports.value = jobs.rows
    prints.value = printResults.filter(job => job !== null)
    if (exportJobs.value.some(pendingExport) || printJobs.value.some(job => job.status === 'queued')) {
      timer = setTimeout(() => void load(), 2000)
    }
  } catch (error) {
    if (current.signal.aborted) return
    exports.value = []
    prints.value = []
    if (error instanceof ApiError && error.status === 401) requireLogin()
    else failed.value = true
  } finally {
    if (!current.signal.aborted) busy.value = false
  }
}

function toggle(value: boolean) {
  open.value = value
  if (value) void load()
  else {
    stop()
    exports.value = []
    prints.value = []
  }
}

function dismiss(id: string) {
  dismissed.value = new Set([...dismissed.value, id])
}

onBeforeUnmount(stop)
</script>

<template>
  <UPopover :open="open" :content="{ align: 'end' }" :ui="{ content: 'z-[var(--layer-menu)]' }" @update:open="toggle">
    <UButton color="neutral" variant="ghost" icon="i-lucide-list-checks" aria-label="任务托盘" class="touch operator-link" />
    <template #content>
      <section class="grid max-h-[70dvh] w-[min(24rem,90vw)] gap-3 overflow-auto p-3" aria-label="导出和打印任务">
        <p v-if="failed" role="alert">无法刷新任务。<UButton size="xs" color="neutral" variant="ghost" @click="load">重试</UButton></p>
        <USkeleton v-else-if="busy && !exports.length && !prints.length" class="h-12" aria-label="正在加载任务" />
        <UEmpty v-else-if="!exportJobs.length && !printJobs.length" icon="i-lucide-list-checks" title="没有可查看的任务" size="sm" />
        <ul v-if="exportJobs.length || printJobs.length" class="grid gap-2">
          <li v-for="job in exportJobs" :key="job.id" class="grid gap-1">
            <div class="flex items-center gap-2">
              <ULink :to="`/exports/${job.id}`" external class="text-primary">导出 · {{ job.id.slice(0, 8) }}</ULink>
              <UBadge color="neutral" variant="soft">{{ exportStatuses[job.status] }}</UBadge>
              <UButton type="button" size="xs" color="neutral" variant="ghost" icon="i-lucide-x" class="ms-auto"
                :aria-label="`隐藏导出任务 ${job.id.slice(0, 8)}`" @click="dismiss(job.id)" />
            </div>
            <UProgress v-if="pendingExport(job)" :model-value="job.progress" aria-label="导出进度" />
            <p v-else-if="job.errorCode" class="muted">{{ exportError(job.errorCode) }}</p>
            <ULink v-else-if="job.downloadUrl" :to="job.downloadUrl" external class="text-primary">下载导出文件</ULink>
          </li>
          <li v-for="job in printJobs" :key="job.id" class="grid gap-1">
            <div class="flex items-center gap-2">
              <span>打印 · {{ job.id.slice(0, 8) }}</span>
              <UBadge color="neutral" variant="soft">{{ exportStatuses[job.status] }}</UBadge>
              <UButton type="button" size="xs" color="neutral" variant="ghost" icon="i-lucide-x" class="ms-auto"
                :aria-label="`隐藏打印任务 ${job.id.slice(0, 8)}`" @click="dismiss(job.id)" />
            </div>
            <ULink v-if="job.status === 'ready'" :to="`/api/v1/print-jobs/${job.id}/pdf`" external class="text-primary">下载 PDF</ULink>
            <p v-else-if="job.errorCode" class="muted">{{ exportError(job.errorCode) }}</p>
          </li>
        </ul>
        <UButton :to="moreLinks.exports.href" external color="neutral" variant="outline">查看全部导出任务</UButton>
      </section>
    </template>
  </UPopover>
</template>
