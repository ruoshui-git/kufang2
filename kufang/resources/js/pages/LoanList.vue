<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { reactive } from 'vue'
import Shell from '../OperatorShell.vue'
import { queryPath } from '../admin'
import { loanStatuses, type LoanFilters, type LoanStatusFilter, type LoanSummary } from '../loanCount'
import type { PageRows, Session } from '../wire'

const props = defineProps<{ data: PageRows<LoanSummary>; session: Session; loanFilters?: LoanFilters }>()
const params = new URLSearchParams(window.location.search)
const filters = reactive({
  status: (params.get('status') ?? 'outstanding') as LoanStatusFilter,
  memberId: params.get('memberId') ?? '', placeId: params.get('placeId') ?? '', activityId: params.get('activityId') ?? '',
})
const nextPage = props.data.nextCursor ? queryPath('/loans', { ...filters, cursor: props.data.nextCursor, limit: params.get('limit') }) : null
</script>

<template>
  <Head title="借用记录" />
  <Shell :session="session">
    <h1>借用记录</h1>
    <div class="actions">
      <a class="touch text-link" href="/loans/new">新建借出</a>
      <a class="touch text-link" href="/settlements/new">新建结算</a>
    </div>
    <form action="/loans" class="panel stack">
      <div class="fields">
        <div class="field">
          <label for="loan-status">结算状态</label>
          <select id="loan-status" v-model="filters.status" name="status" class="touch">
            <option v-for="(label, value) in loanStatuses" :key="value" :value="value">{{ label }}</option>
          </select>
        </div>
        <div class="field">
          <label for="loan-member">借用人</label>
          <select id="loan-member" v-model="filters.memberId" class="touch">
            <option value="">全部借用人</option>
            <option v-for="(name, id) in loanFilters?.members" :key="id" :value="id">{{ name }}</option>
          </select>
          <input v-if="filters.memberId" type="hidden" name="memberId" :value="filters.memberId">
        </div>
        <div class="field">
          <label for="loan-origin">原库位</label>
          <select id="loan-origin" v-model="filters.placeId" class="touch">
            <option value="">全部库位</option>
            <option v-for="place in loanFilters?.places" :key="place.id" :value="place.id">{{ place.label }} · {{ place.codePath }}</option>
          </select>
          <input v-if="filters.placeId" type="hidden" name="placeId" :value="filters.placeId">
        </div>
        <div class="field">
          <label for="loan-activity">活动</label>
          <select id="loan-activity" v-model="filters.activityId" class="touch">
            <option value="">全部活动</option>
            <option v-for="(label, id) in loanFilters?.activities" :key="id" :value="id">{{ label }}</option>
          </select>
          <input v-if="filters.activityId" type="hidden" name="activityId" :value="filters.activityId">
        </div>
      </div>
      <UButton class="touch w-fit" type="submit">筛选借用</UButton>
    </form>
    <ul v-if="data.rows.length" class="stack" aria-label="借用结果">
      <li v-for="row in data.rows" :key="row.checkoutId" class="panel stack">
        <a class="touch text-link" :href="`/loans/${row.checkoutId}`">借出记录 {{ row.checkoutId }}</a>
        <dl class="details">
          <dt>借用人</dt><dd>{{ loanFilters?.members[row.memberId] ?? row.memberId }}</dd>
          <dt>活动</dt><dd>{{ row.activity?.label ?? '—' }}</dd>
          <dt>应还日期</dt><dd><time v-if="row.dueOn" :datetime="row.dueOn">{{ row.dueOn }}</time><span v-else>未指定</span></dd>
          <dt>结算状态</dt><dd>{{ loanStatuses[row.status] }}</dd>
        </dl>
      </li>
    </ul>
    <p v-else>没有符合条件的借用记录。</p>
    <a v-if="nextPage" class="touch text-link" :href="nextPage">下一页</a>
  </Shell>
</template>
