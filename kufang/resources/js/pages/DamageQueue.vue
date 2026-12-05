<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Shell from '../OperatorShell.vue'
import { placeName, queryPath } from '../admin'
import { unitName } from '../locale'
import { damageActions, traceLabel } from '../movement'
import type { Arrival, DamageAction, DamageOptions } from '../movement'
import type { PageRows, Session } from '../wire'

const props = defineProps<{ session: Session; data: PageRows<Arrival>; damageOptions: DamageOptions }>()
const query = new URLSearchParams(location.search)
const placeId = ref(query.get('placeId') ?? '')
const itemId = query.get('itemId')
const selected = ref<string[]>([])
const selectedRows = computed(() => props.data.rows.filter(row => selected.value.includes(row.arrivalDeltaId)))

function mayStart(action: DamageAction) {
  return selectedRows.value.length > 0 && selectedRows.value.length <= 100
    && selectedRows.value.every(row => props.damageOptions.actions[row.key.placeId]?.includes(action))
}
function begin(action: DamageAction) {
  return queryPath('/movements/new/damage', { action, arrival: selectedRows.value.map(row => row.arrivalDeltaId).join(',') })
}
function filter() {
  location.assign(queryPath('/damage', { placeId: placeId.value, itemId }))
}
</script>

<template>
  <Head title="待处理损坏" />
  <Shell :session="session">
    <h1>待处理损坏</h1>
    <form class="panel fields" aria-label="筛选待处理损坏" @submit.prevent="filter">
      <div class="field">
        <label for="damage-place">库位</label>
        <select id="damage-place" v-model="placeId" class="touch">
          <option value="">所有可见库位</option>
          <option v-if="placeId && !damageOptions.places.some(place => place.id === placeId)" :value="placeId">当前范围</option>
          <option v-for="place in damageOptions.places" :key="place.id" :value="place.id">{{ placeName(place) }}</option>
        </select>
      </div>
      <UButton class="touch w-fit self-end" type="submit">筛选</UButton>
    </form>
    <div v-if="damageOptions.available.length" class="actions">
      <template v-for="action in damageOptions.available" :key="action">
        <a v-if="mayStart(action)" class="text-link touch" :href="begin(action)">{{ damageActions[action] }}</a>
        <a v-else-if="action !== 'repair' && !selected.length" class="text-link touch" :href="queryPath('/movements/new/damage', { action })">{{ damageActions[action] }}</a>
      </template>
    </div>
    <p v-if="selected.length && !damageOptions.available.some(mayStart)" role="status">请选取有相同处理权限的损坏批段，每次最多 100 项。</p>
    <ul v-if="data.rows.length" class="fields">
      <li v-for="row in data.rows" :key="row.arrivalDeltaId" class="panel stack">
        <h2 class="break-anywhere">{{ damageOptions.display.items[row.key.itemId]?.name }}</h2>
        <p class="break-anywhere">{{ placeName(damageOptions.display.places[row.key.placeId]) }}</p>
        <p v-if="traceLabel(damageOptions.display, row.key)" class="break-anywhere">{{ traceLabel(damageOptions.display, row.key) }}</p>
        <p>剩余 {{ row.remaining }} {{ unitName(row.baseUnit) }}</p>
        <label v-if="damageOptions.actions[row.key.placeId]?.length" class="place-choice touch">
          <input v-model="selected" type="checkbox" :value="row.arrivalDeltaId" /> 选择损坏批段 {{ row.arrivalDeltaId }}
        </label>
      </li>
    </ul>
    <p v-else>没有待处理损坏库存。</p>
    <a v-if="data.nextCursor" class="text-link touch" :href="queryPath('/damage', { cursor: data.nextCursor, placeId: query.get('placeId'), itemId })">下一页</a>
  </Shell>
</template>
