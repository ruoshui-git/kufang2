<script setup lang="ts">
import { computed, ref, watchEffect } from 'vue'
import type { DropdownMenuItem } from '@nuxt/ui'
import type { ReportQuery } from '../../reportBrowse'
import {
  namedPeriods, periodForBounds, periodLabel, periodLabels, periodSummary, quarterForMonth, resolvePeriod, withinDateLimit,
  type PeriodChoice,
} from '../../reportPeriods'
import EditorDate from '../editors/EditorDate.vue'

const props = defineProps<{ today: string; dashboard?: boolean; settings?: boolean; reconciliation?: boolean }>()
const emit = defineEmits<{ change: [] }>()
const query = defineModel<ReportQuery>({ required: true })
const choice = defineModel<PeriodChoice | null>('choice', { required: true })
const valid = defineModel<boolean>('valid', { default: true })
const currentYear = computed(() => Number(props.today.slice(0, 4)))
const currentQuarter = computed(() => quarterForMonth(Number(props.today.slice(5, 7))))
const displayed = computed(() => choice.value ?? (props.settings
  ? null : periodForBounds(query.value, props.today)))
const initialQuarter = displayed.value?.kind === 'quarter' ? displayed.value : null
const showQuarter = ref(Boolean(initialQuarter))
const year = ref(initialQuarter?.year ?? currentYear.value)
const quarter = ref(initialQuarter?.quarter ?? currentQuarter.value)
const quarterOptions = computed(() => [1, 2, 3, 4].map(value => ({
  value, label: `第 ${value} 季度`, disabled: year.value === currentYear.value && value > currentQuarter.value,
})))

const from = computed(() => String(query.value.from ?? ''))
const through = computed(() => String(query.value.through ?? ''))
const fromValid = ref(true)
const throughValid = ref(true)
const dateInputs = computed(() => !props.settings || choice.value?.kind === 'fixed')
const fixed = computed(() => choice.value?.kind === 'fixed')
const required = computed(() => fixed.value
  || (props.dashboard && query.value.movementPeriod !== 'all' && Boolean(from.value || through.value)))
const rangeError = computed(() => {
  if (!from.value || !through.value || !fromValid.value || !throughValid.value) return ''
  if (from.value > through.value) return '结束日期不得早于起始日期。'
  if ((fixed.value || props.dashboard) && !withinDateLimit(from.value, through.value)) return '日期范围最多 366 天。'
  return ''
})
const rollingDays = computed(() => choice.value?.kind === 'rolling' ? choice.value.days : null)
const rollingValid = computed(() => rollingDays.value === null || (
  Number.isInteger(rollingDays.value) && rollingDays.value >= 1 && rollingDays.value <= 366
))
const rollingError = computed(() => rollingValid.value ? '' : '请输入 1 至 366 的整数。')
const label = computed(() => displayed.value ? periodLabel(displayed.value) : '使用各页面的默认日期')
const summary = computed(() => periodSummary(query.value, null))

function select(next: PeriodChoice | null) {
  choice.value = next
  if (next?.kind !== 'manual') {
    const usable = next && (next.kind !== 'rolling' || (next.days >= 1 && next.days <= 366 && Number.isInteger(next.days)))
    const bounds = usable ? resolvePeriod(next, props.today) : { from: null, through: null }
    query.value = { ...query.value, ...bounds, ...(props.dashboard
      ? { movementPeriod: next?.kind === 'preset' && next.preset === 'all' ? 'all' : null } : {}) }
  }
  emit('change')
}

function pick(next: PeriodChoice | null) {
  showQuarter.value = false
  select(next)
}

function pickFixed() {
  pick({ kind: 'fixed', from: from.value, through: through.value })
}

function applyQuarter() {
  if (!Number.isInteger(year.value) || year.value < 1 || year.value > currentYear.value) return
  if (year.value === currentYear.value) quarter.value = Math.min(quarter.value, currentQuarter.value)
  select({ kind: 'quarter', year: year.value, quarter: quarter.value })
}

const menu = computed<DropdownMenuItem[][]>(() => [
  namedPeriods.filter(preset => !props.reconciliation || preset !== 'all')
    .map(preset => ({ label: periodLabels[preset], onSelect: () => pick({ kind: 'preset', preset }) })),
  [
    { label: '自定义 · 近 N 天', onSelect: () => pick({ kind: 'rolling', days: 7 }) },
    { label: '自定义 · 固定日期', onSelect: pickFixed },
    ...(props.settings ? [{ label: '使用各页面的默认日期', onSelect: () => pick(null) }] : [
      { label: '指定年份和季度', onSelect: () => { showQuarter.value = true; applyQuarter() } },
      { label: '手动', onSelect: () => pick({ kind: 'manual' }) },
      ...(!props.reconciliation ? [{ label: '清除日期', onSelect: () => pick(null) }] : []),
    ]),
  ],
])

function editBound(key: 'from' | 'through', value: string) {
  if (fixed.value) {
    pick({ kind: 'fixed', from: from.value, through: through.value, [key]: value })
    return
  }
  query.value = { ...query.value, [key]: value || null, ...(props.dashboard ? { movementPeriod: null } : {}) }
  pick({ kind: 'manual' })
}

const isValid = computed(() => Boolean(rollingValid.value && !rangeError.value
  && (!dateInputs.value || (fromValid.value && throughValid.value && (!required.value || (from.value && through.value))))
  && (!showQuarter.value || (Number.isInteger(year.value) && year.value >= 1 && year.value <= currentYear.value))))
watchEffect(() => { valid.value = isValid.value })
</script>

<template>
  <div class="grid min-w-0 gap-2">
    <UDropdownMenu :items="menu" :portal="false" :modal="false" :content="{ align: 'start' }"
      :ui="{ content: 'z-[var(--layer-menu)] max-h-[min(50dvh,20rem)] overflow-y-auto', item: 'min-h-[var(--touch-size)] whitespace-normal' }">
      <UButton class="touch w-fit max-w-full whitespace-normal text-start" type="button" color="neutral" variant="outline"
        trailing-icon="i-lucide-chevron-down">日期预设 · {{ label }}</UButton>
    </UDropdownMenu>
    <div v-if="showQuarter" class="grid grid-cols-2 gap-2">
      <UFormField label="年份">
        <UInput type="number" min="1" :max="currentYear" required :model-value="String(year || '')"
          class="touch w-full" @update:model-value="year = Number($event); applyQuarter()" />
      </UFormField>
      <UFormField label="季度">
        <USelectMenu :model-value="quarter" :items="quarterOptions" value-key="value" :search-input="false" :portal="false"
          class="touch w-full" :ui="{ content: 'z-[var(--layer-menu)]', item: 'min-h-[var(--touch-size)]' }"
          @update:model-value="quarter = $event; applyQuarter()" />
      </UFormField>
    </div>
    <UFormField v-if="choice?.kind === 'rolling'" label="最近天数" hint="随日期移动" :error="rollingError || undefined">
      <UInput type="number" min="1" max="366" step="1" required :model-value="String(rollingDays || '')"
        class="touch w-full max-w-48" @update:model-value="pick({ kind: 'rolling', days: Number($event) })" />
    </UFormField>
    <p v-if="fixed" class="text-sm text-muted">不会随日期移动</p>
    <p v-if="settings && summary && !fixed" aria-live="polite">{{ summary }}</p>
    <div v-if="dateInputs" class="grid min-w-0 gap-2" :class="{ 'sm:grid-cols-2': !dashboard }">
      <EditorDate v-model:valid="fromValid" :label="dashboard ? '流动起始日期' : '起始日期'" :model-value="from"
        :required="required" @update:model-value="editBound('from', $event)" />
      <EditorDate v-model:valid="throughValid" :label="dashboard ? '流动结束日期' : '结束日期'" :model-value="through"
        :required="required" :invalid="rangeError" @update:model-value="editBound('through', $event)" />
    </div>
  </div>
</template>
