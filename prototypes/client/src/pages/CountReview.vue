<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Shell from '../Shell.vue'
import { errorMessage, useCommand } from '../api'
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
  <Head title="Count review" />
  <Shell :session="session">
    <h1>Review count</h1>
    <dl>
      <dt>Count</dt><dd>{{ data.id }}</dd>
      <dt>Observed at</dt><dd><time :datetime="data.observedAt">{{ data.observedAt }}</time></dd>
    </dl>
    <div v-if="data.rows.length" class="table-scroll" tabindex="0" role="region" aria-label="Count rows">
      <table>
        <thead>
          <tr>
            <th scope="col">Item</th>
            <th scope="col">Place</th>
            <th scope="col">Condition</th>
            <th scope="col">Tracking</th>
            <th scope="col">Expected</th>
            <th scope="col">Observed</th>
            <th scope="col">Reason</th>
            <th scope="col">Damaged stock sources</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in data.rows" :key="JSON.stringify(row.key)">
            <th scope="row">{{ row.key.itemId }}</th>
            <td>{{ row.key.placeId }}</td>
            <td>{{ row.key.condition }}</td>
            <td>{{ row.key.lotId ?? row.key.unitId ?? '—' }}</td>
            <td>{{ row.baseline }}</td>
            <td>{{ row.observed ?? 'Uncounted' }}</td>
            <td class="verbatim">{{ row.reason ?? '—' }}</td>
            <td>
              <ul v-if="row.damageFrom.length">
                <li v-for="source in row.damageFrom" :key="source.deltaId">
                  {{ source.qty }} from arrival {{ source.deltaId }}
                </li>
              </ul>
              <span v-else>—</span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-else>This count has no holding rows.</p>
    <p v-if="error" ref="errorSummary" tabindex="-1" role="alert">{{ errorMessage(error) }}</p>
    <p v-if="approvalId" role="status">Approval requested. Reference {{ approvalId }}.</p>
    <div v-else class="actions">
      <button type="button" :disabled="busy" @click="confirm">Confirm count</button>
      <button v-if="hasDifference" type="button" :disabled="busy" @click="requestApproval">Request approval</button>
    </div>
  </Shell>
</template>
