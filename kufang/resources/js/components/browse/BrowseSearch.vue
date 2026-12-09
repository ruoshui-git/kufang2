<script setup lang="ts">
defineProps<{ label: string; placeholder?: string; filterOnly?: boolean }>()
const search = defineModel<string>({ required: true })
const emit = defineEmits<{ submit: []; clear: [] }>()
</script>

<template>
  <UInput v-model="search" :aria-label="label" :type="filterOnly ? 'text' : 'search'"
    :placeholder="placeholder ?? label" :readonly="filterOnly" variant="none" class="browse-search"
    :ui="{ base: 'browse-search-input', leading: 'browse-search-leading', trailing: 'browse-search-trailing' }"
    @keydown.enter.prevent="emit('submit')">
    <template v-if="$slots.chips" #leading><div class="browse-chips" aria-label="生效筛选条件"><slot name="chips" /></div></template>
    <template #trailing>
      <UButton v-if="search && !filterOnly" type="button" color="neutral" variant="ghost" icon="i-lucide-x"
        aria-label="清除搜索" @click="emit('clear')" />
      <slot name="actions" />
    </template>
  </UInput>
</template>

<style scoped>
.browse-search {
  display: flex; align-items: center; min-width: 0; min-height: 3.05rem; gap: .2rem; padding-inline: .35rem;
  border: 1px solid var(--control-boundary); border-radius: var(--radius-control); background: var(--surface);
}
.browse-search:focus-within { outline: 2px solid var(--focus); outline-offset: 1px; }
.browse-search :deep(.browse-search-input) { flex: 1; width: auto; min-width: 5rem; min-height: var(--touch-size); padding-inline: .45rem; border: 0; outline: 0; }
.browse-search :deep(.browse-search-leading), .browse-search :deep(.browse-search-trailing) {
  position: static; padding: 0; pointer-events: auto;
}
.browse-search :deep(.browse-search-leading) { order: -1; min-width: 0; max-width: 60%; }
.browse-search :deep(.browse-search-trailing) { flex-shrink: 0; }
.browse-chips { display: flex; gap: .25rem; align-items: center; overflow: auto; scrollbar-width: thin; }
.browse-chips :deep(.browse-chip) { flex-shrink: 0; min-height: 1.85rem; border-radius: var(--radius-pill); background: var(--brand-tint); color: var(--ink); }
@media (max-width: 599px), (pointer: coarse) {
  .browse-search { grid-column: 1 / -1; display: grid; grid-template-columns: minmax(0, 1fr) auto; padding: .2rem .35rem; }
  .browse-search :deep(.browse-search-input) { font-size: max(16px, var(--text-body)); padding-inline: .45rem; width: 100%; }
  .browse-search :deep(.browse-search-leading) { grid-column: 1 / -1; grid-row: 2; max-width: 100%; }
  .browse-search :deep(.browse-search-trailing) { grid-row: 1; grid-column: 2; }
  .browse-search :deep(button) { min-height: var(--touch-size); }
}
</style>
