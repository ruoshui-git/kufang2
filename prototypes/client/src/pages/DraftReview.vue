<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../Shell.vue'
import { errorMessage, useCommand } from '../api'
import type { Draft, Posted, Session } from '../wire'

const { data, session } = defineProps<{ data: Draft; session: Session }>()
const { busy, error, submit } = useCommand(() => session)

async function confirm() {
  if (data.status !== 'draft') return
  const result = await submit<Posted>(`/drafts/${data.id}/confirm`, { expectedVersion: data.version })
  if (result) window.location.assign(`/events/${result.eventId}/print`)
}
</script>

<template>
  <Head title="Draft review" />
  <Shell :session="session">
    <h1>Review {{ data.kind }} draft</h1>
    <dl>
      <dt>Draft</dt><dd>{{ data.id }}</dd>
      <dt>Version</dt><dd>{{ data.version }}</dd>
      <dt>Status</dt><dd>{{ data.status }}</dd>
      <dt>Effective time</dt><dd>{{ data.input.effectiveAt ?? 'When posted' }}</dd>
      <template v-if="data.input.note"><dt>Note</dt><dd class="verbatim">{{ data.input.note }}</dd></template>
      <template v-if="data.input.replacesCorrectionId">
        <dt>Replaces correction</dt><dd>{{ data.input.replacesCorrectionId }}</dd>
      </template>
      <template v-if="data.kind === 'receipt'">
        <dt>Donor</dt><dd>{{ data.input.donorId ?? '—' }}</dd>
        <template v-if="data.input.declared">
          <dt>Declared value</dt>
          <dd>{{ data.input.declared.amount }} {{ data.input.declared.currency }}</dd>
        </template>
      </template>
      <template v-if="data.kind === 'issue'"><dt>Purpose</dt><dd>{{ data.input.purpose }}</dd></template>
    </dl>
    <h2>Lines</h2>
    <ol>
      <li v-for="(line, index) in data.input.lines" :key="index">
        <dl>
          <dt>Item</dt><dd>{{ line.itemId }}</dd>
          <dt>Quantity</dt><dd>{{ line.qty }} {{ line.entryUnit }}</dd>
          <template v-if="'from' in line"><dt>From</dt><dd>{{ line.from }}</dd></template>
          <template v-if="'to' in line"><dt>To</dt><dd>{{ line.to }}</dd></template>
          <template v-if="'condition' in line">
            <dt>Condition</dt><dd>{{ line.condition }}</dd>
          </template>
          <template v-if="line.allocations.length">
            <dt>Allocations</dt>
            <dd>
              <ul>
                <li v-for="(allocation, number) in line.allocations" :key="number">
                  {{ allocation.qty }}
                  <span v-if="allocation.lotId"> · Lot {{ allocation.lotId }}</span>
                  <span v-if="allocation.unitId"> · Unit {{ allocation.unitId }}</span>
                  <ul v-if="allocation.damageFrom?.length">
                    <li v-for="source in allocation.damageFrom" :key="source.deltaId">
                      Damaged quantity {{ source.qty }} from arrival {{ source.deltaId }}
                    </li>
                  </ul>
                </li>
              </ul>
            </dd>
          </template>
        </dl>
      </li>
    </ol>
    <template v-if="data.kind === 'receipt' && data.input.evidence?.length">
      <h2>Evidence</h2>
      <ul>
        <li v-for="attachment in data.input.evidence" :key="attachment.uploadId">
          {{ attachment.filename }} ({{ attachment.required ? 'required' : 'optional' }})
        </li>
      </ul>
    </template>
    <p v-if="error" ref="errorSummary" tabindex="-1" role="alert">{{ errorMessage(error) }}</p>
    <a v-if="data.eventId" :href="`/events/${data.eventId}/print`">View printable record</a>
    <form v-if="data.status === 'draft'" @submit.prevent="confirm">
      <button type="submit" :disabled="busy">{{ busy ? 'Posting…' : 'Confirm and post' }}</button>
    </form>
  </Shell>
</template>
