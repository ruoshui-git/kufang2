<script setup lang="ts">
import BrowseLightbox from './BrowseLightbox.vue'
import type { TableColumn } from '@nuxt/ui'
import { useMediaQuery } from '@vueuse/core'
import { computed, ref } from 'vue'
import BrowseCover from './BrowseCover.vue'
import BrowseGroupBand from './BrowseGroupBand.vue'
import BrowseTotals from './BrowseTotals.vue'
import { browseEntries, type BrowseEntry } from './browseGroups'
import { identity } from './stockQuery'
import { decimal, type OperatorResult, type OperatorRow, type PrefixGroup } from './stockRegistry'
import { siteTime, unitName } from '../../locale'
import { views, type ReportColumn } from '../../reportBrowse'

// Phase 1 measures the authorized wire projection on the other marked lenses.
// Their lens-specific layouts and controls belong to the Phase 2 registries.
const { data } = defineProps<{ data: OperatorResult }>()
const phone = useMediaQuery('(max-width: 599px)')
const collapsed = ref(new Set<string>())
const preview = ref<{ name: string; url: string }>()
const entries = computed(() => browseEntries(data, collapsed.value))
const first = computed(() => entries.value[0]?.group ? entries.value[0] : undefined)
const rows = computed(() => first.value ? entries.value.slice(1) : entries.value)
const expanded = computed(() => Object.fromEntries(rows.value.filter(entry => entry.group).map(entry => [entry.id, true])))
const identityKey = computed(() => ['itemName', 'recordId', 'activity'].find(key => data.columns.some(column => column.key === key)) ?? data.columns[0]?.key)
const identityColumn = computed(() => data.columns.find(column => column.key === identityKey.value))
const listColumns = computed(() => data.columns.filter(column => column !== identityColumn.value).slice(0, 6))
const columns = computed<TableColumn<BrowseEntry>[]>(() => [
  { id: 'cover', header: '封面' },
  ...data.columns.map(column => ({ id: column.key, header: column.label })),
])
const meta = { class: { tr: ({ original }: { original: BrowseEntry }) => original.group ? 'projection-anchor' : '' } }
function toggle(group: PrefixGroup) {
  const key = identity(group.key)
  if (collapsed.value.has(key)) collapsed.value.delete(key)
  else collapsed.value.add(key)
}
function text(row: OperatorRow, column: ReportColumn) {
  const value = row.cells[column.key]
  if (Array.isArray(value)) return value.flatMap(part => 'quantity' in part ? [`${decimal(part.quantity)} ${unitName(part.baseUnit)}`] : []).join('、')
  if (value === null || value === undefined) return '—'
  if (typeof value === 'object') return `${decimal(String(value.first))} 至 ${decimal(String(value.last))}`
  if (column.type === 'boolean') return value ? '是' : '否'
  if (column.type === 'instant' && typeof value === 'string') return siteTime(value)
  if (column.type === 'quantity') return decimal(String(value))
  return String(value)
}
function showCover(url: string, row: OperatorRow) {
  preview.value = { url, name: String(row.cells.itemName ?? row.cells.recordId ?? views[data.view]) }
}
function nameOf(row: OperatorRow) {
  return identityColumn.value ? text(row, identityColumn.value) : views[data.view]
}
</script>

<template>
  <section class="browse-projection" aria-label="查询结果" data-m7-view-ready :data-m7-layout="phone ? 'list' : 'table'"
    :data-m7-row-count="data.totals.rowCount" :data-m7-as-of="data.asOf">
    <h1>{{ views[data.view] }}</h1>
    <div role="region" aria-label="查询合计">
      <BrowseTotals :totals="data.totals" :matched-items="data.operator.matchedItemCount" />
    </div>
    <UEmpty v-if="!data.rows.length" icon="i-lucide-package-search" title="没有匹配的结果" />
    <div v-else-if="phone" class="projection-list">
      <template v-for="entry in entries" :key="entry.id">
        <BrowseGroupBand v-if="entry.group" :group="entry.group" :collapsed="collapsed.has(identity(entry.group.key))"
          @toggle="toggle(entry.group)" />
        <UCard v-else data-m7-result-row :ui="{ body: 'projection-list-row' }">
          <BrowseCover :cover="entry.row.operator?.thumbnail" :name="nameOf(entry.row)" interactive @open="showCover($event, entry.row)" />
          <div class="projection-list-name">
            <strong>{{ nameOf(entry.row) }}</strong>
            <dl>
              <div v-for="column in listColumns" :key="column.key">
                <dt>{{ column.label }}</dt>
                <dd>{{ text(entry.row, column) }}</dd>
              </div>
            </dl>
          </div>
        </UCard>
      </template>
    </div>
    <UTable v-else :data="rows" :columns="columns" :get-row-id="(row: BrowseEntry) => row.id" :expanded="expanded"
      :meta="meta" :caption="views[data.view]" sticky="header" :ui="{ root: 'projection-table', caption: 'sr-only' }">
      <template #body-top>
        <tr v-if="first?.group">
          <td :colspan="columns.length">
            <BrowseGroupBand :group="first.group" :collapsed="collapsed.has(identity(first.group.key))" @toggle="toggle(first.group)" />
          </td>
        </tr>
      </template>
      <template #expanded="{ row }">
        <BrowseGroupBand v-if="row.original.group" :group="row.original.group" :collapsed="collapsed.has(identity(row.original.group.key))"
          @toggle="toggle(row.original.group)" />
      </template>
      <template #cover-cell="{ row }">
        <BrowseCover v-if="row.original.row" :cover="row.original.row.operator?.thumbnail" :name="String(row.original.row.cells.itemName ?? views[data.view])"
          interactive @open="showCover($event, row.original.row)" />
      </template>
      <template v-for="column in data.columns" :key="column.key" #[`${column.key}-cell`]="{ row }">
        <span v-if="row.original.row" :data-m7-result-row="column.key === identityKey ? '' : undefined">
          {{ text(row.original.row, column) }}
        </span>
      </template>
    </UTable>
    <BrowseLightbox v-model="preview" />
  </section>
</template>

<style scoped>
.browse-projection { display: grid; gap: .75rem; min-width: 0; }
.projection-list { display: grid; gap: .45rem; min-width: 0; }
.projection-list :deep(.projection-list-row) {
  display: flex; align-items: center; gap: .5rem; min-height: var(--phone-item-row);
  padding: var(--cell-pad-block) var(--cell-pad-inline); --browse-cover-size: var(--phone-thumbnail);
}
.projection-list :deep(.browse-cover) { flex-shrink: 0; }
.projection-list-name { min-width: 0; overflow-wrap: anywhere; }
.projection-list-name dl { display: flex; flex-wrap: wrap; gap: .1rem .65rem; color: var(--secondary); font-size: var(--text-small); }
.projection-list-name dl > div { display: flex; gap: .25rem; min-width: 0; }
.browse-projection :deep(.projection-anchor) { display: none; }
.browse-projection :deep(.projection-table) { max-height: 65dvh; border: 1px solid var(--separator); border-radius: var(--radius-inner); }
.browse-projection :deep(tbody td) { padding: var(--cell-pad-block) var(--cell-pad-inline); }
</style>
