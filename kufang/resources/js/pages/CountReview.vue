<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Shell from '../OperatorShell.vue'
import { errorMessage, useCommand } from '../api'
import { conditions, siteTime } from '../locale'
import type { Count, Posted, Session } from '../wire'

const { data, session } = defineProps<{ data: Count; session: Session }>()
const { busy, error, submit } = useCommand(() => session)
const hasDifference = computed(() => data.rows.some(row => row.observed !== null && row.observed !== row.baseline))
const approvalId = ref('')
let proposalId: string | undefined

async function confirm() {
  const result = await submit<Posted>(`/counts/${data.id}/confirm`, { reviewDigest: data.reviewDigest })
  if (result) window.location.assign(`/events/${result.eventId}/print`)
}

async function requestApproval() {
  proposalId ??= crypto.randomUUID()
  const result = await submit<{ id: string }>('/approvals', {
    id: proposalId,
    command: 'count_confirm',
    input: { countId: data.id, reviewDigest: data.reviewDigest },
  })
  if (result) approvalId.value = result.id
}
</script>

<template>
  <Head title="审核盘点" />
  <Shell :session="session">
    <h1>审核盘点</h1>
    <dl class="details panel">
      <dt>盘点编号</dt><dd>{{ data.id }}</dd>
      <dt>盘点时间</dt><dd><time :datetime="data.observedAt">{{ siteTime(data.observedAt) }}</time></dd>
    </dl>
    <div v-if="data.rows.length" class="table-scroll" tabindex="0" role="region" aria-label="盘点明细">
      <table>
        <thead>
          <tr>
            <th scope="col">物品编号</th>
            <th scope="col">账面数量</th>
            <th scope="col">实盘数量</th>
            <th scope="col">库位编号</th>
            <th scope="col">状态</th>
            <th scope="col">批次或单件编号</th>
            <th scope="col">原因</th>
            <th scope="col">损坏库存来源</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in data.rows" :key="JSON.stringify(row.key)">
            <th scope="row" class="identifier">{{ row.key.itemId }}</th>
            <td class="numeric">{{ row.baseline }}</td>
            <td class="numeric">{{ row.observed ?? '未盘点' }}</td>
            <td class="identifier">{{ row.key.placeId }}</td>
            <td>{{ conditions[row.key.condition] }}</td>
            <td>{{ row.key.lotId ?? row.key.unitId ?? '—' }}</td>
            <td class="verbatim">{{ row.reason ?? '—' }}</td>
            <td>
              <ul v-if="row.damageFrom.length">
                <li v-for="source in row.damageFrom" :key="source.deltaId">
                  数量 {{ source.qty }}，来源 {{ source.deltaId }}
                </li>
              </ul>
              <span v-else>—</span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-else>此盘点没有库存明细。</p>
    <p v-if="error" ref="errorSummary" tabindex="-1" class="error" role="alert">{{ errorMessage(error) }}</p>
    <a v-if="error?.code === 'STALE_VERSION' || error?.code === 'REVIEW_REQUIRED'" class="text-link touch"
      :href="`/counts/${data.id}`">重新加载审核</a>
    <p v-if="approvalId" role="status">已提交审批，编号 {{ approvalId }}。</p>
    <div v-else class="actions">
      <UButton class="touch" type="button" :disabled="busy" @click="confirm">确认盘点</UButton>
      <UButton v-if="hasDifference" class="touch" type="button" color="neutral" variant="outline"
        :disabled="busy" @click="requestApproval">提交审批</UButton>
    </div>
  </Shell>
</template>
