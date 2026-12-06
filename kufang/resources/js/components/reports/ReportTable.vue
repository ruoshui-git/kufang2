<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { siteTime, unitName } from '../../locale'
import type { BrowseResult, Cell, ReportColumn, ReportRow } from '../../reportBrowse'
import Totals from './ReportTotals.vue'

const { data, label } = defineProps<{ data: BrowseResult; label: string }>()
const collapsed = ref(new Set<string>())
watch(() => [data.view, data.query], () => { collapsed.value = new Set() })

const groups = computed(() => {
  const hasLinks = (rows: ReportRow[]) => rows.some(row => row.links.length > 0)
  if (!data.groups.length) return [{ id: '', label: null, totals: null, rows: data.rows, links: hasLinks(data.rows) }]
  const byGroup = new Map<string, ReportRow[]>()
  for (const row of data.rows) {
    const id = JSON.stringify(row.groupKey)
    const rows = byGroup.get(id)
    if (rows) rows.push(row)
    else byGroup.set(id, [row])
  }
  return data.groups.map(group => {
    const id = JSON.stringify(group.key)
    const rows = byGroup.get(id) ?? []
    return { id, label: group.label, totals: group.totals, rows, links: hasLinks(rows) }
  })
})

function toggle(id: string) {
  if (collapsed.value.has(id)) collapsed.value.delete(id)
  else collapsed.value.add(id)
}

function quantityParts(value: Cell | undefined) {
  return Array.isArray(value) ? value : []
}

function text(column: ReportColumn, value: Cell | undefined) {
  if (typeof value === 'string' && column.type === 'instant') return `${siteTime(value)}（纽约时间）`
  if (typeof value === 'string' && column.key === 'baseUnit') return unitName(value)
  if (typeof value === 'boolean') return value ? '是' : '否'
  return value ?? '—'
}
</script>

<template>
  <section class="panel stack" aria-label="查询合计">
    <h2>查询合计</h2>
    <Totals :totals="data.totals" />
  </section>
  <p v-if="!data.rows.length" role="status">没有符合条件的记录。</p>
  <div v-for="(group, groupIndex) in groups" v-else :key="group.id" class="stack">
    <section v-if="group.totals" class="panel stack" :aria-labelledby="`report-group-${groupIndex}`">
      <h2 :id="`report-group-${groupIndex}`">{{ group.label }}</h2>
      <Totals :totals="group.totals" />
      <UButton class="touch w-fit" color="neutral" variant="outline" type="button"
        :aria-expanded="!collapsed.has(group.id)" :aria-controls="`report-rows-${groupIndex}`" @click="toggle(group.id)">
        {{ collapsed.has(group.id) ? '展开分组' : '折叠分组' }}
      </UButton>
    </section>
    <div v-show="!collapsed.has(group.id)" :id="`report-rows-${groupIndex}`" class="report-table" tabindex="0"
      role="region" :aria-label="group.label ?? label">
      <table>
        <caption class="sr-only">{{ group.label ?? label }}</caption>
        <thead>
          <tr>
            <th v-for="column in data.columns" :key="column.key" scope="col">{{ column.label }}</th>
            <th v-if="group.links" scope="col">单据链接</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in group.rows" :key="JSON.stringify(row.id)">
            <td v-for="column in data.columns" :key="column.key" :class="{ numeric: ['quantity', 'count'].includes(column.type) }">
              <template v-if="Array.isArray(row.cells[column.key])">
                <span v-for="part in quantityParts(row.cells[column.key])" :key="part.baseUnit" class="block">
                  {{ part.quantity }} {{ unitName(part.baseUnit) }}
                </span>
              </template>
              <template v-else>{{ text(column, row.cells[column.key]) }}</template>
            </td>
            <td v-if="group.links">
              <a v-for="link in row.links" :key="link.href" class="touch text-link" :href="link.href">{{ link.label }}</a>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<style scoped>
.report-table { overflow: auto; border: 1px solid var(--ui-border); border-radius: .5rem; max-width: 100%; }
.report-table table { border-collapse: collapse; width: 100%; }
.report-table th, .report-table td { text-align: start; padding: .65rem .75rem; border-bottom: 1px solid var(--ui-border); min-width: 5rem; overflow-wrap: anywhere; }
.report-table th { background: var(--ui-bg-muted); }
.report-table .numeric { text-align: end; font-variant-numeric: tabular-nums; }
</style>
