<script setup lang="ts">
import { useMediaQuery } from '@vueuse/core'
import { computed, ref } from 'vue'
import { categoryForest, topCategory, uncategorized, type CategorySource } from '../../categories'
import type { Category } from '../../wire'
import CategoryPicker from './CategoryPicker.vue'

const props = defineProps<{
  source: CategorySource; mode: 'assign' | 'parent'; fallback?: Category[]
  exclude?: string; disabled?: boolean
}>()
const model = defineModel<string | null>({ required: true })
const open = ref(false)
const mobile = useMediaQuery('(max-width: 599px)')
const title = computed(() => props.mode === 'parent' ? '选择上级分类' : '选择分类')
const description = computed(() => props.mode === 'parent' ? '选择上级分类，或设为顶级。' : '物品归入所选分类。')
const selected = computed(() => model.value ?? (props.mode === 'parent' ? topCategory : uncategorized))
const rows = computed(() => props.source.status.value === 'ready' ? props.source.rows.value : (props.fallback ?? []))
const label = computed(() => categoryForest(rows.value).path(selected.value))
const archived = computed(() => props.source.rows.value.some(row => row.id === model.value && row.archived))
</script>

<template>
  <USlideover v-model:open="open" :side="mobile ? 'bottom' : 'right'" :title="title" :description="description"
    :ui="{ content: mobile ? 'max-h-[85dvh]' : 'max-w-lg' }">
    <UButton class="touch w-fit max-w-full whitespace-normal text-start wrap-anywhere" type="button" variant="outline" color="neutral"
      :disabled="disabled" :aria-label="`${title} · ${label}${archived ? ' · 已归档' : ''}`" trailing-icon="i-lucide-chevron-down">
      {{ label }}<UBadge v-if="archived" color="neutral" variant="outline">已归档</UBadge>
    </UButton>
    <template #body>
      <CategoryPicker v-if="open" :source="source" :mode="mode" :model-value="[selected]" :exclude="exclude" :disabled="disabled"
        @update:model-value="model = ($event[0] === topCategory || $event[0] === uncategorized) ? null : $event[0] ?? null; open = false" />
    </template>
  </USlideover>
</template>
