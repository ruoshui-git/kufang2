<script setup lang="ts">
import { computed, ref, watchEffect } from 'vue'
import { siteZone } from '../../locale'
import EditorDate from '../editors/EditorDate.vue'
import ReportInstantCutoff from '../reports/ReportInstantCutoff.vue'
import type { StockQuery } from './stockRegistry'

const query = defineModel<StockQuery>({ required: true })
const valid = defineModel<boolean>('valid', { required: true })
const mode = ref(query.value.asOf ? 'instant' : 'day')
const today = new Intl.DateTimeFormat('sv-SE', { timeZone: siteZone }).format(new Date())
const dayValid = ref(true)
const instantValid = ref(true)
const instant = computed({
  get: () => typeof query.value.asOf === 'string' ? query.value.asOf : null,
  set: (value: string | null) => { query.value = { ...query.value, asOf: value, asOfDay: null } },
})
watchEffect(() => { valid.value = mode.value === 'day' ? dayValid.value : instantValid.value })

function day(value?: string) {
  query.value = { ...query.value, asOf: null, asOfDay: value || null }
}
function selectMode(value: string) {
  mode.value = value
  day()
}
</script>

<template>
  <UFormField label="截止方式">
    <USelect :model-value="mode" :items="[{ value: 'day', label: '按日期' }, { value: 'instant', label: '按纽约时间' }]"
      class="w-full" @update:model-value="selectMode" />
  </UFormField>
  <EditorDate v-if="mode === 'day'" v-model:valid="dayValid" label="截止日期（纽约）" hint="留空查看当前库存"
    :model-value="String(query.asOfDay ?? '')" :max="today" @update:model-value="day" />
  <ReportInstantCutoff v-else v-model="instant" v-model:valid="instantValid" :max="today" />
</template>
