<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { ref, shallowRef } from 'vue'
import Shell from '../OperatorShell.vue'
import { ApiError, api, errorMessage } from '../api'
import PlaceFilter from '../components/reports/ReportPlaceFilter.vue'
import Restrictions from '../components/reports/ReportRestrictions.vue'
import Totals from '../components/reports/ReportTotals.vue'
import { requireLogin } from '../privacy'
import { reportPath, views, type DashboardData } from '../reportBrowse'
import type { Session } from '../wire'

const props = defineProps<{ session: Session; data: DashboardData }>()
const data = shallowRef<DashboardData | null>(props.data)
const placeId = ref(new URLSearchParams(window.location.search).get('placeId'))
const failure = ref<ApiError>()
const busy = ref(false)
const placeFilterKey = ref(0)
async function apply() {
  if (busy.value) return
  busy.value = true
  data.value = null
  failure.value = undefined
  const path = reportPath('/dashboard', { placeId: placeId.value })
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
      <UButton class="touch w-fit" type="submit" :disabled="busy">查看范围</UButton>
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
