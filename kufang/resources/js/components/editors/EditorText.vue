<script setup lang="ts">
defineOptions({ inheritAttrs: false })
defineProps<{ id: string; label: string; invalid?: boolean; required?: boolean; disabled?: boolean }>()
const value = defineModel<string>({ required: true })
</script>

<template>
  <UFormField :label="label" :required="required" :error="invalid || undefined">
    <UInput :id="id" v-model="value" v-bind="$attrs" :required="required" :disabled="disabled" size="lg" class="w-full"
      :ui="{ base: 'touch text-base' }" />
    <slot />
  </UFormField>
</template>
