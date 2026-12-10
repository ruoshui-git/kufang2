<script setup lang="ts">
import BrowseTotals from './BrowseTotals.vue'
import type { PrefixGroup } from './stockRegistry'

defineProps<{ group: PrefixGroup; collapsed: boolean; focusId?: string; tab?: number; unitLabels?: Record<string, string> }>()
const emit = defineEmits<{ toggle: []; focus: [] }>()
</script>

<template>
  <div class="browse-group-band" :data-level="group.parentKey ? 2 : 1">
    <UButton type="button" variant="ghost" color="neutral" :tabindex="tab"
      :data-browse-focus="focusId" :aria-expanded="!collapsed" :aria-label="group.label"
      :icon="collapsed ? 'i-lucide-chevron-right' : 'i-lucide-chevron-down'" @focus="emit('focus')" @click="emit('toggle')">
      <span class="group-name" :title="group.label">{{ group.label }}</span>
    </UButton>
    <span class="group-count">{{ group.childCount }} {{ group.parentKey ? '行' : '项' }}</span>
    <BrowseTotals :totals="group.totals" :unit-labels="unitLabels" group />
  </div>
</template>

<style scoped>
.browse-group-band {
  display: flex; align-items: center; gap: .5rem; block-size: var(--group-row-height); min-width: 0;
  background: var(--brand-tint); border-block-end: 1px solid var(--separator); color: var(--ink);
  overflow: clip;
}
.browse-group-band[data-level='2'] { padding-inline-start: 10px; background: var(--surface); }
.browse-group-band :deep(button) { min-height: 100%; }
.group-name { display: block; max-width: min(25vw, 18rem); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.group-count { white-space: nowrap; font-size: var(--text-small); color: var(--secondary); }
</style>
