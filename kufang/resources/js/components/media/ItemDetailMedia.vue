<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, shallowRef, ref } from 'vue'
import { ApiError, api, handleAccessError } from '../../api'
import type { ItemMediaData } from '../../media'
import MediaPreview from './MediaPreview.vue'

const props = defineProps<{ href: string }>()
const data = shallowRef<ItemMediaData>()
const busy = ref(true)
const failed = ref(false)
const controller = new AbortController()
const unique = (key: 'gallery' | 'files') => [...new Map(data.value?.scopes.flatMap(scope =>
  scope[key].map(file => [file.id, file] as const)) ?? []).values()]
const gallery = computed(() => unique('gallery'))
const files = computed(() => unique('files'))

async function load() {
  busy.value = true
  failed.value = false
  try {
    data.value = await api<ItemMediaData>(props.href, { signal: controller.signal })
  } catch (error) {
    if (controller.signal.aborted) return
    if (error instanceof ApiError && [401, 403, 404].includes(error.status)) {
      data.value = undefined
      handleAccessError(error)
    } else {
      failed.value = true
    }
  } finally {
    busy.value = false
  }
}

onMounted(load)
onBeforeUnmount(() => controller.abort())
</script>

<template>
  <UCard v-if="gallery.length || files.length || busy || failed">
    <template #header><h2>图片与附件</h2></template>
    <USkeleton v-if="busy && !data" class="h-12 w-full" role="status" aria-label="正在加载图片与附件" />
    <UCarousel v-if="gallery.length" :items="gallery" :arrows="gallery.length > 1"
      aria-label="物品图片库" :ui="{ item: 'basis-1/2 md:basis-1/3' }">
      <template #default="{ item }"><MediaPreview :file="item" thumbnail /></template>
    </UCarousel>
    <ul v-if="files.length" class="grid gap-3 mt-3">
      <li v-for="file in files" :key="file.id"><MediaPreview :file="file" /></li>
    </ul>
    <UAlert v-if="failed" color="error" variant="soft" title="无法加载图片与附件" role="alert">
      <template #actions><UButton color="neutral" variant="outline" @click="load">重试</UButton></template>
    </UAlert>
  </UCard>
</template>
