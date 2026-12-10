<script setup lang="ts" generic="T extends string">
import { computed, inject, onScopeDispose } from 'vue'
import { draftEditorKey, type EditorAsync } from '../../editorAsync'

defineOptions({ inheritAttrs: false })
const props = defineProps<{
  id?: string; label: string; items: { value: T; label: string; disabled?: boolean }[]
  disabled?: boolean; required?: boolean; error?: string; description?: string; placeholder?: string
  editor?: EditorAsync
}>()
const value = defineModel<T>({ required: true })
const options = computed<{ value: string; label: string; disabled?: boolean }[]>(() => props.items)
// Reka reserves the empty string, which native editors use for explicit defaults.
const selected = computed(() => options.value.find(option => option.value === value.value))
const draftEditor = inject(draftEditorKey, undefined)
let menuBinding: ReturnType<EditorAsync['bind']>

function updateOpen(open: boolean) {
  if (open) menuBinding ??= (props.editor ?? draftEditor)?.bind()
  else {
    menuBinding?.finish()
    menuBinding = undefined
  }
}
onScopeDispose(() => menuBinding?.finish())

function select(next: { value: string } | undefined) {
  const item = props.items.find(option => option.value === next?.value)
  if (item) value.value = item.value
}
</script>

<template>
  <UFormField :label="label" :error="error" :required="required" :description="description" class="min-w-0">
    <USelectMenu :id="id" :model-value="selected" :items="options" @update:model-value="select" @update:open="updateOpen"
      by="value" :disabled="disabled" :required="required"
      :placeholder="placeholder" v-bind="$attrs" class="touch w-full min-w-0"
      :ui="{ content: 'z-[calc(var(--layer-overlay)+1)]', base: 'text-base' }" />
  </UFormField>
</template>
