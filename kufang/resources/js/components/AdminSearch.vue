<script setup lang="ts">
import BrowseSearch from './browse/BrowseSearch.vue'

defineProps<{
  label: string
  submitLabel?: string
  chips?: { key: string; label: string; text: string }[]
}>()
const search = defineModel<string>({ required: true })
const emit = defineEmits<{ submit: []; apply: []; openFilters: []; remove: [key: string] }>()

function clear() {
  search.value = ''
  emit('submit')
}
</script>

<template>
  <BrowseSearch v-model="search" :label="label" @submit="emit('submit')" @clear="clear">
    <template v-if="chips?.length" #chips>
      <UBadge v-for="chip in chips" :key="chip.key" class="browse-chip" color="primary" variant="soft">
        {{ chip.text }}
        <UButton type="button" color="neutral" variant="ghost" size="xs" icon="i-lucide-x"
          :aria-label="`移除${chip.label}`" @click="emit('remove', chip.key)" />
      </UBadge>
    </template>
    <template #actions>
      <UButton class="touch" type="button" color="neutral" variant="ghost" icon="i-lucide-search"
        :aria-label="submitLabel ?? '搜索'" :title="submitLabel ?? '搜索'" @click="emit('submit')" />
      <UPopover v-if="$slots.filters" :content="{ align: 'end' }" :ui="{ content: 'z-[var(--layer-menu)]' }"
        @update:open="open => open && emit('openFilters')">
        <UButton class="touch" type="button" variant="ghost" color="neutral" icon="i-lucide-list-filter"
          aria-label="筛选条件" title="筛选条件" />
        <template #content>
          <form class="grid w-[min(20rem,calc(100vw-2rem))] gap-3 p-4" aria-label="筛选条件" @submit.prevent="emit('apply')">
            <slot name="filters" />
            <UButton type="submit" class="touch w-fit">应用筛选</UButton>
          </form>
        </template>
      </UPopover>
    </template>
  </BrowseSearch>
</template>
