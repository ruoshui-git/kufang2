<script setup lang="ts">
import { parseDate, today } from '@internationalized/date'
import { computed, inject, onScopeDispose, ref, useTemplateRef, watch, watchEffect } from 'vue'
import { draftEditorKey, type EditorAsync } from '../../editorAsync'
import { siteZone } from '../../locale'

const props = defineProps<{
  id?: string; label: string; hint?: string; disabled?: boolean; required?: boolean; invalid?: boolean | string
  min?: string; max?: string; editor?: EditorAsync
}>()
const value = defineModel<string>({ required: true })
const valid = defineModel<boolean>('valid', { default: true })
const open = ref(false)
const draftEditor = inject(draftEditorKey, undefined)
let calendarBinding: ReturnType<EditorAsync['bind']>
watch(open, visible => {
  if (visible) calendarBinding = (props.editor ?? draftEditor)?.bind()
  else {
    calendarBinding?.finish()
    calendarBinding = undefined
  }
}, { flush: 'sync' })
onScopeDispose(() => calendarBinding?.finish())

const input = useTemplateRef('input')
const date = computed(() => {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value.value) || value.value.startsWith('0000')) return
  try {
    return parseDate(value.value)
  } catch {
    return undefined
  }
})
const error = computed(() => {
  if (!value.value) return ''
  if (!date.value) return '请输入有效日期（YYYY-MM-DD）。'
  if (props.min && value.value < props.min) return `日期不得早于 ${props.min}。`
  if (props.max && value.value > props.max) return `日期不得晚于 ${props.max}。`
  return ''
})
const calendarDay = computed(() => error.value ? undefined : date.value)
const calendarAnchor = computed(() => calendarDay.value ?? today(siteZone))
watchEffect(() => {
  input.value?.inputRef?.setCustomValidity(error.value)
  valid.value = !error.value
})

function unavailable(day: { toString(): string }) {
  const formatted = day.toString()
  return Boolean((props.min && formatted < props.min) || (props.max && formatted > props.max))
}

function select(date: unknown) {
  if (!date || typeof date !== 'object' || !('calendar' in date)) return
  value.value = date.toString()
  open.value = false
}
</script>

<template>
  <UFormField :label="label" :hint="hint" :required="required" :error="error || invalid || undefined">
    <UInput :id="id" ref="input" v-model="value" :required="required" :disabled="disabled"
      placeholder="YYYY-MM-DD" autocomplete="off" class="w-full" :ui="{ base: 'touch text-base' }">
      <template #trailing>
        <UPopover v-model:open="open" :ui="{ content: 'z-[calc(var(--layer-overlay)+1)]' }">
          <UButton type="button" icon="i-lucide-calendar-days" color="neutral" variant="ghost" class="touch"
            :aria-label="'选择' + label" :disabled="disabled" />
          <template #content>
            <UCalendar locale="zh-CN" year-controls initial-focus prevent-deselect class="p-2"
              :placeholder="calendarAnchor" :model-value="calendarDay" :is-date-unavailable="unavailable"
              :ui="{ headCell: 'h-auto! p-1! text-center! border-0!', cell: 'h-auto! p-0! border-0!' }"
              @update:model-value="select" />
          </template>
        </UPopover>
      </template>
    </UInput>
  </UFormField>
</template>
