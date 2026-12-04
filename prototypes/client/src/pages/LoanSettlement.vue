<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Shell from '../Shell.vue'
import { errorMessage, useCommand } from '../api'
import type { Loan, Posted, Session } from '../wire'

const { data, session } = defineProps<{ data: Loan; session: Session }>()
const outstanding = computed(() => data.allocations.filter(allocation => allocation.remaining !== '0'))
const chosen = ref(outstanding.value[0]?.id ?? '')
const allocation = computed(() => outstanding.value.find(line => line.id === chosen.value))
const qty = ref(allocation.value?.remaining ?? '')
const to = ref(allocation.value?.origin ?? '')
const outcome = ref<'returned' | 'damaged' | 'lost'>('returned')
const { busy, error, submit } = useCommand(() => session)
const fields = {
  '/lines/0/qty': 'Quantity',
  '/lines/0/to': 'Destination place ID',
  '/lines/0/outcome': 'Outcome',
}

function selectAllocation() {
  qty.value = allocation.value?.remaining ?? ''
  to.value = allocation.value?.origin ?? ''
}

async function settle() {
  const selected = allocation.value
  if (!selected) return
  const result = await submit<Posted>('/settlements', {
    effectiveAt: null,
    lines: [{
      loanAllocationId: selected.id,
      memberId: data.memberId,
      qty: qty.value,
      lotId: selected.lotId,
      unitId: selected.unitId,
      outcome: outcome.value,
      to: outcome.value === 'lost' ? null : to.value,
    }],
  })
  if (result) window.location.assign(`/events/${result.eventId}/print`)
}
</script>

<template>
  <Head title="Settle loan" />
  <Shell :session="session">
    <h1>Settle loan {{ data.checkoutId }}</h1>
    <dl>
      <dt>Borrower ID</dt><dd>{{ data.memberId }}</dd>
      <dt>Due date</dt><dd>{{ data.dueOn ?? 'No due date' }}</dd>
    </dl>
    <p v-if="!outstanding.length">This loan is fully settled.</p>
    <template v-else>
      <p v-if="error" id="settlement-error" ref="errorSummary" tabindex="-1" role="alert">
        {{ errorMessage(error, fields) }}
      </p>
      <form @submit.prevent="settle">
        <fieldset :disabled="busy">
          <legend>Settlement</legend>
          <div>
            <label for="allocation">Loan allocation</label>
            <select id="allocation" v-model="chosen" @change="selectAllocation">
              <option v-for="line in outstanding" :key="line.id" :value="line.id">
                Item {{ line.itemId }} · {{ line.remaining }} remaining · {{ line.id }}
              </option>
            </select>
          </div>
          <dl v-if="allocation">
            <dt>Origin place</dt><dd>{{ allocation.origin }}</dd>
            <dt>Lent</dt><dd>{{ allocation.lent }}</dd>
            <dt>Remaining</dt><dd>{{ allocation.remaining }}</dd>
            <template v-if="allocation.lotId"><dt>Lot</dt><dd>{{ allocation.lotId }}</dd></template>
            <template v-if="allocation.unitId"><dt>Unit</dt><dd>{{ allocation.unitId }}</dd></template>
          </dl>
          <div>
            <label for="quantity">Quantity in base units</label>
            <input id="quantity" v-model="qty" inputmode="decimal" required
              :aria-invalid="error?.field === '/lines/0/qty' || undefined"
              :aria-describedby="error?.field === '/lines/0/qty' ? 'settlement-error' : undefined" />
          </div>
          <div>
            <label for="outcome">Outcome</label>
            <select id="outcome" v-model="outcome"
              :aria-invalid="error?.field === '/lines/0/outcome' || undefined"
              :aria-describedby="error?.field === '/lines/0/outcome' ? 'settlement-error' : undefined">
              <option value="returned">Returned</option>
              <option value="damaged">Returned damaged</option>
              <option value="lost">Lost</option>
            </select>
          </div>
          <div v-if="outcome !== 'lost'">
            <label for="destination">Destination place ID</label>
            <input id="destination" v-model="to" required
              :aria-invalid="error?.field === '/lines/0/to' || undefined"
              :aria-describedby="error?.field === '/lines/0/to' ? 'settlement-error' : undefined" />
          </div>
          <button type="submit">{{ busy ? 'Recording…' : 'Record settlement' }}</button>
        </fieldset>
      </form>
    </template>
  </Shell>
</template>
