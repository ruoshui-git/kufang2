<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed } from 'vue'
import Shell from '../OperatorShell.vue'
import { placeName } from '../admin'
import { siteTime, unitName } from '../locale'
import type { LoanContext } from '../loanCount'
import type { Display, Loan, Session } from '../wire'

const props = defineProps<{ data: Loan; session: Session; display?: Display; loanContext: LoanContext }>()
const outstanding = computed(() => props.data.allocations.some(row => row.remaining !== '0'))
</script>

<template>
  <Head title="借出明细" />
  <Shell :session="session">
    <h1>借出记录 {{ data.checkoutId }}</h1>
    <div class="actions">
      <a class="touch text-link" href="/loans">返回借用记录</a>
      <a class="touch text-link" :href="`/events/${data.checkoutId}`">查看借出凭证</a>
      <a v-if="outstanding" class="touch text-link" :href="`/loans/${data.checkoutId}/settle`">结算此借用</a>
    </div>
    <dl class="panel details">
      <dt>借用人</dt><dd>{{ loanContext.memberName }}</dd>
      <dt>活动</dt><dd>{{ loanContext.activity?.label ?? '—' }}</dd>
      <dt>借出时间</dt><dd>{{ siteTime(loanContext.effectiveAt) }}</dd>
      <dt>应还日期</dt><dd><time v-if="data.dueOn" :datetime="data.dueOn">{{ data.dueOn }}</time><span v-else>未指定</span></dd>
      <dt>结算状态</dt><dd>{{ outstanding ? '待结算' : '已结算' }}</dd>
    </dl>
    <h2>借出物品</h2>
    <ol class="stack">
      <li v-for="line in data.allocations" :key="line.id" class="panel stack">
        <h3>{{ display?.items[line.itemId]?.name ?? '物品' }}</h3>
        <dl class="details">
          <dt>原库位</dt><dd>{{ placeName(display?.places[line.origin]) }}</dd>
          <template v-if="line.lotId"><dt>批次</dt><dd>{{ display?.lots[line.lotId] }}</dd></template>
          <template v-if="line.unitId"><dt>单件编号</dt><dd>{{ display?.units[line.unitId] }}</dd></template>
          <dt>借出</dt><dd>{{ line.lent }} {{ unitName(display?.items[line.itemId]?.baseUnit ?? '') }}</dd>
          <dt>待结算</dt><dd>{{ line.remaining }} {{ unitName(display?.items[line.itemId]?.baseUnit ?? '') }}</dd>
        </dl>
      </li>
    </ol>
    <template v-if="loanContext.settlements.length">
      <h2>结算凭证</h2>
      <ul class="stack">
        <li v-for="event in loanContext.settlements" :key="event.eventId">
          <a class="touch text-link" :href="`/events/${event.eventId}`">结算凭证 {{ event.eventId }} · {{ siteTime(event.effectiveAt) }}</a>
        </li>
      </ul>
    </template>
  </Shell>
</template>
