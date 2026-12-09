<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import Shell from '../OperatorShell.vue'
import { exportStatuses, exportViews, pendingExport, type ExportListData } from '../exportJobs'
import { siteTime } from '../locale'
import type { Session } from '../wire'

defineProps<{ data: ExportListData; session: Session }>()
</script>

<template>
  <Head title="导出任务" />
  <Shell :session="session">
    <h1>导出任务</h1>
    <Link href="/browse/stock?profile=operator" class="text-link touch">从库存报表导出</Link>
    <p v-if="data.rows.length === 0">没有可查看的导出任务。</p>
    <ul v-else class="export-list">
      <li v-for="job in data.rows" :key="job.id" class="panel">
        <Link class="text-link touch" :href="`/exports/${job.id}`">
          {{ job.manifest ? exportViews[job.manifest.query.view] : '导出任务' }} · {{ job.id.slice(0, 8) }}
        </Link>
        <p>{{ exportStatuses[job.status] }}<span v-if="pendingExport(job)"> · {{ job.progress }}%</span></p>
        <p v-if="job.manifest"><time :datetime="job.manifest.asOf">{{ siteTime(job.manifest.asOf) }}</time> · {{ job.manifest.rowCount }} 行</p>
      </li>
    </ul>
    <Link v-if="data.nextCursor" class="text-link touch" :href="`/exports?cursor=${encodeURIComponent(data.nextCursor)}`">下一页</Link>
  </Shell>
</template>

<style scoped>
.export-list { list-style: none; padding: 0; }
.export-list li { margin-block: .75rem; }
</style>
