<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { ref } from 'vue'
import Shell from '../Shell.vue'
import type { HoldingsData, Session } from '../wire'

const { data, session } = defineProps<{ data: HoldingsData; session: Session }>()
const page = usePage()
const initial = new URL(page.url, window.location.origin).searchParams
const search = ref(initial.get('q') ?? '')
const condition = ref(initial.get('condition') ?? '')
const expiry = ref(initial.get('expiry') ?? '')
const busy = ref(false)

function browse(cursor?: string) {
  if (busy.value) return
  const params = new URL(page.url, window.location.origin).searchParams
  if (cursor) {
    params.set('cursor', cursor)
  } else {
    params.delete('cursor')
    for (const [key, value] of [['q', search.value], ['condition', condition.value], ['expiry', expiry.value]] as const) {
      if (value === '') params.delete(key)
      else params.set(key, value)
    }
  }

  const query = params.toString()
  router.get(query ? `/holdings?${query}` : '/holdings', {}, {
    only: ['data'],
    preserveState: true,
    preserveScroll: true,
    onStart: () => { busy.value = true },
    onFinish: () => { busy.value = false },
  })
}
</script>

<template>
  <Head title="Holdings" />
  <Shell :session="session">
    <h1>Holdings</h1>
    <form @submit.prevent="browse()">
      <fieldset :disabled="busy">
        <legend>Filter holdings</legend>
        <div>
          <label for="q">Item name or code</label>
          <input id="q" v-model="search" type="search" />
        </div>
        <div>
          <label for="condition">Condition</label>
          <select id="condition" v-model="condition">
            <option value="">Any condition</option>
            <option value="fit">Fit</option>
            <option value="damaged">Damaged</option>
          </select>
        </div>
        <div>
          <label for="expiry">Expiry</label>
          <select id="expiry" v-model="expiry">
            <option value="">Any expiry</option>
            <option value="none">No lot</option>
            <option value="valid">Valid</option>
            <option value="expired">Expired</option>
            <option value="uncertain">Uncertain</option>
            <option value="unknown">Unknown</option>
          </select>
        </div>
        <button type="submit">Apply filters</button>
      </fieldset>
    </form>
    <p role="status" aria-live="polite">
      {{ busy ? 'Loading holdings…' : `${data.rows.length} holdings on this page.` }}
    </p>
    <div v-if="data.rows.length" class="table-scroll" tabindex="0" role="region"
      aria-label="Holding results">
      <table>
        <thead>
          <tr>
            <th scope="col">Item</th>
            <th scope="col">Place</th>
            <th scope="col">Quantity</th>
            <th scope="col">Condition</th>
            <th scope="col">Tracking</th>
            <th scope="col">Expiry</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in data.rows" :key="row.holdingId">
            <th scope="row">{{ row.itemName }} ({{ row.itemCode }})</th>
            <td>{{ row.placeId }}</td>
            <td>{{ row.qty }} {{ row.baseUnit }}</td>
            <td>{{ row.condition }}</td>
            <td>{{ row.lotId ?? row.unitId ?? '—' }}</td>
            <td>{{ row.expiry }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <button v-if="data.nextCursor" type="button" :disabled="busy"
      @click="browse(data.nextCursor)">Next page</button>
  </Shell>
</template>
