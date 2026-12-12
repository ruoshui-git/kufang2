<script setup lang="ts">
import { ref } from 'vue'
import type { CategorySource } from '../../categories'
import CategoryPicker from '../categories/CategoryPicker.vue'

defineProps<{ source: CategorySource }>()
const selected = defineModel<string[]>({ required: true })
const collapsed = ref(false)
</script>

<template>
  <aside class="stock-category-rail" :data-collapsed="collapsed" aria-label="库存分类">
    <UCollapsible :open="!collapsed" @update:open="collapsed = !$event">
      <UButton v-if="!collapsed" class="stock-rail-trigger touch" type="button" color="neutral" variant="ghost"
        trailing-icon="i-lucide-panel-left-close">筛选库存</UButton>
      <UButton v-else type="button" color="neutral" variant="ghost"
        icon="i-lucide-panel-left-open" aria-label="展开库存筛选" />
      <template #content>
        <div class="stock-categories">
          <h2>物品分类</h2>
          <CategoryPicker v-model="selected" :source="source" :chips="false" />
        </div>
      </template>
    </UCollapsible>
  </aside>
</template>

<style scoped>
.stock-category-rail { display: none; }
@media (min-width: 1024px) {
  .stock-category-rail { display: block; min-width: 0; align-self: start; position: sticky; top: calc(var(--operator-header-height) + 5rem); }
}
.stock-rail-trigger { width: 100%; justify-content: space-between; font-weight: 650; }
.stock-categories { display: grid; gap: .55rem; padding: .4rem .3rem; max-height: 62dvh; overflow: auto; }
.stock-categories h2 { font-size: var(--text-label); }
</style>
