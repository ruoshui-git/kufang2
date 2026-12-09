<script setup lang="ts">
defineProps<{ title: string; empty: boolean; busy: boolean; failed: boolean; next: string | null }>()
defineEmits<{ load: [] }>()
</script>

<template>
  <USkeleton v-if="busy && empty" class="h-10 w-full" role="status" :aria-label="`正在加载${title}`" />
  <UEmpty v-else-if="empty && !failed" icon="i-lucide-list" :title="`暂无可查看的${title}`" />
  <UAlert v-if="failed" color="error" variant="soft" :title="`无法加载${title}`" role="alert" />
  <UButton v-if="next || failed" color="neutral" variant="outline" class="touch mt-2" :loading="busy" @click="$emit('load')">
    {{ failed ? '重试' : '加载更多' }}
  </UButton>
</template>
