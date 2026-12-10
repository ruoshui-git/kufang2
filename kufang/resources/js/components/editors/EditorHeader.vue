<script setup lang="ts">
defineProps<{ title: string; description?: string; icon: string; back: string }>()
</script>

<template>
  <header class="editor-header">
    <UButton :to="back" external icon="i-lucide-chevron-left" color="neutral" variant="ghost" class="touch self-start" aria-label="返回">
      <span class="hidden sm:inline">返回</span>
    </UButton>
    <div>
      <h1><UIcon :name="icon" aria-hidden="true" /> {{ title }}</h1>
      <p v-if="description" class="muted">{{ description }}</p>
    </div>
  </header>
</template>

<style scoped>
.editor-header { display: flex; align-items: start; gap: .75rem; margin-block: .75rem 1rem; }
.editor-header h1 { display: flex; align-items: center; gap: .5rem; margin: 0; }
.editor-header h1 span { font-size: var(--text-section); color: var(--secondary); }
.editor-header p { margin-block: .25rem 0; }
</style>
