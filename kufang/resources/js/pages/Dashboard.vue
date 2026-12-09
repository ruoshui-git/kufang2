<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { ref, shallowRef } from 'vue'
import Shell from '../OperatorShell.vue'
import { ApiError, api, errorMessage } from '../api'
import PlaceFilter from '../components/reports/ReportPlaceFilter.vue'
import OperatorDashboardPanels from '../components/reports/OperatorDashboardPanels.vue'
import StockCategoryRail from '../components/browse/StockCategoryRail.vue'
import Restrictions from '../components/reports/ReportRestrictions.vue'
import Totals from '../components/reports/ReportTotals.vue'
import { requireLogin } from '../privacy'
import { reportPath, views, type DashboardData } from '../reportBrowse'
import type { Session } from '../wire'

const props = defineProps<{ session: Session; data: DashboardData }>()
const data = shallowRef<DashboardData | null>(props.data)
const initial = new URLSearchParams(window.location.search)
const placeId = ref(initial.get('placeId'))
const categories = ref((initial.get('categoryIds') ?? '').split(',').filter(Boolean))
const uncategorized = ref(initial.get('uncategorized') === 'true')
const from = ref(initial.get('from') ?? '')
const through = ref(initial.get('through') ?? '')
const failure = ref<ApiError>()
const busy = ref(false)
const placeFilterKey = ref(0)
async function apply() {
  if (busy.value) return
  busy.value = true
  data.value = null
  failure.value = undefined
  const path = reportPath('/dashboard', {
    profile: 'operator', placeId: placeId.value, categoryIds: categories.value,
    uncategorized: uncategorized.value || null, from: from.value, through: through.value,
  })
  window.history.replaceState(window.history.state, '', path)
  try {
    data.value = await api<DashboardData>(path)
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) requireLogin()
    else {
      failure.value = error instanceof ApiError ? error : new ApiError(0, 'NETWORK')
      if (failure.value.status === 403 || failure.value.status === 404) placeFilterKey.value++
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Head title="库房总览" />
  <Shell :session="session">
    <h1>库房总览</h1>
    <nav class="actions" aria-label="报表导航">
      <a v-for="(label, view) in views" :key="view" class="touch text-link"
        :href="reportPath(`/browse/${view}`, { placeId: data?.cards[0]?.filters.placeId ?? null })">{{ label }}</a>
      <a class="touch text-link" href="/saved-views">已保存视图</a>
    </nav>
    <form class="panel stack" aria-label="总览范围" @submit.prevent="apply">
      <PlaceFilter :key="placeFilterKey" v-model="placeId" />
      <div class="flex flex-wrap items-end gap-3">
        <UFormField label="流动起始日期"><UInput v-model="from" type="date" /></UFormField>
        <UFormField label="流动结束日期"><UInput v-model="through" type="date" /></UFormField>
        <UModal v-if="data?.operator?.distribution.some(entry => entry.dimension === 'category')" title="按类别筛选" description="类别筛选应用于新增看板。">
          <UButton type="button" color="neutral" variant="outline" icon="i-lucide-filter">类别筛选</UButton>
          <template #body>
            <StockCategoryRail :selected="categories" @change="categories = $event" />
            <UCheckbox v-model="uncategorized" label="包含未分类物品" />
          </template>
          <template #footer="{ close }">
            <UButton type="button" @click="close(); apply()">应用类别</UButton>
          </template>
        </UModal>
        <UButton class="touch w-fit" type="submit" :disabled="busy">查看范围</UButton>
      </div>
    </form>
    <p v-if="busy" role="status">正在查询…</p>
    <p v-if="failure" class="error" role="alert">{{ errorMessage(failure) }}</p>
    <template v-if="data">
      <Restrictions :restrictions="data.restrictions" />
      <section v-if="data.actions.length" class="stack" aria-label="快捷作业">
        <h2>快捷作业</h2>
        <div class="actions">
          <a v-for="action in data.actions" :key="action.href" class="touch text-link" :href="action.href">{{ action.label }}</a>
        </div>
      </section>
      <template v-if="data.operator">
        <Restrictions :restrictions="data.operator.restrictions" />
        <OperatorDashboardPanels :panels="data.operator" />
      </template>
      <div class="report-cards">
        <article v-for="card in data.cards" :key="card.label" class="panel stack">
          <h2><a class="touch text-link" :href="reportPath(card.destination, card.filters)">{{ card.label }}</a></h2>
          <Totals :totals="card.totals" />
        </article>
      </div>
    </template>
  </Shell>
</template>

<style scoped>
.report-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(18rem, 100%), 1fr)); gap: 1rem; }
</style>
