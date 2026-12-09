<script setup lang="ts">
defineProps<{ count: number }>()
</script>

<template>
  <div class="editor-actions" data-testid="editor-actions">
    <span class="muted tabular-nums" aria-live="polite">{{ count }} 行</span>
    <div class="actions"><slot /></div>
  </div>
</template>

<style scoped>
.editor-actions {
  position: sticky;
  bottom: calc(var(--operator-bottom-height) + env(safe-area-inset-bottom));
  z-index: var(--layer-chrome);
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: .5rem;
  padding: .5rem .75rem;
  border: 1px solid var(--separator);
  border-radius: var(--radius-control);
  background: var(--surface);
  box-shadow: 0 -2px 12px rgb(0 0 0 / 6%);
}
@media (max-width: 599px) {
  .editor-actions { justify-content: space-between; bottom: var(--operator-bottom-height); }
}
</style>
