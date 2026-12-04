<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../Shell.vue'
import type { HoldingsFilter, ReportData, Session } from '../wire'

const { data, session } = defineProps<{ data: ReportData; session: Session }>()
const labels: Record<keyof HoldingsFilter, string> = {
  placeId: 'Place', itemId: 'Item', lotId: 'Lot', unitId: 'Tracked unit',
  condition: 'Condition', expiry: 'Expiry', q: 'Item search', asOf: 'Requested cutoff',
}
</script>

<template>
  <Head title="Holdings report" />
  <Shell :session="session">
    <h1>Holdings report</h1>
    <dl>
      <dt>Report</dt><dd>{{ data.id }}</dd>
      <dt>Status</dt><dd>{{ data.status }}</dd>
      <template v-if="data.manifest">
        <dt>Effective cutoff</dt><dd><time :datetime="data.manifest.asOf">{{ data.manifest.asOf }}</time></dd>
        <dt>Rows</dt><dd>{{ data.manifest.rowCount }}</dd>
        <dt>SHA-256</dt><dd><code>{{ data.manifest.digest }}</code></dd>
        <template v-for="(value, name) in data.manifest.query" :key="name">
          <template v-if="value !== null">
            <dt>{{ labels[name] }}</dt><dd>{{ value }}</dd>
          </template>
        </template>
      </template>
    </dl>
    <p v-if="data.status === 'queued'"><a :href="`/reports/${data.id}`">Check report status</a></p>
    <p v-if="data.status === 'failed'">This report could not be generated.</p>
    <p v-if="data.status === 'ready' && data.attachmentId">
      <a :href="`/api/v1/attachments/${data.attachmentId}/original`">Download CSV</a>
    </p>
  </Shell>
</template>
