<script setup lang="ts">
import { useEditorUnitName } from '../components/editors/editorUnitName'
import { Head } from '@inertiajs/vue3'
import { computed } from 'vue'
import Shell from '../OperatorShell.vue'
import { placeName } from '../admin'
import { errorMessage, useCommand } from '../api'
import { useEditorAsync } from '../editorAsync'
import { conditions, siteTime } from '../locale'
import { approvalCommands, traceLabel } from '../movement'
import type { ApprovalDetail, ApprovalReviewData } from '../movement'
import type { Session } from '../wire'

const unitName = useEditorUnitName()

const props = defineProps<{ session: Session; data: ApprovalDetail; review: ApprovalReviewData }>()
const { error, submit } = useCommand(() => props.session)
const { locked, run, navigationRetry, retryNavigation } = useEditorAsync()
const stale = computed(() => error.value?.code === 'REVIEW_REQUIRED' || error.value?.code === 'STALE_VERSION')
const signed = (qty: string) => qty === '0' || qty.startsWith('-') ? qty : '+' + qty

async function approve() {
  if (!props.review.canApprove) return
  await run(async navigate => {
    const result = await submit<{ eventId: string }>(
      `/approvals/${props.data.id}/approve`, { basisDigest: props.data.basisDigest },
    )
    if (result) navigate(`/events/${result.eventId}`)
  })
}
</script>

<template>
  <Head :title="`审核${approvalCommands[data.command]}`" />
  <Shell :session="session" :title="`审核${approvalCommands[data.command]}`">
    <h1>审核{{ approvalCommands[data.command] }}</h1>
    <section class="panel stack">
      <dl class="details">
        <dt>状态</dt><dd><UBadge :color="data.status === 'pending' ? 'warning' : 'success'" variant="subtle">
          {{ data.status === 'pending' ? '待审批' : '已审批' }}
        </UBadge></dd>
        <dt>生效时间</dt><dd>{{ siteTime(review.effectiveAt) }}</dd>
        <dt>依据摘要</dt><dd class="break-anywhere">{{ data.basisDigest }}</dd>
        <template v-if="review.reason"><dt>原因</dt><dd class="break-anywhere">{{ review.reason }}</dd></template>
      </dl>
      <a v-if="data.eventId" class="text-link touch w-fit" :href="`/events/${data.eventId}`">查看入账凭证</a>
    </section>
    <section class="panel stack">
      <h2>各单位调整合计</h2>
      <div v-for="total in review.totals" :key="total.baseUnit" class="stack">
        <h3>{{ unitName(total.baseUnit) }}</h3>
        <dl class="details">
          <dt>增加</dt><dd>{{ total.increase }}</dd>
          <dt>减少</dt><dd>{{ total.decrease }}</dd>
          <dt>净变化</dt><dd>{{ signed(total.net) }}</dd>
          <dt>调整总量</dt><dd>{{ total.touched }}</dd>
        </dl>
      </div>
      <UEmpty v-if="!review.totals.length" title="库存数量没有变化" />
    </section>
    <section v-if="review.rows.length" class="stack">
      <h2>调整明细</h2>
      <ul class="fields">
        <li v-for="(row, index) in review.rows" :key="index" class="panel stack">
          <h3 class="break-anywhere">{{ review.display.items[row.key.itemId]?.name }}</h3>
          <p class="break-anywhere">{{ placeName(review.display.places[row.key.placeId]) }} · {{ conditions[row.key.condition] }}</p>
          <p v-if="traceLabel(review.display, row.key)" class="break-anywhere">{{ traceLabel(review.display, row.key) }}</p>
          <p>变化 {{ signed(row.delta) }} {{ unitName(row.baseUnit) }}</p>
          <p v-if="row.reason" class="break-anywhere">{{ row.reason }}</p>
          <p v-for="source in row.damageFrom" :key="source.deltaId">损坏批段 {{ source.deltaId }} · {{ source.qty }} {{ unitName(row.baseUnit) }}</p>
        </li>
      </ul>
    </section>
    <p v-if="error" ref="errorSummary" tabindex="-1" role="alert" class="error">{{ errorMessage(error) }}</p>
    <div class="actions">
      <UButton v-if="stale" :href="`/approvals/${data.id}`" class="touch" color="neutral" variant="outline" type="button">重新加载审核</UButton>
      <UButton v-if="review.canApprove && !stale" class="touch" :disabled="locked" @click="approve">批准并入账</UButton>
      <UButton v-if="navigationRetry" class="touch" @click="retryNavigation">继续打开凭证</UButton>
      <a class="text-link touch" href="/approvals">返回待审批</a>
    </div>
  </Shell>
</template>
