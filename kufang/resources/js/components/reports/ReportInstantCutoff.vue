<script setup lang="ts">
import { Time } from '@internationalized/date'
import type { InputTimeProps } from '@nuxt/ui'
import { useMutationObserver } from '@vueuse/core'
import { computed, ref, useTemplateRef, watch, watchEffect } from 'vue'
import { siteCivil } from '../../locale'
import EditorDate from '../editors/EditorDate.vue'

const props = defineProps<{ required?: boolean; max?: string }>()
const instant = defineModel<string | null>({ required: true })
const valid = defineModel<boolean>('valid', { required: true })
const day = ref('')
const dayValid = ref(true)
const time = ref<Time>()
const timeControl = useTemplateRef('timeControl')
const timeHasEntry = ref(false)
// UInputTime only emits a model value for a complete time. Reka marks empty segments separately.
useMutationObserver(timeControl, () => {
  timeHasEntry.value = Boolean(timeControl.value?.querySelector('[data-segment][contenteditable="true"]:not([data-placeholder])'))
}, { subtree: true, attributes: true, attributeFilter: ['data-placeholder'] })

const civil = computed(() => day.value && time.value
  ? `${day.value}T${time.value.toString().slice(0, 8)}`
  : '')
const offsets = computed(() => {
  if (!civil.value) return []
  const wall = Date.parse(`${civil.value}Z`)
  if (!Number.isFinite(wall)) return []
  const matches = new Set<string>()
  for (const day of [-1, 1]) {
    const sample = wall + day * 86_400_000
    const offset = (Date.parse(`${siteCivil(new Date(sample).toISOString())}Z`) - sample) / 60_000
    if (!Number.isInteger(offset)) continue
    const minutes = Math.abs(offset)
    const suffix = `${offset < 0 ? '-' : '+'}${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`
    const candidate = civil.value + suffix
    if (siteCivil(candidate) === civil.value) matches.add(candidate)
  }
  return [...matches].map(value => ({ value, label: `UTC${value.slice(-6)}` }))
})
const selected = computed(() => offsets.value.find(({ value }) =>
  Date.parse(value) === Math.floor(Date.parse(instant.value ?? '') / 1000) * 1000)?.value)
const explanation = computed(() => {
  if (!time.value && (timeHasEntry.value || day.value && dayValid.value)) return '请输入完整时间。'
  if (civil.value && dayValid.value && !offsets.value.length) return '该纽约时间不存在。'
  return undefined
})

watch(instant, value => {
  if (!value || !Number.isFinite(Date.parse(value))) return
  const [date, clock] = siteCivil(value).split('T')
  const [hour, minute, second] = (clock ?? '').split(':').map(Number)
  day.value = date ?? ''
  time.value = new Time(hour, minute, second)
}, { immediate: true })
watchEffect(() => {
  valid.value = dayValid.value && (Boolean(selected.value) || !props.required && !day.value && !time.value && !timeHasEntry.value)
})

function apply() {
  instant.value = offsets.value.length === 1 ? offsets.value[0]?.value ?? null : null
}

function updateDay(value: string) {
  day.value = value
  apply()
}

function updateTime(value: InputTimeProps['modelValue']) {
  time.value = value ? new Time(value.hour, value.minute, value.second) : undefined
  apply()
}
</script>

<template>
  <EditorDate :model-value="day" v-model:valid="dayValid" label="截止日期（纽约）" :required="required" :max="max"
    :invalid="time && !day ? '请输入截止日期。' : undefined"
    :hint="required ? undefined : '留空查看当前库存'" @update:model-value="updateDay" />
  <UFormField label="截止时间（纽约）" :error="explanation" :required="required">
    <div ref="timeControl">
      <UInputTime :model-value="time" :range="false" :hour-cycle="24" granularity="second" locale="zh-CN" :required="required"
        aria-label="截止时间（纽约）" class="touch w-full" @update:model-value="updateTime" />
    </div>
  </UFormField>
  <UFormField v-if="offsets.length === 2" label="纽约时间偏移" required>
    <USelect :model-value="selected" :items="offsets" placeholder="选择重复时段" class="touch w-full" @update:model-value="instant = $event" />
  </UFormField>
</template>
