<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import type { TableColumn } from '@nuxt/ui'
import { ApiError, api, handleAccessError, useCommand } from '../api'
import { exportError, restrictionText, type ExportFormat, type ExportPreview } from '../exportJobs'
import { siteCutoffTime, siteTime, unitName } from '../locale'
import type { Session } from '../wire'
import ExportTotals from './ExportTotals.vue'

const props = defineProps<{ session: Session; view: string; query: Record<string, unknown> }>()
const { busy, error, submit } = useCommand(() => props.session)
const preview = ref<ExportPreview>()
const previewError = ref('')
const loading = ref(false)
const format = ref<ExportFormat>('xlsx')
const paperSize = ref('letter')
const orientation = ref('portrait')
const archive = ref(false)
const includeAttachments = ref(false)
const placeId = ref('')
const operator = computed(() => props.query.profile === 'operator')
const multipleRoots = computed(() => operator.value && Array.isArray(props.query.placeIds) && props.query.placeIds.length > 1)
const roots = computed(() => Array.isArray(props.query.placeIds) ? props.query.placeIds.map((value: string, index: number) => ({
  value, label: `已选库位 ${index + 1}`,
})) : [])
const formats = [{ value: 'xlsx' as const, label: 'Excel (XLSX)' }, { value: 'csv' as const, label: 'CSV' }, { value: 'pdf' as const, label: '打印 PDF' }]
const overRows = computed(() => !!preview.value?.formatLimits && BigInt(preview.value.totals.rowCount) > BigInt(preview.value.formatLimits[format.value]))
const invalidCsv = computed(() => format.value === 'csv' && Array.isArray(props.query.groupBy) && Array.isArray(props.query.columns)
  && !props.query.groupBy.every(key => (props.query.columns as string[]).includes(key)))
const previewColumns = computed<TableColumn<ExportPreview['rows'][number]>[]>(() => preview.value?.columns.map(column => ({
  id: column.key, header: column.label, accessorFn: row => row.cells[column.key],
  cell: ({ row }) => cellText(column, row.original.cells[column.key]),
})) ?? [])
let previewRequest: AbortController | undefined
const exportQuery = computed(() => {
  const query = Object.fromEntries(Object.entries(props.query)
    .filter(([key]) => !['cursor', 'limit', 'collapse', 'collapsedGroups'].includes(key)))
  if (multipleRoots.value && placeId.value) {
    delete query.placeIds
    query.placeId = placeId.value
  }
  return query
})

watch(() => [props.view, props.query], () => { placeId.value = '' }, { deep: true })
watch(exportQuery, () => {
  previewRequest?.abort()
  preview.value = undefined
  previewError.value = ''
  loading.value = false
}, { deep: true })
onBeforeUnmount(() => previewRequest?.abort())

async function showPreview() {
  if (multipleRoots.value && !placeId.value) return
  previewRequest?.abort()
  const controller = new AbortController()
  previewRequest = controller
  preview.value = undefined
  previewError.value = ''
  loading.value = true
  const query = new URLSearchParams({ view: props.view })
  for (const [key, value] of Object.entries(exportQuery.value)) {
    if (Array.isArray(value) && value.length) query.set(key, value.join(','))
    else if (typeof value === 'string' || typeof value === 'boolean' || typeof value === 'number') query.set(key, String(value))
  }
  try {
    const current = await api<ExportPreview>(`/exports/preview?${query}`, { signal: controller.signal })
    if (!controller.signal.aborted) preview.value = current
  } catch (failure) {
    if (controller.signal.aborted) return
    if (failure instanceof ApiError) {
      if (failure.status === 401 || failure.status === 404) handleAccessError(failure)
      else previewError.value = exportError(failure.code)
    } else {
      previewError.value = exportError('NETWORK')
    }
  } finally {
    if (!controller.signal.aborted) loading.value = false
  }
}

function cellText(column: ExportPreview['columns'][number], value: unknown) {
  if (value === null) return ''
  if (typeof value === 'string' && column.type === 'instant') return `${siteTime(value)}（纽约时间）`
  if (typeof value === 'string' && column.key === 'baseUnit') return unitName(value)
  return restrictionText(value)
}

async function queue() {
  if (!preview.value || overRows.value || invalidCsv.value) return
  const query = operator.value
    ? { ...preview.value.query, asOf: preview.value.asOf, asOfDay: null }
    : exportQuery.value
  const result = await submit<{ id: string }>('/exports', {
    view: props.view,
    query,
    format: format.value,
    paper: format.value === 'pdf' ? { size: paperSize.value, orientation: orientation.value } : null,
    archive: archive.value ? { includeAttachments: includeAttachments.value } : null,
  })
  if (result) router.visit(`/exports/${result.id}`)
}
</script>

<template>
  <section :class="operator ? 'stack' : 'panel'" aria-label="导出">
    <UFormField v-if="multipleRoots" label="可导出的单一库位" hint="每次导出只能选择一个库位范围。">
      <USelect v-model="placeId" :items="roots" placeholder="选择一个库位范围" class="w-full" />
    </UFormField>
    <UButton class="touch" type="button" color="neutral" variant="outline" icon="i-lucide-file-search"
      :disabled="loading || busy || (multipleRoots && !placeId)" :loading="loading" @click="showPreview">
      {{ loading ? '正在加载预览' : '预览导出' }}
    </UButton>
    <p v-if="previewError" class="error" role="alert">{{ previewError }}</p>
    <template v-if="preview">
      <h2>导出预览</h2>
      <p>生效截止 <time :datetime="preview.asOf">{{ siteCutoffTime(preview.asOf) }}</time></p>
      <UAlert v-if="preview.scopeNarrower" color="info" variant="soft" title="导出范围小于屏幕查询范围"
        description="文件仅包含下方列出的可导出库位。" />
      <dl class="details">
        <template v-for="filter in preview.restrictions" :key="filter.key">
          <dt>{{ filter.label }}</dt>
          <dd>{{ filter.key === 'asOf' && typeof filter.value === 'string' ? siteCutoffTime(filter.value) : restrictionText(filter.value) }}</dd>
        </template>
      </dl>
      <ExportTotals :totals="preview.totals" />
      <UTable v-if="operator && preview.rows.length" :data="preview.rows" :columns="previewColumns"
        caption="导出明细首页" sticky="header" class="max-h-64 overflow-auto" />
      <div v-else-if="preview.rows.length" class="table-scroll" role="region" tabindex="0" aria-label="导出明细预览">
        <table>
          <caption>导出明细首页</caption>
          <thead><tr><th v-for="column in preview.columns" :key="column.key" scope="col">{{ column.label }}</th></tr></thead>
          <tbody>
            <tr v-for="row in preview.rows" :key="JSON.stringify(row.id)">
              <td v-for="column in preview.columns" :key="column.key">{{ cellText(column, row.cells[column.key]) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <form class="fields" @submit.prevent="queue">
        <UFormField v-if="operator" label="文件格式" :hint="preview.formatLimits ? `最多 ${preview.formatLimits[format]} 行` : undefined">
          <USelect v-model="format" :items="formats" class="w-full" />
        </UFormField>
        <label v-else>文件格式
          <select v-model="format" class="touch"><option value="xlsx">Excel (XLSX)</option><option value="csv">CSV</option><option value="pdf">打印 PDF</option></select>
        </label>
        <template v-if="format === 'pdf'">
          <label>纸张
            <select v-model="paperSize" class="touch"><option value="letter">Letter</option><option value="a4">A4</option></select>
          </label>
          <label>方向
            <select v-model="orientation" class="touch"><option value="portrait">纵向</option><option value="landscape">横向</option></select>
          </label>
        </template>
        <label class="check touch"><input v-model="archive" type="checkbox"> 打包为 ZIP</label>
        <label v-if="archive" class="check touch"><input v-model="includeAttachments" type="checkbox"> 包含原始附件</label>
        <p v-if="error" ref="errorSummary" class="error" role="alert" tabindex="-1">{{ exportError(error.code) }}</p>
        <UAlert v-if="overRows" color="warning" variant="soft" title="该格式的行数已超出限制" />
        <UAlert v-if="invalidCsv" color="warning" variant="soft" title="CSV 需要把所有分组字段加入导出列" />
        <UButton class="touch" :disabled="busy || overRows || invalidCsv" :loading="busy" type="submit">
          {{ busy ? '正在提交' : '生成导出文件' }}
        </UButton>
      </form>
    </template>
  </section>
</template>

<style scoped>
.table-scroll { overflow-x: auto; }
.fields { display: grid; gap: .75rem; margin-block-start: 1rem; justify-items: start; }
.fields label:not(.check) { display: grid; gap: .25rem; }
.check { display: flex; align-items: center; gap: .35rem; }
</style>
