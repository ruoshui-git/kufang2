<script setup lang="ts">
import { computed, ref } from 'vue'
import type { ReportQuery } from '../../reportBrowse'
import {
  calendarQuarterKey, parseCalendarQuarter, periodLabels, quarterForMonth, resolvePeriod,
  type NamedPeriodPreset, type PeriodPreset,
} from '../../reportPeriods'

const props = defineProps<{ today: string; dashboard?: boolean }>()
const query = defineModel<ReportQuery>({ required: true })
const preset = defineModel<PeriodPreset | null>('preset', { required: true })
const currentYear = computed(() => Number(props.today.slice(0, 4)))
const currentQuarter = computed(() => quarterForMonth(Number(props.today.slice(5, 7))))
const rememberedQuarter = parseCalendarQuarter(preset.value)
const calendar = ref(Boolean(rememberedQuarter))
const year = ref(rememberedQuarter?.year ?? currentYear.value)
const quarter = ref(rememberedQuarter?.quarter ?? currentQuarter.value)
const quarterOptions = computed(() => [1, 2, 3, 4].map(value => ({
  value, label: `第 ${value} 季度`, disabled: year.value === currentYear.value && value > currentQuarter.value,
})))

const label = computed(() => {
  const chosen = parseCalendarQuarter(preset.value)
  return chosen ? `${chosen.year} 年第 ${chosen.quarter} 季度` : periodLabels[preset.value as NamedPeriodPreset] ?? periodLabels.manual
})

function select(key: PeriodPreset) {
  preset.value = key
  if (key !== 'manual') query.value = { ...query.value, ...resolvePeriod(key, props.today) }
}

function pickNamed(key: NamedPeriodPreset) {
  calendar.value = false
  select(key)
}

function pickCalendar() {
  calendar.value = true
  applyCalendar()
}

function applyCalendar() {
  if (!Number.isInteger(year.value) || year.value < 1 || year.value > currentYear.value) return
  if (year.value === currentYear.value) quarter.value = Math.min(quarter.value, currentQuarter.value)
  select(calendarQuarterKey(year.value, quarter.value))
}

function changeYear(value: string | number | undefined) {
  year.value = Number(value)
  applyCalendar()
}

function changeQuarter(value: number) {
  quarter.value = value
  applyCalendar()
}

const menu = computed(() => [
  ...(Object.keys(periodLabels) as NamedPeriodPreset[])
    .filter(key => key !== 'manual' && (key !== 'current-month' || props.dashboard))
    .map(key => ({ label: periodLabels[key], onSelect: () => pickNamed(key) })),
  { label: '指定年份和季度', onSelect: pickCalendar },
  { label: periodLabels.manual, onSelect: () => pickNamed('manual') },
])

function editBound(key: 'from' | 'through', value: string | number | undefined) {
  pickNamed('manual')
  query.value = { ...query.value, [key]: value || null }
}
</script>

<template>
  <div class="grid gap-2">
    <UDropdownMenu :items="menu" :portal="false" :modal="false" :content="{ align: 'start' }"
      :ui="{ content: 'z-[var(--layer-menu)]', item: 'min-h-[var(--touch-size)]' }">
      <UButton class="touch w-fit" type="button" color="neutral" variant="outline" trailing-icon="i-lucide-chevron-down">
        日期预设 · {{ label }}
      </UButton>
    </UDropdownMenu>
    <div v-if="calendar" class="grid grid-cols-2 gap-2">
      <UFormField label="年份">
        <UInput type="number" min="1" :max="currentYear" required :model-value="String(year || '')"
          class="touch w-full" @update:model-value="changeYear" />
      </UFormField>
      <UFormField label="季度">
        <USelectMenu :model-value="quarter" :items="quarterOptions" value-key="value" :search-input="false" :portal="false"
          class="touch w-full" :ui="{ content: 'z-[var(--layer-menu)]', item: 'min-h-[var(--touch-size)]' }"
          @update:model-value="changeQuarter" />
      </UFormField>
    </div>
    <div class="grid gap-2" :class="{ 'grid-cols-2': !dashboard }">
      <UFormField :label="dashboard ? '流动起始日期' : '起始日期'">
        <UInput type="date" :model-value="String(query.from ?? '')" :required="dashboard" class="touch w-full"
          @update:model-value="editBound('from', $event)" />
      </UFormField>
      <UFormField :label="dashboard ? '流动结束日期' : '结束日期'">
        <UInput type="date" :model-value="String(query.through ?? '')" :required="dashboard" class="touch w-full"
          @update:model-value="editBound('through', $event)" />
      </UFormField>
    </div>
  </div>
</template>
