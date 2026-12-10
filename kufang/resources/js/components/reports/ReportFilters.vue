<script setup lang="ts">
import { computed, ref, watchEffect } from 'vue'
import { kinds } from '../../locale'
import { filterLabels, headers, presentation, type ReportQuery, type View } from '../../reportBrowse'
import EditorDate from '../editors/EditorDate.vue'
import ReportCutoff from './ReportCutoff.vue'
import ReportPlaceFilter from './ReportPlaceFilter.vue'

const { view, relative = false } = defineProps<{ view: View; relative?: boolean }>()
const query = defineModel<ReportQuery>({ required: true })
const valid = defineModel<boolean>('valid', { default: true })
const cutoffValid = ref(true)
watchEffect(() => { valid.value = relative || cutoffValid.value })
const setup = computed(() => presentation(view, query.value))
const selections: Record<string, Record<string, string>> = {
  stockStatus: { all: '全部状态', available: '有可用库存', loaned: '有借出数量', damaged: '有损坏库存' },
  expiry: { all: '全部效期', valid: '有效', expired: '过期', uncertain: '效期不确定', unknown: '未知', soon: '即将到期' },
  layout: { records: '按单据', lines: '按明细' },
  state: { outstanding: '未归还', settled: '已结清', all: '全部借用' },
  due: { all: '不限日期', overdue: '逾期', dated: '有应还日期', undated: '无应还日期' },
  kind: Object.fromEntries(Object.entries(kinds).filter(([key]) => !['count', 'opening', 'settlement', 'distribution', 'dispose', 'loss'].includes(key))),
  purpose: { distribution: '发放', dispose: '处置', loss: '遗失' },
}
const selectedColumns = computed(() => Array.isArray(query.value.columns) ? query.value.columns : setup.value.defaults)
const selectedGroups = computed(() => Array.isArray(query.value.groupBy) ? query.value.groupBy : [])
const optionalRefs = ['itemId', 'lotId', 'unitId', 'activityId', 'memberId', 'recordId', 'typeId']
const toggles = ['locationDetail', 'lotDetail', 'serialDetail', 'includeArchived']

function set(key: string, value: ReportQuery[string]) {
  query.value = { ...query.value, [key]: value }
}
function required(key: string) {
  return (key === 'locationDetail' && view === 'locations') || (key === 'lotDetail' && (view === 'expiry' || Boolean(query.value.lotId)))
    || (key === 'serialDetail' && Boolean(query.value.unitId))
}
function setColumn(key: string, selected: boolean) {
  set('columns', selected ? [...selectedColumns.value, key] : selectedColumns.value.filter(column => column !== key))
}
function columnOrder(key: string, delta: number) {
  const columns = [...selectedColumns.value]
  const index = columns.indexOf(key)
  columns.splice(index, 1)
  columns.splice(index + delta, 0, key)
  set('columns', columns)
}
function groupAt(index: number, key: string) {
  const values = [...selectedGroups.value]
  values[index] = key
  set('groupBy', values.filter(Boolean))
}
</script>

<template>
  <div class="fields">
    <ReportPlaceFilter :model-value="typeof query.placeId === 'string' ? query.placeId : null" @update:model-value="set('placeId', $event)" />
    <label class="field">
      <span>{{ filterLabels.q }}</span>
      <input :value="query.q ?? ''" type="search" class="touch" @input="set('q', ($event.target as HTMLInputElement).value || null)">
    </label>
    <ReportCutoff v-if="!relative" v-model="query" v-model:valid="cutoffValid" />
    <template v-if="!relative">
      <EditorDate v-for="key in ['from', 'through'].filter(key => Object.hasOwn(query, key))" :key="key"
        :label="filterLabels[key]" :model-value="String(query[key] ?? '')" @update:model-value="set(key, $event || null)" />
    </template>
    <label v-for="key in Object.keys(selections).filter(key => Object.hasOwn(query, key))" :key="key" class="field">
      <span>{{ filterLabels[key] }}</span>
      <select :value="query[key] ?? ''" class="touch" @change="set(key, ($event.target as HTMLSelectElement).value || null)">
        <option v-if="['kind', 'purpose'].includes(key)" value="">全部</option>
        <option v-for="(label, value) in selections[key]" :key="value" :value="value">{{ label }}</option>
      </select>
    </label>
  </div>
  <details :open="optionalRefs.some(key => query[key] !== null && query[key] !== undefined) || undefined">
    <summary class="touch">按标识筛选</summary>
    <div class="fields">
      <label v-for="key in optionalRefs.filter(key => Object.hasOwn(query, key))" :key="key" class="field">
        <span>{{ filterLabels[key] }}</span>
        <input :value="query[key] ?? ''" class="touch" @input="set(key, ($event.target as HTMLInputElement).value || null)">
      </label>
    </div>
  </details>
  <fieldset v-if="toggles.some(key => Object.hasOwn(query, key))">
    <legend>明细与归档</legend>
    <label v-for="key in toggles.filter(key => Object.hasOwn(query, key))" :key="key" class="touch report-toggle">
      <input type="checkbox" :checked="query[key] === true || required(key)" :disabled="required(key)"
        @change="set(key, ($event.target as HTMLInputElement).checked)">
      {{ filterLabels[key] }}
    </label>
  </fieldset>
  <details>
    <summary class="touch">排序、分组与显示列</summary>
    <div class="stack">
      <div class="fields">
        <label class="field">
          <span>{{ filterLabels.sort }}</span>
          <select :value="query.sort" class="touch" @change="set('sort', ($event.target as HTMLSelectElement).value)">
            <option v-for="key in setup.sorts" :key="key" :value="key">{{ headers[key] }}</option>
          </select>
        </label>
        <label class="field">
          <span>{{ filterLabels.direction }}</span>
          <select :value="query.direction" class="touch" @change="set('direction', ($event.target as HTMLSelectElement).value)">
            <option value="asc">升序</option><option value="desc">降序</option>
          </select>
        </label>
        <label v-for="i in [0, 1]" :key="i" class="field">
          <span>{{ i === 0 ? '第一分组' : '第二分组' }}</span>
          <select :value="selectedGroups[i] ?? ''" class="touch" :disabled="i === 1 && selectedGroups.length === 0"
            @change="groupAt(i, ($event.target as HTMLSelectElement).value)">
            <option value="">无</option>
            <option v-for="key in setup.groups.filter(key => key !== selectedGroups[1 - i])" :key="key" :value="key">{{ headers[key] }}</option>
          </select>
        </label>
      </div>
      <fieldset>
        <legend>{{ filterLabels.columns }}</legend>
        <div v-for="key in [...selectedColumns, ...setup.available.filter(key => !selectedColumns.includes(key))]" :key="key" class="report-column">
          <label class="touch report-toggle">
            <input type="checkbox" :checked="selectedColumns.includes(key)" :disabled="selectedColumns.length === 1 && selectedColumns.includes(key)"
              @change="setColumn(key, ($event.target as HTMLInputElement).checked)">
            {{ headers[key] }}
          </label>
          <template v-if="selectedColumns.includes(key)">
            <button type="button" class="touch text-link" :aria-label="`上移${headers[key]}`" :disabled="selectedColumns.indexOf(key) === 0"
              @click="columnOrder(key, -1)">上移</button>
            <button type="button" class="touch text-link" :aria-label="`下移${headers[key]}`"
              :disabled="selectedColumns.indexOf(key) === selectedColumns.length - 1" @click="columnOrder(key, 1)">下移</button>
          </template>
        </div>
      </fieldset>
    </div>
  </details>
</template>

<style scoped>
.report-toggle, .report-column { display: flex; align-items: center; flex-wrap: wrap; gap: .4rem; }
.report-toggle { min-width: min(10rem, 100%); }
.report-column button { padding: 0 .4rem; }
</style>
