<script setup lang="ts">
import { computed } from 'vue'
import { categoryForest } from '../../categories'
import type { Category } from '../../wire'

const props = defineProps<{ selected: string[]; rows: Category[]; clear?: boolean }>()
const emit = defineEmits<{ change: [value: string[]] }>()
const forest = computed(() => categoryForest(props.rows))
const choices = computed(() => forest.value.roots(props.selected))
</script>

<template>
  <div v-if="choices.length" class="category-chips" role="group" aria-label="所选分类">
    <UBadge v-for="id in choices" :key="id" color="primary" variant="soft" class="category-chip">
      <span class="break-anywhere">{{ forest.path(id) }}</span>
      <UButton class="touch category-chip-remove" color="neutral" variant="ghost" icon="i-lucide-x"
        type="button" :aria-label="`移除分类 ${forest.path(id)}`" @click="emit('change', choices.filter(value => value !== id))" />
    </UBadge>
    <UButton v-if="clear" class="touch" color="neutral" variant="ghost" type="button" @click="emit('change', [])">清除分类</UButton>
  </div>
</template>

<style scoped>
.category-chips { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem; }
.category-chip { max-width: 100%; white-space: normal; font-size: var(--text-label); color: var(--ink); }
.category-chip-remove { min-width: var(--touch-size); justify-content: center; }
</style>
