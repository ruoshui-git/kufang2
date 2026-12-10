<script setup lang="ts">
import { useWindowSize } from '@vueuse/core'

defineProps<{ count: number }>()
const { height: layoutHeight } = useWindowSize({ type: 'inner', includeScrollbar: false })
const { height: visibleHeight } = useWindowSize({ type: 'visual' })
</script>

<template>
  <div class="editor-actions" :class="{ 'editor-actions-obstructed': layoutHeight - visibleHeight > 120 }" data-testid="editor-actions">
    <span class="muted tabular-nums" aria-live="polite">{{ count }} 行</span>
    <div class="actions"><slot /></div>
  </div>
</template>

<style scoped>
.editor-actions {
  position: sticky;
  bottom: max(var(--operator-bottom-height), env(safe-area-inset-bottom));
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
  .editor-actions { justify-content: space-between; }
}
@media (pointer: coarse) { .editor-actions-obstructed { position: static; } }
</style>
