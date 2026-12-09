<script setup lang="ts" generic="T extends string">
defineOptions({ inheritAttrs: false })
defineProps<{
  id?: string; label: string; items: { value: T; label: string; disabled?: boolean }[]
  disabled?: boolean; required?: boolean; error?: string; description?: string; placeholder?: string
}>()
const value = defineModel<T>({ required: true })
</script>

<template>
  <UFormField :label="label" :error="error" :required="required" :description="description">
    <USelectMenu :id="id" v-model="value" :items="items" value-key="value" :disabled="disabled" :required="required"
      :placeholder="placeholder" v-bind="$attrs" class="touch w-full"
      :ui="{ content: 'z-[calc(var(--layer-overlay)+1)]', base: 'text-base' }" />
  </UFormField>
</template>
