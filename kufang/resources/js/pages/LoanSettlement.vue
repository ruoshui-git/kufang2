<script setup lang="ts">
import { siteTime } from '../locale'
import DraftReview from './DraftReview.vue'
import type { LoanContext, LoanCountOptions } from '../loanCount'
import type { DraftInitial, Loan, Session } from '../wire'

const { data, session, placeOptions = [], loanContext } = defineProps<{
  data: Loan; session: Session; placeOptions?: LoanCountOptions['places']; loanContext?: LoanContext
}>()
const outstanding = data.allocations.filter(allocation => allocation.remaining !== '0')
const allocation = outstanding.find(line => placeOptions.some(place => place.id === line.origin))
const initial: DraftInitial = {
  kind: 'settlement',
  id: crypto.randomUUID(),
  input: {
    effectiveAt: null,
    lines: allocation ? [{
      loanAllocationId: allocation.id, memberId: data.memberId, qty: allocation.remaining,
      lotId: allocation.lotId, unitId: allocation.unitId, outcome: 'returned', to: allocation.origin,
    }] : [],
  },
}
</script>

<template>
  <DraftReview :initial="initial" :session="session" :loan-count-options="{ places: placeOptions }"
    :recovery-source="`checkout.${data.checkoutId}`" :back="`/loans/${data.checkoutId}`">
    <template #summary-context>
      <dl class="details">
        <dt>借用人</dt><dd>{{ loanContext?.memberName ?? data.memberId }}</dd>
        <template v-if="loanContext?.effectiveAt"><dt>借出时间</dt><dd>{{ siteTime(loanContext.effectiveAt) }}</dd></template>
        <template v-if="loanContext?.activity"><dt>活动</dt><dd>{{ loanContext.activity.label }}</dd></template>
        <dt>应还日期</dt><dd>{{ data.dueOn ?? '未指定' }}</dd>
      </dl>
      <a class="touch text-link" :href="`/loans/${data.checkoutId}`">查看借出记录</a>
    </template>
    <template v-if="!allocation" #editor>
      <UEmpty :title="outstanding.length ? '当前没有可办理结算的借用明细' : '此借用记录已全部结算'" />
    </template>
  </DraftReview>
</template>
