<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../OperatorShell.vue'
import { conditions, expiries, siteTime } from '../locale'
import type { HoldingsFilter, ReportData, Session } from '../wire'

const { data, session } = defineProps<{ data: ReportData; session: Session }>()
const labels: Record<keyof HoldingsFilter, string> = {
  placeId: '库位编号', itemId: '物品编号', lotId: '批次编号', unitId: '单件编号',
  condition: '状态', expiry: '有效期', q: '物品搜索', asOf: '指定截止时间',
}
const statuses = { queued: '等待生成', ready: '可下载', failed: '生成失败' }

function filterValue(name: keyof HoldingsFilter, value: string) {
  if (name === 'condition') return conditions[value as keyof typeof conditions] ?? value
  if (name === 'expiry') return expiries[value as keyof typeof expiries] ?? value
  if (name === 'asOf') return siteTime(value)
  return value
}
</script>

<template>
  <Head title="库存报表" />
  <Shell :session="session">
    <h1>库存报表</h1>
    <dl class="details panel">
      <dt>报表编号</dt><dd>{{ data.id }}</dd>
      <dt>状态</dt><dd>{{ statuses[data.status] }}</dd>
      <template v-if="data.manifest">
        <dt>实际截止时间</dt><dd><time :datetime="data.manifest.asOf">{{ siteTime(data.manifest.asOf) }}</time></dd>
        <dt>行数</dt><dd>{{ data.manifest.rowCount }}</dd>
        <dt>校验值（SHA-256）</dt><dd><code>{{ data.manifest.digest }}</code></dd>
        <template v-for="(value, name) in data.manifest.query" :key="name">
          <template v-if="value != null">
            <dt>{{ labels[name] }}</dt><dd>{{ filterValue(name, value) }}</dd>
          </template>
        </template>
      </template>
    </dl>
    <a v-if="data.status === 'queued'" class="text-link touch" :href="`/reports/${data.id}`">刷新报表状态</a>
    <a v-if="data.status === 'ready' && data.attachmentId" class="text-link touch"
      :href="`/api/v1/attachments/${data.attachmentId}/original`" download>下载 CSV</a>
  </Shell>
</template>
