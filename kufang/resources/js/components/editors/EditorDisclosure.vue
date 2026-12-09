<script setup lang="ts">
defineProps<{ label: string; description?: string }>()
</script>

<template>
  <UCollapsible class="editor-disclosure" :unmount-on-hide="false"
    :ui="{ content: 'data-[state=open]:animate-none data-[state=closed]:animate-none' }">
    <UButton type="button" color="neutral" variant="ghost" trailing-icon="i-lucide-chevron-down"
      class="touch w-full justify-start" :ui="{ trailingIcon: 'ms-auto group-data-[state=open]:rotate-180' }">
      <span>{{ label }}</span>
      <span v-if="description" class="muted text-xs text-start">{{ description }}</span>
    </UButton>
    <template #content><div class="stack pt-3 pb-2"><slot /></div></template>
  </UCollapsible>
</template>

<style scoped>
.editor-disclosure { border-block-start: 1px solid var(--separator); }
</style>
