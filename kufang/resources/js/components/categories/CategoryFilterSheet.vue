<script setup lang="ts">
import { useMediaQuery } from '@vueuse/core'
import { ref } from 'vue'
import { categoryForest, type CategorySource } from '../../categories'
import CategoryPicker from './CategoryPicker.vue'

const props = withDefaults(defineProps<{ source: CategorySource; selected: string[]; label?: string; mobileOnly?: boolean }>(), { label: '分类' })
const emit = defineEmits<{ apply: [value: string[]] }>()
const open = ref(false)
const draft = ref<string[]>([])
const mobile = useMediaQuery('(max-width: 599px)')

function edit(value: boolean) {
  if (value) draft.value = [...props.selected]
  open.value = value
}

function apply() {
  emit('apply', categoryForest(props.source.rows.value).roots(draft.value))
  open.value = false
}
</script>

<template>
  <USlideover :open="open" :side="mobile ? 'bottom' : 'right'" title="分类" description="所选分类包含其子分类。应用后更新结果。"
    :ui="{ content: mobile ? 'max-h-[85dvh]' : 'max-w-lg' }" @update:open="edit">
    <UButton class="touch" :class="{ 'lg:hidden': mobileOnly }" icon="i-lucide-list-tree" type="button" color="neutral" variant="outline">{{ label }}</UButton>
    <template #body>
      <CategoryPicker v-if="open" v-model="draft" :source="source" />
    </template>
    <template #footer>
      <UButton type="button" @click="apply">应用</UButton>
      <UButton type="button" color="neutral" variant="ghost" @click="edit(false)">取消</UButton>
    </template>
  </USlideover>
</template>
