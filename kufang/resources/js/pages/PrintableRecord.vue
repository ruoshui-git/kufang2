<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../OperatorShell.vue'
import { kindName, siteTime } from '../locale'
import { placeName, roles } from '../admin'
import type { Display, Posted, Session } from '../wire'

type Attribution = Record<'activity' | keyof typeof roles, { id: string; label: string } | null>
const { data, session, display, attribution } = defineProps<{ data: Posted; session: Session; display?: Display; attribution?: Attribution }>()
const print = () => window.print()
</script>

<template>
  <Head title="业务凭证" />
  <Shell :session="session">
    <article class="stack">
      <h1>业务凭证 {{ data.eventId }}</h1>
      <dl class="details panel">
        <dt>业务类型</dt><dd>{{ kindName(data.kind) }}</dd>
        <dt>营业日期</dt><dd><time :datetime="data.businessDate">{{ data.businessDate }}</time></dd>
        <dt>生效时间</dt><dd><time :datetime="data.effectiveAt">{{ siteTime(data.effectiveAt) }}</time></dd>
        <dt>记录时间</dt><dd><time :datetime="data.recordedAt">{{ siteTime(data.recordedAt) }}</time></dd>
        <dt>明细行数</dt><dd>{{ data.lineCount }}</dd>
        <template v-for="(record, key) in attribution" :key="key">
          <template v-if="record"><dt>{{ key === 'activity' ? '活动' : roles[key] }}</dt><dd>{{ record.label }}</dd></template>
        </template>
        <template v-if="data.originalId"><dt>原始凭证</dt><dd>{{ data.originalId }}</dd></template>
        <dt>涉及库位</dt><dd><ul><li v-for="place in data.placeIds" :key="place">{{ placeName(display?.places[place]) }}</li></ul></dd>
        <template v-if="data.loanAllocationIds.length">
          <dt>借用明细编号</dt>
          <dd><ul><li v-for="id in data.loanAllocationIds" :key="id">{{ id }}</li></ul></dd>
        </template>
        <template v-if="data.expiredLotIds.length">
          <dt>已过期批次</dt>
          <dd><ul><li v-for="id in data.expiredLotIds" :key="id">{{ display?.lots[id] ?? '—' }}</li></ul></dd>
        </template>
        <template v-if="data.attachmentIds.length">
          <dt>凭证附件</dt>
          <dd>
            <ul>
              <li v-for="(id, index) in data.attachmentIds" :key="id">
                <a class="text-link touch" :href="`/api/v1/attachments/${id}/original`">查看附件 {{ index + 1 }}</a>
              </li>
            </ul>
          </dd>
        </template>
      </dl>
      <UButton class="touch print-action w-fit" type="button" @click="print">打印凭证</UButton>
    </article>
  </Shell>
</template>
