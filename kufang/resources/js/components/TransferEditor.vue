<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import OperationAttribution from './OperationAttribution.vue'
import { operationAttribution } from '../trace'
import DestinationDefault from './DestinationDefault.vue'
import { placeName } from '../admin'
import { conditions, unitName } from '../locale'
import type { EditorAsync } from '../editorAsync'
import type { Display, PlaceOption, PlaceSummary, TransferInput } from '../wire'

const props = defineProps<{ input: TransferInput; display?: Display; places: PlaceOption[]; remembered?: PlaceSummary | null;
  editor: EditorAsync; savedVersion?: number }>()
const { locked: busy, blocking } = props.editor
const emit = defineEmits<{ save: [input: TransferInput, preference: string | null | undefined]; buffer: [input: TransferInput] }>()
const dirty = defineModel<boolean>('dirty', { required: true })
const initial = props.remembered?.id ?? ''
const destination = ref(initial)
const overrides = ref(props.input.lines.map(line => line.to))
let original = JSON.stringify(overrides.value)
const attribution = ref(operationAttribution(props.input))
let originalAttribution = JSON.stringify(attribution.value)
const lines = computed(() => props.input.lines.map((line, index) => ({ ...line, to: overrides.value[index] || destination.value || line.to })))
const attributionPlaces = computed(() => [...new Set(lines.value.flatMap(line => [line.to, line.from]))].sort())
watch([destination, overrides, attribution], () => {
  dirty.value = destination.value !== initial || JSON.stringify(overrides.value) !== original
    || JSON.stringify(attribution.value) !== originalAttribution
  emit('buffer', { ...props.input, ...attribution.value, lines: lines.value })
}, { deep: true, flush: 'sync' })
watch(() => props.savedVersion, () => {
  original = JSON.stringify(overrides.value)
  originalAttribution = JSON.stringify(attribution.value)
  dirty.value = false
})
function save() {
  if (!dirty.value || busy.value || blocking.value) return
  emit('save', { ...props.input, ...attribution.value, lines: lines.value }, destination.value === initial ? undefined : destination.value || null)
}
</script>

<template>
  <form class="stack" aria-label="编辑调拨草稿" @submit.prevent="save">
    <h2>调拨明细</h2>
    <fieldset class="panel stack" :disabled="busy">
      <DestinationDefault v-model="destination" :places="places" :disabled="busy" />
      <div v-for="(line, index) in input.lines" :key="index" class="panel stack">
        <h3>{{ display?.items[line.itemId]?.name ?? '物品' }}</h3>
        <dl class="details">
          <dt>来源库位</dt><dd>{{ placeName(display?.places[line.from]) }}</dd>
          <dt>数量</dt><dd>{{ line.qty }} {{ unitName(line.entryUnit) }} · {{ conditions[line.condition] }}</dd>
          <template v-for="(allocation, number) in line.allocations" :key="number">
            <template v-if="allocation.lotId || allocation.unitId">
              <dt>{{ allocation.lotId ? '批次' : '单件' }}</dt>
              <dd>{{ (allocation.lotId ? display?.lots[allocation.lotId] : display?.units[allocation.unitId!]) ?? '—' }} · {{ allocation.qty }}</dd>
            </template>
          </template>
        </dl>
        <div class="field">
          <label :for="`transfer-to-${index}`">目标库位</label>
          <select :id="`transfer-to-${index}`" v-model="overrides[index]" class="touch">
            <option value="">{{ destination ? '使用默认库位' : `保留 ${placeName(display?.places[line.to])}` }}</option>
            <option v-if="!places.some(place => place.id === line.to)" :value="line.to">{{ placeName(display?.places[line.to]) }}</option>
            <option v-for="place in places" :key="place.id" :value="place.id">{{ place.label }} · {{ place.codePath ?? place.code }}</option>
          </select>
        </div>
      </div>
      <OperationAttribution v-model="attribution" operation="transfer" :place-ids="attributionPlaces" :editor="editor" :disabled="busy" />
      <UButton class="touch w-fit" type="submit" :disabled="busy || !dirty || blocking > 0">保存草稿</UButton>
    </fieldset>
  </form>
</template>
