<script setup lang="ts">
import { computed, inject, onScopeDispose, ref, useTemplateRef, watch, watchEffect } from 'vue'
import { draftEditorKey, type EditorAsync } from '../../editorAsync'

const props = defineProps<{
  id: string; label: string; disabled?: boolean; required?: boolean; invalid?: boolean; min?: string; editor?: EditorAsync
}>()
const value = defineModel<string>({ required: true })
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
const error = computed(() => {
  if (!value.value) return ''
  const date = new Date(value.value + 'T00:00:00Z')
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value.value) || value.value.startsWith('0000') || !Number.isFinite(date.getTime())
    || date.toISOString().slice(0, 10) !== value.value) return '请输入有效日期（YYYY-MM-DD）。'
  return props.min && value.value < props.min ? `日期不得早于 ${props.min}。` : ''
})
watchEffect(() => input.value?.inputRef?.setCustomValidity(error.value))

function select(date: unknown) {
  if (!date || typeof date !== 'object' || !('calendar' in date)) return
  value.value = date.toString()
  open.value = false
}
</script>

<template>
  <UFormField :label="label" :required="required" :error="error || invalid || undefined">
    <UInput :id="id" ref="input" v-model="value" :required="required" :disabled="disabled"
      placeholder="YYYY-MM-DD" autocomplete="off" class="w-full" :ui="{ base: 'touch text-base' }">
      <template #trailing>
        <UPopover v-model:open="open" :ui="{ content: 'z-[calc(var(--layer-overlay)+1)]' }">
          <UButton type="button" icon="i-lucide-calendar-days" color="neutral" variant="ghost" class="touch"
            :aria-label="'选择' + label" :disabled="disabled" />
          <template #content>
            <UCalendar locale="zh-CN" year-controls class="p-2" :is-date-unavailable="date => !!min && date.toString() < min"
              @update:model-value="select" />
          </template>
        </UPopover>
      </template>
    </UInput>
  </UFormField>
</template>
