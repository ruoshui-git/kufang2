<script setup lang="ts">
defineOptions({ inheritAttrs: false })
defineProps<{ id: string; label: string; invalid?: boolean }>()
const value = defineModel<string>({ required: true })
</script>

<template>
  <div class="field">
    <label :for="id">{{ label }}</label>
    <UInput :id="id" v-model="value" v-bind="$attrs" size="lg" class="w-full"
      :ui="{ base: 'touch' }" :aria-invalid="invalid || undefined" />
    <slot />
  </div>
</template>
