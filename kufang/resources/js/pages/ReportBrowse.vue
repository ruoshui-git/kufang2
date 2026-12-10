<script setup lang="ts">
import ExportQueue from '../components/ExportQueue.vue'
import { Head } from '@inertiajs/vue3'
import { nextTick, ref, shallowRef, useTemplateRef } from 'vue'
import Shell from '../OperatorShell.vue'
import { ApiError, api, errorMessage, useCommand } from '../api'
import ReportFilters from '../components/reports/ReportFilters.vue'
import Restrictions from '../components/reports/ReportRestrictions.vue'
import ReportTable from '../components/reports/ReportTable.vue'
import { requireLogin } from '../privacy'
import { adaptQuery, filterLabels, periodViews, presentation, reportDefaults, reportPath, views, type BrowseResult, type ReportQuery, type SavedView, type View } from '../reportBrowse'
import type { Session } from '../wire'

const props = defineProps<{ session: Session; data: BrowseResult }>()
const data = shallowRef<BrowseResult | null>(props.data)
const view = ref(props.data.view)
const filters = ref<ReportQuery>({ ...props.data.query })
const dropped = ref<string[]>([])
const failure = ref<ApiError>()
const busy = ref(false)
const failAlert = useTemplateRef('reportFailure')
const resultHeading = useTemplateRef('resultHeading')
const formKey = ref(0)
const filtersValid = ref(true)
const limit = new URLSearchParams(window.location.search).get('limit')
const command = useCommand(() => props.session)
const saveOpen = ref(false)
const saved = ref<SavedView>()
const name = ref('')
const relativeDays = ref<number | null>(null)
const fieldNames = Object.fromEntries(Object.entries(filterLabels).map(([key, label]) => [`/${key}`, label]))

async function load(nextView: View, query: ReportQuery, cursor?: string) {
  if (busy.value) return
  const path = reportPath(`/browse/${nextView}`, { ...query, cursor: cursor ?? null, limit })
  busy.value = true
  data.value = null
  saved.value = undefined
  saveOpen.value = false
  failure.value = undefined
  view.value = nextView
  filters.value = query
  window.history.replaceState(window.history.state, '', path)
  try {
    const result = await api<BrowseResult>(path)
    data.value = result
    filters.value = { ...result.query }
    await nextTick()
    resultHeading.value?.focus()
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) {
      requireLogin()
      return
    }
    failure.value = error instanceof ApiError ? error : new ApiError(0, 'NETWORK')
    if (failure.value.status === 403 || failure.value.status === 404) formKey.value++
    await nextTick()
    failAlert.value?.focus()
  } finally {
    busy.value = false
  }
}

function apply(nextView = view.value) {
  if (nextView === view.value && !filtersValid.value) return
  const input = { ...filters.value }
  if (nextView === view.value && data.value && Array.isArray(input.columns)
    && JSON.stringify(input.columns) === JSON.stringify(presentation(view.value, data.value.query).defaults)) {
    delete input.columns
  }
  const next = adaptQuery(nextView, input, view.value)
  dropped.value = next.dropped
  if (view.value !== nextView) formKey.value++
  void load(nextView, next.query)
}

function clear() {
  dropped.value = []
  formKey.value++
  void load(view.value, reportDefaults(view.value))
}

async function save() {
  const selected = data.value
  if (!selected) return
  const query = { ...selected.query }
  if (relativeDays.value) {
    for (const key of ['asOf', 'asOfDay', 'from', 'through']) query[key] = null
  }
  saved.value = await command.submit<SavedView>('/saved-views', {
    name: name.value, view: selected.view, query, relativePeriod: relativeDays.value ? { days: relativeDays.value } : null,
  })
  if (saved.value) {
    saveOpen.value = false
    name.value = ''
    relativeDays.value = null
  }
}
</script>

<template>
  <Head :title="views[view]" />
  <Shell :session="session">
    <h1>{{ views[view] }}</h1>
    <nav class="actions" aria-label="报表导航">
      <a href="/dashboard" class="touch text-link">总览</a>
      <a href="/saved-views" class="touch text-link">已保存视图</a>
    </nav>
    <label class="field">
      <span>报表视图</span>
      <select :value="view" :disabled="busy" class="touch w-fit" @change="apply(($event.target as HTMLSelectElement).value as View)">
        <option v-for="(label, id) in views" :key="id" :value="id">{{ label }}</option>
      </select>
    </label>
    <form class="panel stack" aria-label="报表筛选" @submit.prevent="apply()">
      <fieldset :disabled="busy" class="stack">
        <legend>筛选条件</legend>
        <ReportFilters :key="formKey" v-model="filters" v-model:valid="filtersValid" :view="view" />
        <div class="actions">
          <UButton class="touch" type="submit" :disabled="!filtersValid">应用筛选</UButton>
          <UButton class="touch" color="neutral" variant="outline" type="button" @click="clear">恢复默认</UButton>
        </div>
      </fieldset>
    </form>
    <p v-if="dropped.length" role="status">已移除不适用的条件或显示设置：{{ dropped.join('、') }}</p>
    <p v-if="busy" role="status">正在查询…</p>
    <p v-if="failure" ref="reportFailure" tabindex="-1" role="alert" class="error">
      {{ errorMessage(failure, fieldNames) }}
    </p>
    <template v-if="data">
      <h2 ref="resultHeading" tabindex="-1">查询结果</h2>
      <Restrictions :restrictions="data.restrictions" />
      <div class="actions">
        <UButton class="touch" color="neutral" variant="outline" type="button" :aria-expanded="saveOpen"
          @click="saveOpen = !saveOpen">保存当前视图</UButton>
        <ExportQueue :session="session" :view="data.view" :query="data.query" />
      </div>
      <p v-if="saved" role="status">已保存「{{ saved.name }}」。</p>
      <form v-if="saveOpen" class="panel stack" aria-label="保存当前视图" @submit.prevent="save">
        <label class="field">
          <span>视图名称</span>
          <input v-model="name" maxlength="120" required class="touch">
        </label>
        <label v-if="periodViews.includes(view)" class="field">
          <span>最近天数（可选）</span>
          <input v-model.number="relativeDays" type="number" min="1" max="366" class="touch">
        </label>
        <p v-if="command.error.value" ref="errorSummary" class="error" tabindex="-1" role="alert">{{ errorMessage(command.error.value) }}</p>
        <UButton class="touch w-fit" type="submit" :disabled="command.busy.value">保存视图</UButton>
      </form>
      <ReportTable :data="data" :label="views[view]" />
      <UButton v-if="data.nextCursor" type="button" class="touch w-fit" color="neutral" variant="outline"
        @click="load(view, data.query, data.nextCursor)">下一页</UButton>
    </template>
  </Shell>
</template>
