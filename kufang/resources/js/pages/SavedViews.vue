<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { nextTick, ref, shallowRef } from 'vue'
import Shell from '../OperatorShell.vue'
import { ApiError, api, errorMessage, useCommand } from '../api'
import StockFilters from '../components/browse/StockFilters.vue'
import { cleanStockQuery } from '../components/browse/stockQuery'
import { destinations } from '../operatorRoutes'
import ReportFilters from '../components/reports/ReportFilters.vue'
import { requireLogin } from '../privacy'
import { adaptQuery, periodViews, reportPath, views, type BrowseResult, type ReportQuery, type SavedList, type SavedView, type View } from '../reportBrowse'
import type { Session } from '../wire'

const props = defineProps<{ session: Session; data: SavedList }>()
const data = shallowRef<SavedList | null>(props.data)
const command = useCommand(() => props.session)
const reading = ref(false)
const edit = ref<SavedView | null>(null)
const confirmId = ref<string>()
const filters = ref<ReportQuery>({})
const relative = ref(false)
const days = ref(30)
const notice = ref('')
const error = ref<ApiError>()
let deleteTrigger: HTMLElement | null = null

async function beginDelete(id: string, event: MouseEvent) {
  deleteTrigger = event.currentTarget as HTMLElement
  confirmId.value = id
  edit.value = null
  await nextTick()
  document.getElementById(`delete-view-${id}`)?.focus()
}

async function cancelDelete() {
  if (command.busy.value) return
  confirmId.value = undefined
  await nextTick()
  deleteTrigger?.focus()
  deleteTrigger = null
}

function beginEdit(row: SavedView) {
  notice.value = ''
  confirmId.value = undefined
  edit.value = { ...row }
  relative.value = row.relativePeriod !== null
  days.value = row.relativePeriod?.days ?? 30
  filters.value = { ...row.query }
}
function viewChanged(view: View) {
  if (!edit.value) return
  const adjusted = adaptQuery(view, filters.value, edit.value.view)
  filters.value = adjusted.query
  notice.value = adjusted.dropped.length ? `已移除：${adjusted.dropped.join('、')}` : ''
  edit.value.view = view
  if (!periodViews.includes(view)) relative.value = false
}
function editStockSearch(value: string) {
  filters.value = { ...filters.value, q: value || null, searchFields: value.trim() ? filters.value.searchFields : null }
}
async function list(cursor?: string) {
  const path = reportPath('/saved-views', { cursor: cursor ?? null })
  reading.value = true
  data.value = null
  error.value = undefined
  try {
    data.value = await api<SavedList>(path)
    window.history.replaceState(window.history.state, '', path)
  } catch (failure) {
    showReadError(failure)
  } finally {
    reading.value = false
  }
}
function showReadError(failure: unknown) {
  if (failure instanceof ApiError && failure.status === 401) requireLogin()
  else error.value = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
}
async function run(row: SavedView) {
  reading.value = true
  error.value = undefined
  try {
    const result = await api<BrowseResult>(`/saved-views/${row.id}/run`)
    window.location.assign(reportPath(`/browse/${result.view}`, result.query))
  } catch (failure) {
    if (failure instanceof ApiError && failure.status === 404 && data.value) {
      data.value = { ...data.value, rows: data.value.rows.filter(entry => entry.id !== row.id) }
      if (edit.value?.id === row.id) edit.value = null
    }
    showReadError(failure)
    reading.value = false
  }
}
async function save() {
  if (!edit.value) return
  const row = edit.value
  const query = row.query.profile === 'operator' ? { ...filters.value } : adaptQuery(row.view, filters.value).query
  if (relative.value) {
    for (const key of ['asOf', 'asOfDay', 'from', 'through']) query[key] = null
  }
  const updated = await command.submit<SavedView>(`/saved-views/${row.id}`, {
    name: row.name, view: row.view, query, relativePeriod: relative.value ? { days: days.value } : null, expectedVersion: row.version,
  }, 'PUT')
  if (updated) {
    edit.value = null
    notice.value = '视图已更新。'
    await list()
  }
}
async function remove(row: SavedView) {
  const result = await command.submit<{ deleted: boolean }>(`/saved-views/${row.id}`, { expectedVersion: row.version }, 'DELETE')
  if (result) {
    confirmId.value = undefined
    edit.value = null
    notice.value = '视图已删除。'
    await list()
  }
}
</script>

<template>
  <Head title="已保存视图" />
  <Shell :session="session">
    <h1>已保存视图</h1>
    <nav class="actions" aria-label="报表导航">
      <a class="touch text-link" href="/dashboard">总览</a>
      <UButton :to="destinations.stock.href" external variant="ghost" color="neutral">查询库存</UButton>
    </nav>
    <p v-if="reading" role="status">正在加载…</p>
    <p v-if="notice" role="status">{{ notice }}</p>
    <p v-if="error || command.error.value" ref="errorSummary" class="error" tabindex="-1" role="alert">
      {{ errorMessage((error ?? command.error.value)!) }}
    </p>
    <ul v-if="data?.rows.length" class="stack" aria-label="我的视图">
      <li v-for="row in data.rows" :key="row.id" class="panel stack">
        <h2>{{ row.name }}</h2>
        <p>{{ views[row.view] }}<span v-if="row.relativePeriod"> · 最近 {{ row.relativePeriod.days }} 天</span></p>
        <div class="actions">
          <UButton class="touch" type="button" :disabled="reading" @click="run(row)">运行视图</UButton>
          <UButton class="touch" type="button" color="neutral" variant="outline" @click="beginEdit(row)">编辑</UButton>
          <UButton class="touch" type="button" color="neutral" variant="outline" :aria-expanded="confirmId === row.id"
            @click="beginDelete(row.id, $event)">删除</UButton>
        </div>
        <div v-if="confirmId === row.id" :id="`delete-view-${row.id}`" class="actions" tabindex="-1" role="alert"
          @keydown.esc.prevent="cancelDelete">
          <p>删除「{{ row.name }}」？</p>
          <UButton class="touch" type="button" color="error" :disabled="command.busy.value" @click="remove(row)">确认删除</UButton>
          <UButton class="touch" type="button" color="neutral" variant="outline" :disabled="command.busy.value" @click="cancelDelete">取消</UButton>
        </div>
        <form v-if="edit?.id === row.id" class="stack" aria-label="编辑已保存视图" @submit.prevent="save">
          <label class="field">
            <span>视图名称</span>
            <input v-model="edit.name" maxlength="120" required class="touch">
          </label>
          <label v-if="edit.query.profile !== 'operator'" class="field">
            <span>报表视图</span>
            <select :value="edit.view" class="touch" @change="viewChanged(($event.target as HTMLSelectElement).value as View)">
              <option v-for="(label, view) in views" :key="view" :value="view">{{ label }}</option>
            </select>
          </label>
          <label v-if="periodViews.includes(edit.view)" class="touch">
            <input v-model="relative" type="checkbox"> 每次按最近天数运行
          </label>
          <label v-if="relative" class="field">
            <span>最近天数</span>
            <input v-model.number="days" type="number" min="1" max="366" required class="touch">
          </label>
          <template v-if="edit.query.profile === 'operator' && edit.view === 'stock'">
            <UFormField label="搜索库存">
              <UInput :model-value="String(filters.q ?? '')" type="search" :maxlength="120" @update:model-value="editStockSearch(String($event ?? ''))" />
            </UFormField>
            <StockFilters :query="filters" layout="list" @apply="filters = { ...cleanStockQuery($event), profile: 'operator' }" />
          </template>
          <ReportFilters v-else-if="edit.query.profile !== 'operator'" :key="`${edit.view}:${relative}`" v-model="filters" :view="edit.view" :relative="relative" />
          <div class="actions">
            <UButton class="touch" type="submit" :disabled="command.busy.value">保存更改</UButton>
            <UButton class="touch" type="button" color="neutral" variant="outline" @click="edit = null">取消</UButton>
          </div>
        </form>
      </li>
    </ul>
    <p v-else-if="data">还没有可查看的已保存视图。</p>
    <UButton v-if="data?.nextCursor" class="touch w-fit" type="button" color="neutral" variant="outline"
      @click="list(data.nextCursor)">下一页</UButton>
  </Shell>
</template>
