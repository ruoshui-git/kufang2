<script setup lang="ts">
import { computed, ref, useTemplateRef, watch, watchPostEffect } from 'vue'
import { siteCivil } from '../../locale'
import type { ReportQuery } from '../../reportBrowse'

const query = defineModel<ReportQuery>({ required: true })
type Mode = 'live' | 'day' | 'instant'
const mode = ref<Mode>('live')
const civil = ref('')
const offsets = computed(() => {
  const value = civil.value.length === 16 ? `${civil.value}:00` : civil.value
  const parsed = Date.parse(`${value}Z`)
  if (!Number.isFinite(parsed)) return []
  const candidates = new Set<string>()
  for (const days of [-1, 1]) {
    const probe = parsed + days * 86_400_000
    const offset = (Date.parse(`${siteCivil(new Date(probe).toISOString())}Z`) - probe) / 60000
    if (!Number.isInteger(offset)) continue
    const whole = Math.abs(offset)
    const formatted = `${offset < 0 ? '-' : '+'}${String(Math.floor(whole / 60)).padStart(2, '0')}:${String(whole % 60).padStart(2, '0')}`
    const instant = `${value}${formatted}`
    if (siteCivil(instant) === value) candidates.add(instant)
  }
  return [...candidates]
})
const selected = ref('')
const input = useTemplateRef<HTMLInputElement>('civilInput')
watchPostEffect(() => input.value?.setCustomValidity(civil.value && offsets.value.length === 0 ? '该纽约时间不存在。' : ''))
watch(() => [query.value.asOf, query.value.asOfDay], ([instant, day]) => {
  if (typeof instant === 'string' && instant !== '') {
    mode.value = 'instant'
    civil.value = siteCivil(instant)
    selected.value = offsets.value.find(choice => Date.parse(choice) === Math.floor(Date.parse(instant) / 1000) * 1000) ?? ''
  } else if (typeof day === 'string') {
    mode.value = 'day'
  }
}, { immediate: true })
function changeMode(value: Mode) {
  mode.value = value
  query.value = { ...query.value, asOf: null, asOfDay: null }
  if (value === 'instant') applyCivil()
}
function applyCivil() {
  selected.value = offsets.value.length === 1 ? offsets.value[0] ?? '' : ''
  applyOffset()
}
function applyOffset() {
  query.value = { ...query.value, asOf: selected.value || null, asOfDay: null }
}
</script>

<template>
  <label class="field">
    <span>查询时间</span>
    <select :value="mode" class="touch" @change="changeMode(($event.target as HTMLSelectElement).value as Mode)">
      <option value="live">当前</option>
      <option value="day">按日期</option>
      <option value="instant">按纽约时间</option>
    </select>
  </label>
  <label v-if="mode === 'day'" class="field">
    <span>截止日期</span>
    <input type="date" required class="touch" :value="query.asOfDay ?? ''"
      @input="query = { ...query, asOfDay: ($event.target as HTMLInputElement).value || null }">
  </label>
  <label v-if="mode === 'instant'" class="field">
    <span>截止时间（纽约）</span>
    <input ref="civilInput" :value="civil" type="datetime-local" step="1" required class="touch"
      @input="civil = ($event.target as HTMLInputElement).value; applyCivil()">
  </label>
  <label v-if="mode === 'instant' && offsets.length === 2" class="field">
    <span>纽约时间偏移</span>
    <select :value="selected" required class="touch"
      @change="selected = ($event.target as HTMLSelectElement).value; applyOffset()">
      <option value="">选择重复时段</option>
      <option v-for="choice in offsets" :key="choice" :value="choice">UTC{{ choice.slice(-6) }}</option>
    </select>
  </label>
  <p v-if="mode === 'instant' && civil && offsets.length === 0" role="alert" class="error">该纽约时间不存在。</p>
</template>
