<script setup lang="ts">
import { computed, ref, watch, watchEffect } from 'vue'
import type { ReportQuery } from '../../reportBrowse'
import EditorDate from '../editors/EditorDate.vue'
import ReportInstantCutoff from './ReportInstantCutoff.vue'

const query = defineModel<ReportQuery>({ required: true })
const valid = defineModel<boolean>('valid', { required: true })
type Mode = 'live' | 'day' | 'instant'
const modes: { value: Mode; label: string }[] = [
  { value: 'live', label: '当前' }, { value: 'day', label: '按日期' }, { value: 'instant', label: '按纽约时间' },
]
const mode = ref<Mode>('live')
const dayValid = ref(true)
const instantValid = ref(true)
const instant = computed({
  get: () => typeof query.value.asOf === 'string' ? query.value.asOf : null,
  set: (value: string | null) => { query.value = { ...query.value, asOf: value, asOfDay: null } },
})
watch(() => [query.value.asOf, query.value.asOfDay], ([instant, day]) => {
  if (typeof instant === 'string' && instant !== '') mode.value = 'instant'
  else if (typeof day === 'string') mode.value = 'day'
}, { immediate: true })
watchEffect(() => {
  valid.value = mode.value === 'live' || (mode.value === 'day' ? dayValid.value && !!query.value.asOfDay : instantValid.value)
})
function changeMode(value: Mode) {
  mode.value = value
  query.value = { ...query.value, asOf: null, asOfDay: null }
}
</script>

<template>
  <UFormField label="查询时间">
    <USelect :model-value="mode" :items="modes" class="touch w-full" @update:model-value="changeMode" />
  </UFormField>
  <EditorDate v-if="mode === 'day'" label="截止日期" required :model-value="String(query.asOfDay ?? '')" v-model:valid="dayValid"
    @update:model-value="query = { ...query, asOfDay: $event || null }" />
  <ReportInstantCutoff v-if="mode === 'instant'" v-model="instant" v-model:valid="instantValid" required />
</template>
