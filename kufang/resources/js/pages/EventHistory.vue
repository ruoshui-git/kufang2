<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { ref } from 'vue'
import Shell from '../OperatorShell.vue'
import { queryPath } from '../admin'
import { kindName, recordStates, siteTime } from '../locale'
import type { EventSummary, PageRows, PlaceOption, Session } from '../wire'

defineProps<{ data: PageRows<EventSummary>; session: Session; placeOptions?: PlaceOption[] }>()
const query = new URLSearchParams(window.location.search)
const placeId = ref(query.get('placeId') ?? '')
const kind = ref(query.get('kind') ?? '')
const kinds = ['receipt', 'issue', 'transfer', 'damage', 'repair', 'checkout', 'settle', 'count', 'opening', 'opening_declaration',
  'reverse', 'correction', 'provenance', 'custody_recovery']
function filter() {
  window.location.assign(queryPath('/events', { placeId: placeId.value, kind: kind.value }))
}
function detail(id: string) {
  return queryPath(`/events/${id}`, { back: `/events${window.location.search}#event-${id}` })
}
</script>

<template>
  <Head title="业务记录" />
  <Shell :session="session">
    <h1>业务记录</h1>
    <form class="panel stack" aria-label="筛选业务记录" @submit.prevent="filter">
      <div class="fields">
        <div class="field">
          <label for="event-place">库位</label>
          <select v-if="placeOptions" id="event-place" v-model="placeId" class="touch">
            <option value="">全部库位</option>
            <option v-for="place in placeOptions" :key="place.id" :value="place.id">{{ place.label }} · {{ place.codePath ?? place.code }}</option>
          </select>
          <input v-else id="event-place" v-model.trim="placeId" class="touch" />
        </div>
        <div class="field">
          <label for="event-kind">业务类型</label>
          <select id="event-kind" v-model="kind" class="touch">
            <option value="">全部类型</option>
            <option v-for="value in kinds" :key="value" :value="value">{{ kindName(value) }}</option>
          </select>
        </div>
      </div>
      <UButton class="touch w-fit" type="submit">筛选</UButton>
    </form>
    <p v-if="!data.rows.length">没有符合条件的业务记录。</p>
    <ul v-else class="stack">
      <li v-for="row in data.rows" :id="`event-${row.eventId}`" :key="row.eventId" class="panel stack">
        <a class="touch text-link w-fit" :href="detail(row.eventId)">{{ kindName(row.kind) }}凭证 {{ row.eventId }}</a>
        <p>{{ recordStates[row.state] }} · <time :datetime="row.effectiveAt">{{ siteTime(row.effectiveAt) }}</time> · {{ row.lineCount }} 项</p>
      </li>
    </ul>
    <a v-if="data.nextCursor" class="touch text-link" :href="queryPath('/events', {
      cursor: data.nextCursor, placeId: query.get('placeId'), kind: query.get('kind'),
    })">下一页</a>
  </Shell>
</template>
