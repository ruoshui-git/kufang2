<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { nextTick, ref, shallowRef } from 'vue'
import Shell from '../OperatorShell.vue'
import { ApiError, api, errorMessage, useCommand } from '../api'
import { categoryCriteria, categoryFilter, useCategories } from '../categories'
import CategoryPicker from '../components/categories/CategoryPicker.vue'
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
const categorySource = useCategories()
function setCategories(ids: string[]) {
  const { categoryIds, uncategorized } = categoryCriteria(ids)
  const next: ReportQuery = { ...filters.value, uncategorized: uncategorized === true }
  if (categoryIds) next.categoryIds = categoryIds
  else delete next.categoryIds
  filters.value = next
}
const filtersValid = ref(true)
const relative = ref(false)
const days = ref(30)
const notice = ref('')
const error = ref<ApiError>()
const viewOptions = Object.entries(views).map(([value, label]) => ({ value: value as View, label }))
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
function editOperatorSearch(value: string) {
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
    const datedOperator = result.query.profile === 'operator'
      && periodViews.includes(result.view) && result.view !== 'reconciliation'
    window.location.assign(reportPath(`/browse/${result.view}`, {
      ...result.query, ...(datedOperator ? { periodMode: 'explicit' } : {}),
    }))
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
  if (edit.value?.query.profile !== 'operator' && !filtersValid.value) return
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
  <Shell :session="session" title="已保存视图">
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
    <ul v-if="data?.rows.length" class="grid gap-2" aria-label="我的视图">
      <li v-for="row in data.rows" :key="row.id">
        <UCard :ui="{ body: 'grid gap-2 px-3 py-2 sm:p-3' }">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="grid gap-1">
              <h2 class="break-anywhere text-base">{{ row.name }}</h2>
              <p class="text-sm text-muted">{{ views[row.view] }}<span v-if="row.relativePeriod"> · 最近 {{ row.relativePeriod.days }} 天</span></p>
            </div>
            <div class="actions">
              <UButton class="touch" type="button" :disabled="reading" @click="run(row)">运行视图</UButton>
              <UButton class="touch" type="button" color="neutral" variant="outline" @click="beginEdit(row)">编辑</UButton>
              <UButton class="touch" type="button" color="neutral" variant="outline" :aria-expanded="confirmId === row.id"
                @click="beginDelete(row.id, $event)">删除</UButton>
            </div>
          </div>
          <div v-if="confirmId === row.id" :id="`delete-view-${row.id}`" class="actions" tabindex="-1" role="alert"
            @keydown.esc.prevent="cancelDelete">
            <p>删除「{{ row.name }}」？</p>
            <UButton class="touch" type="button" color="error" :disabled="command.busy.value" @click="remove(row)">确认删除</UButton>
            <UButton class="touch" type="button" color="neutral" variant="outline" :disabled="command.busy.value" @click="cancelDelete">取消</UButton>
          </div>
          <form v-if="edit?.id === row.id" class="stack" aria-label="编辑已保存视图" @submit.prevent="save">
            <UFormField label="视图名称" required>
              <UInput v-model="edit.name" :maxlength="120" required />
            </UFormField>
            <UFormField v-if="edit.query.profile !== 'operator'" label="报表视图">
              <USelect :model-value="edit.view" :items="viewOptions" @update:model-value="viewChanged" />
            </UFormField>
            <UCheckbox v-if="periodViews.includes(edit.view)" v-model="relative" label="每次按最近天数运行" />
            <UFormField v-if="relative" label="最近天数" required>
              <UInput v-model.number="days" type="number" :min="1" :max="366" required />
            </UFormField>
            <template v-if="edit.query.profile === 'operator' && edit.view !== 'activities'">
              <UFormField :label="edit.view === 'stock' ? '搜索库存' : '搜索'">
                <UInput :model-value="String(filters.q ?? '')" type="search" :maxlength="120" @update:model-value="editOperatorSearch(String($event ?? ''))" />
              </UFormField>
              <CategoryPicker :model-value="categoryFilter(filters)" :source="categorySource" @update:model-value="setCategories" />
              <StockFilters v-if="edit.view === 'stock'" :query="filters" :category-source="categorySource" layout="list"
                @apply="filters = { ...cleanStockQuery($event), profile: 'operator' }" />
            </template>
            <ReportFilters v-else-if="edit.query.profile !== 'operator'" :key="`${edit.view}:${relative}`" v-model="filters" v-model:valid="filtersValid" :view="edit.view" :relative="relative" />
            <div class="actions">
              <UButton class="touch" type="submit" :disabled="command.busy.value || edit.query.profile !== 'operator' && !filtersValid">保存更改</UButton>
              <UButton class="touch" type="button" color="neutral" variant="outline" @click="edit = null">取消</UButton>
            </div>
          </form>
        </UCard>
      </li>
    </ul>
    <UEmpty v-else-if="data" icon="i-lucide-bookmark" title="还没有可查看的已保存视图" />
    <UButton v-if="data?.nextCursor" class="touch w-fit" type="button" color="neutral" variant="outline"
      @click="list(data.nextCursor)">下一页</UButton>
  </Shell>
</template>
