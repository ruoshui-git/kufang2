<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../OperatorShell.vue'
import { conditions, expiries, siteCutoffTime } from '../locale'
import { placeName } from '../admin'
import type { Display, HoldingsFilter, ReportData, Session } from '../wire'

const { data, session, display } = defineProps<{ data: ReportData; session: Session; display?: Display }>()
const labels: Record<keyof HoldingsFilter, string> = {
  placeId: '库位', itemId: '物品', lotId: '批次', unitId: '单件',
  condition: '状态', expiry: '有效期', q: '物品搜索', asOf: '指定截止时间',
}
const statuses = { queued: '等待生成', ready: '可下载', failed: '生成失败' }

function filterValue(name: keyof HoldingsFilter, value: string) {
  if (name === 'condition') return conditions[value as keyof typeof conditions] ?? value
  if (name === 'expiry') return expiries[value as keyof typeof expiries] ?? value
  if (name === 'asOf') return siteCutoffTime(value)
  if (name === 'placeId') return placeName(display?.places[value])
  if (name === 'itemId') return display?.items[value]?.name ?? '—'
  if (name === 'lotId') return display?.lots[value] ?? '—'
  if (name === 'unitId') return display?.units[value] ?? '—'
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
        <dt>实际截止时间</dt><dd><time :datetime="data.manifest.asOf">{{ siteCutoffTime(data.manifest.asOf) }}</time></dd>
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
