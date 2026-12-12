<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import { ApiError, api, handleAccessError } from '../../api'
import type { ItemMediaData, MediaFile } from '../../media'
import BrowseCover from '../browse/BrowseCover.vue'
import { useItemImageViewer, type Cover } from './itemImageViewer'
import MediaPreview from './MediaPreview.vue'

const props = defineProps<{ href?: string; cover?: Cover | null; itemId: string; placeId: string | null; name: string }>()
const viewer = useItemImageViewer()
const data = shallowRef<ItemMediaData>()
const busy = ref(false)
const failed = ref(false)
const denied = ref(false)
const request = new AbortController()
const failedThumbnails = ref(new Set<string>())
const unique = (key: 'gallery' | 'files') => [...new Map(data.value?.scopes.flatMap(scope =>
  scope[key].map(file => [file.id, { file, placeId: scope.placeId }] as const)) ?? []).values()]
const gallery = computed(() => unique('gallery'))
const files = computed(() => unique('files').map(entry => entry.file))
const cover = computed(() => {
  const current = props.cover
  if (denied.value || (data.value && current && !data.value.scopes.some(scope =>
    scope.cover?.id === current.attachmentId))) return null
  return current
})

function thumbnail(file: MediaFile) {
  return `/api/v1/attachments/${file.id}/thumbnail`
}

function openGallery(image: { file: MediaFile; placeId: string | null }, event: MouseEvent) {
  viewer.open({ itemId: props.itemId, attachmentId: image.file.id, placeId: props.placeId ?? image.placeId }, props.name, event)
}

async function load() {
  if (!props.href || busy.value || denied.value) return
  busy.value = true
  failed.value = false
  try {
    data.value = await api<ItemMediaData>(props.href, { signal: request.signal })
    failedThumbnails.value = new Set()
  } catch (error) {
    if (request.signal.aborted) return
    if (error instanceof ApiError && [401, 403, 404].includes(error.status)) {
      denied.value = true
      data.value = undefined
      viewer.close()
      handleAccessError(error)
    } else {
      failed.value = true
    }
  } finally {
    busy.value = false
  }
}

onMounted(load)
onBeforeUnmount(() => request.abort())
</script>

<template>
  <UCard :ui="{ body: 'grid gap-4 md:grid-cols-[minmax(0,1fr)_minmax(0,2.5fr)]' }" data-detail-item-summary>
    <div class="min-w-0 space-y-2" data-detail-item-gallery>
      <BrowseCover :cover="cover" :name="name" :place-id="placeId" class="item-detail-cover" />
      <UCarousel v-if="gallery.length" :items="gallery" :dots="gallery.length > 4" aria-label="物品图片库"
        :ui="{ item: 'basis-1/4 min-w-[44px]', container: 'gap-1' }">
        <template #default="{ item }">
          <UButton color="neutral" variant="soft" class="touch aspect-square w-full justify-center p-0" :aria-label="`查看图片：${item.file.filename}`" @click="openGallery(item, $event)">
            <img v-if="!failedThumbnails.has(item.file.id)" :src="thumbnail(item.file)" alt="" class="size-full rounded-md object-contain"
              loading="lazy" @error="failedThumbnails.add(item.file.id)">
            <UIcon v-else name="i-lucide-image-off" aria-hidden="true" />
          </UButton>
        </template>
      </UCarousel>
      <USkeleton v-if="busy && !data" class="h-10 w-full" role="status" aria-label="正在加载图片与附件" />
      <UAlert v-if="failed" color="error" variant="soft" title="无法加载图片与附件" role="alert">
        <template #actions><UButton color="neutral" variant="outline" class="touch" @click="load()">重试</UButton></template>
      </UAlert>
    </div>
    <slot />
  </UCard>
  <UCard v-if="files.length" data-detail-item-files>
    <template #header><h2>物品附件</h2></template>
    <ul class="grid gap-3">
      <li v-for="file in files" :key="file.id"><MediaPreview :file="file" /></li>
    </ul>
  </UCard>
</template>

<style scoped>
.item-detail-cover { --browse-cover-size: 100%; }
</style>
