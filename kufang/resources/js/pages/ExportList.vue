<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import type { TableColumn } from '@nuxt/ui'
import Shell from '../OperatorShell.vue'
import ListDate from '../components/ListDate.vue'
import { exportStatuses, exportViews, pendingExport, type ExportJob, type ExportStatus } from '../exportJobs'
import type { Session } from '../wire'

type ExportRow = ExportJob & { presentation: { createdAt: string; view: string; scopeLabel: string; format: string } }
defineProps<{ data: { rows: ExportRow[]; nextCursor: string | null }; session: Session }>()

const wide = { class: { th: 'hidden sm:table-cell', td: 'hidden sm:table-cell' } }
const desktop = { class: { th: 'hidden lg:table-cell', td: 'hidden lg:table-cell' } }
const statusStyle: Record<ExportStatus, string> = {
  ready: 'bg-[var(--success-tint)] text-[var(--success)]',
  failed: 'bg-[var(--danger-tint)] text-[var(--danger)]',
  queued: '',
  running: '',
}
const columns: TableColumn<ExportRow>[] = [
  { id: 'scope', header: '导出范围', meta: { class: { td: 'whitespace-normal' } } },
  { id: 'format', header: '格式', meta: wide },
  { id: 'status', header: '状态' },
  { id: 'created', header: '创建时间', meta: desktop },
  { id: 'size', header: '大小', meta: desktop },
  { id: 'actions', header: '操作' },
]
</script>

<template>
  <Head title="导出任务" />
  <Shell :session="session" title="导出任务">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h1>导出任务</h1>
      <UButton to="/browse/stock?profile=operator" external color="neutral" variant="outline">从库存报表导出</UButton>
    </div>
    <UEmpty v-if="!data.rows.length" icon="i-lucide-file-down" title="没有可查看的导出任务" />
    <UTable v-else :data="data.rows" :columns="columns" caption="导出任务"
      :ui="{ root: 'border border-default rounded-[var(--radius-inner)] bg-default' }">
      <template #scope-cell="{ row: { original: job } }">
        <div class="grid gap-1">
          <span>{{ exportViews[job.presentation.view] }}</span>
          <span class="text-muted text-sm">
            {{ job.presentation.scopeLabel }}<template v-if="job.manifest"> · 截至 <ListDate :value="job.manifest.asOf" cutoff /></template>
          </span>
        </div>
      </template>
      <template #format-cell="{ row: { original: job } }">{{ job.presentation.format.toUpperCase() }}</template>
      <template #status-cell="{ row: { original: job } }">
        <div class="flex flex-wrap items-center gap-1 min-w-0">
          <UBadge color="neutral" variant="soft" :ui="{ base: statusStyle[job.status] }">
            {{ exportStatuses[job.status] }}
          </UBadge>
          <span v-if="pendingExport(job)" class="tabular-nums">{{ job.progress }}%</span>
        </div>
        <UProgress v-if="pendingExport(job)" :model-value="job.progress" aria-label="生成进度" size="xs" class="mt-1 max-w-32" />
      </template>
      <template #created-cell="{ row: { original: job } }"><ListDate :value="job.presentation.createdAt" show-time /></template>
      <template #size-cell>—</template>
      <template #actions-cell="{ row: { original: job } }">
        <div class="flex flex-wrap items-center gap-1">
          <UButton :to="`/exports/${job.id}`" external color="neutral" variant="outline" size="sm"
            :aria-label="`详情 · ${job.id.slice(0, 8)}`">详情</UButton>
          <UButton v-if="job.downloadUrl" :to="job.downloadUrl" external color="neutral" variant="ghost" size="sm"
            icon="i-lucide-download" aria-label="下载导出文件" />
        </div>
      </template>
    </UTable>
    <UButton v-if="data.nextCursor" color="neutral" variant="outline"
      :to="`/exports?cursor=${encodeURIComponent(data.nextCursor)}`" external>下一页</UButton>
  </Shell>
</template>
