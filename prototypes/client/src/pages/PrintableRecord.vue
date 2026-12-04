<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../Shell.vue'
import type { Posted, Session } from '../wire'

const { data, session } = defineProps<{ data: Posted; session: Session }>()
const print = () => window.print()
</script>

<template>
  <Head :title="`Record ${data.eventId}`" />
  <Shell :session="session">
    <article>
      <h1>Record {{ data.eventId }}</h1>
      <dl>
        <dt>Operation</dt><dd>{{ data.kind }}</dd>
        <dt>Business date</dt><dd><time :datetime="data.businessDate">{{ data.businessDate }}</time></dd>
        <dt>Effective time</dt><dd><time :datetime="data.effectiveAt">{{ data.effectiveAt }}</time></dd>
        <dt>Recorded time</dt><dd><time :datetime="data.recordedAt">{{ data.recordedAt }}</time></dd>
        <dt>Line count</dt><dd>{{ data.lineCount }}</dd>
        <template v-if="data.originalId"><dt>Original record</dt><dd>{{ data.originalId }}</dd></template>
        <dt>Places</dt><dd><ul><li v-for="place in data.placeIds" :key="place">{{ place }}</li></ul></dd>
        <template v-if="data.loanAllocationIds.length">
          <dt>Loan allocations</dt>
          <dd><ul><li v-for="id in data.loanAllocationIds" :key="id">{{ id }}</li></ul></dd>
        </template>
        <template v-if="data.expiredLotIds.length">
          <dt>Expired lots</dt>
          <dd><ul><li v-for="id in data.expiredLotIds" :key="id">{{ id }}</li></ul></dd>
        </template>
        <template v-if="data.attachmentIds.length">
          <dt>Evidence</dt>
          <dd>
            <ul>
              <li v-for="(id, index) in data.attachmentIds" :key="id">
                <a :href="`/api/v1/attachments/${id}/original`">Open attachment {{ index + 1 }}</a>
              </li>
            </ul>
          </dd>
        </template>
      </dl>
      <button class="print-action" type="button" @click="print">Print record</button>
    </article>
  </Shell>
</template>
