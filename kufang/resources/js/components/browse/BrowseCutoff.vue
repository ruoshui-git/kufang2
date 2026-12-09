<script setup lang="ts">
import { computed, ref, watchEffect } from 'vue'
import { siteCivil, siteZone } from '../../locale'
import EditorDate from '../editors/EditorDate.vue'
import type { StockQuery } from './stockRegistry'

const query = defineModel<StockQuery>({ required: true })
const valid = defineModel<boolean>('valid', { required: true })
const mode = ref(query.value.asOf ? 'instant' : 'day')
const civil = ref(typeof query.value.asOf === 'string' ? siteCivil(query.value.asOf) : '')
const today = new Intl.DateTimeFormat('sv-SE', { timeZone: siteZone }).format(new Date())
const dayValid = ref(true)
const offsets = computed(() => {
  const value = civil.value.length === 16 ? `${civil.value}:00` : civil.value
  const wall = Date.parse(`${value}Z`)
  if (!Number.isFinite(wall)) return []
  const matches = new Set<string>()
  for (const day of [-1, 1]) {
    const sample = wall + day * 86_400_000
    const offset = (Date.parse(`${siteCivil(new Date(sample).toISOString())}Z`) - sample) / 60_000
    if (!Number.isInteger(offset)) continue
    const minutes = Math.abs(offset)
    const suffix = `${offset < 0 ? '-' : '+'}${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`
    const candidate = value + suffix
    if (siteCivil(candidate) === value) matches.add(candidate)
  }
  return [...matches].map(value => ({ value, label: `UTC${value.slice(-6)}` }))
})
const selectedOffset = computed(() => offsets.value.find(choice =>
  Date.parse(choice.value) === Math.floor(Date.parse(String(query.value.asOf)) / 1000) * 1000)?.value)
const explanation = computed(() => mode.value === 'instant' && civil.value && !offsets.value.length ? '该纽约时间不存在。' : '')
watchEffect(() => { valid.value = mode.value === 'day' ? dayValid.value : !civil.value || Boolean(query.value.asOf) })

function day(value?: string) {
  query.value = { ...query.value, asOf: null, asOfDay: value || null }
}
function instant(value?: string) {
  query.value = { ...query.value, asOf: value || null, asOfDay: null }
}
function setCivil(value: string | number | undefined) {
  civil.value = String(value ?? '')
  instant(offsets.value.length === 1 ? offsets.value[0]?.value : undefined)
}
function selectMode(value: string) {
  mode.value = value
  if (value === 'instant') setCivil('')
  else day()
}
</script>

<template>
  <UFormField label="截止方式">
    <USelect :model-value="mode" :items="[{ value: 'day', label: '按日期' }, { value: 'instant', label: '按纽约时间' }]"
      class="w-full" @update:model-value="selectMode" />
  </UFormField>
  <EditorDate v-if="mode === 'day'" v-model:valid="dayValid" label="截止日期（纽约）" hint="留空查看当前库存"
    :model-value="String(query.asOfDay ?? '')" :max="today" @update:model-value="day" />
  <template v-else>
    <UFormField label="截止时间（纽约）" hint="留空查看当前库存" :error="explanation">
      <UInput :model-value="civil" type="datetime-local" step="1" class="w-full" @update:model-value="setCivil" />
    </UFormField>
    <UFormField v-if="offsets.length === 2" label="纽约时间偏移">
      <USelect :model-value="selectedOffset" :items="offsets" placeholder="选择重复时段" class="w-full" @update:model-value="instant" />
    </UFormField>
  </template>
</template>
