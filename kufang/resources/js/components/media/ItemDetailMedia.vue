<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { ApiError, api, handleAccessError } from '../../api'
import type { ItemMediaData, MediaFile } from '../../media'
import BrowseCover from '../browse/BrowseCover.vue'
import type { Cover } from '../browse/stockRegistry'
import MediaPreview from './MediaPreview.vue'

const props = defineProps<{ href?: string; cover?: Cover | null; name: string }>()
const data = shallowRef<ItemMediaData>()
const busy = ref(false)
const failed = ref(false)
const denied = ref(false)
const request = new AbortController()
const active = ref<string>()
const preview = ref('')
const previewFailed = ref(false)
const previewRevision = ref(0)
const failedThumbnails = ref(new Set<string>())
let trigger: HTMLElement | undefined
const unique = (key: 'gallery' | 'files') => [...new Map(data.value?.scopes.flatMap(scope =>
  scope[key].map(file => [file.id, file] as const)) ?? []).values()]
const gallery = computed(() => unique('gallery'))
const files = computed(() => unique('files'))
const cover = computed(() => {
  const current = props.cover
  if (denied.value || (data.value && current?.url && !data.value.scopes.some(scope =>
    scope.cover && thumbnail(scope.cover) === current.url))) return null
  return current
})
const slides = computed(() => {
  const url = cover.value?.url
  const full = data.value?.scopes.find(scope => scope.cover && thumbnail(scope.cover) === url)?.cover?.previewUrl
  const images = gallery.value.map(file => ({ key: file.id, url: file.previewUrl ?? thumbnail(file), name: file.filename }))
  return url ? [{ key: 'cover', url: full ?? url, name: props.name }, ...images] : images
})
const index = computed(() => slides.value.findIndex(slide => slide.key === active.value))
const image = computed(() => slides.value[index.value])

function thumbnail(file: MediaFile) {
  return `/api/v1/attachments/${file.id}/thumbnail`
}
function open(key: string) {
  if (!active.value && document.activeElement instanceof HTMLElement) trigger = document.activeElement
  active.value = key
}
function move(offset: number) {
  const target = slides.value[index.value + offset]
  if (target) active.value = target.key
}
async function close() {
  active.value = undefined
  const previous = trigger
  trigger = undefined
  await nextTick()
  previous?.focus()
}
async function load(retryPreview = false) {
  if (!props.href || busy.value || denied.value) return
  busy.value = true
  failed.value = false
  try {
    data.value = await api<ItemMediaData>(props.href, { signal: request.signal })
    failedThumbnails.value = new Set()
    if (retryPreview && previewFailed.value) previewRevision.value++
  } catch (error) {
    if (request.signal.aborted) return
    if (error instanceof ApiError && [401, 403, 404].includes(error.status)) {
      denied.value = true
      void close()
      data.value = undefined
      handleAccessError(error)
    } else {
      failed.value = true
    }
  } finally {
    busy.value = false
  }
}

watch([() => image.value?.url, previewRevision], async ([url], _previous, cleanup) => {
  preview.value = ''
  previewFailed.value = false
  if (!url) {
    if (active.value) void close()
    return
  }
  const controller = new AbortController()
  let objectUrl: string | undefined
  cleanup(() => {
    controller.abort()
    if (objectUrl) URL.revokeObjectURL(objectUrl)
  })
  try {
    const response = await fetch(url, { signal: controller.signal, cache: 'no-store', redirect: 'error', credentials: 'same-origin' })
    if (controller.signal.aborted) return
    if (response.status === 401 || response.status === 403) {
      denied.value = true
      data.value = undefined
      void close()
      handleAccessError(new ApiError(response.status, response.status === 403 ? 'FORBIDDEN' : 'NOT_FOUND'))
      return
    }
    if (response.status === 404) void load()
    if (!response.ok) throw new Error('Image unavailable')
    const blob = await response.blob()
    if (!controller.signal.aborted) preview.value = objectUrl = URL.createObjectURL(blob)
  } catch {
    if (!controller.signal.aborted) previewFailed.value = true
  }
})

onMounted(load)
onBeforeUnmount(() => request.abort())
</script>

<template>
  <UCard :ui="{ body: 'grid gap-4 md:grid-cols-[minmax(0,1fr)_minmax(0,2.5fr)]' }" data-detail-item-summary>
    <div class="min-w-0 space-y-2" data-detail-item-gallery>
      <BrowseCover :cover="cover" :name="name" interactive class="item-detail-cover" @open="open('cover')" />
      <UCarousel v-if="gallery.length" :items="gallery" :dots="gallery.length > 4" aria-label="物品图片库"
        :ui="{ item: 'basis-1/4 min-w-[44px]', container: 'gap-1' }">
        <template #default="{ item }">
          <UButton color="neutral" variant="soft" class="touch aspect-square w-full justify-center p-0" :aria-label="`查看图片：${item.filename}`" @click="open(item.id)">
            <img v-if="!failedThumbnails.has(item.id)" :src="thumbnail(item)" alt="" class="size-full rounded-md object-contain"
              loading="lazy" @error="failedThumbnails.add(item.id)">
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
  <UModal :open="!!image" :title="image?.name ?? name" description="物品图片库" @update:open="!$event && close()">
    <template #body>
      <UEmpty v-if="previewFailed" icon="i-lucide-image-off" title="图片不可用" />
      <img v-else-if="preview" :src="preview" :alt="image?.name" class="max-h-[60dvh] w-full object-contain" @error="previewFailed = true">
      <USkeleton v-else class="aspect-square max-h-[60dvh]" role="status" aria-label="正在加载图片" />
    </template>
    <template #footer>
      <div class="flex w-full flex-wrap items-center justify-between gap-2" @keydown.left.prevent="move(-1)" @keydown.right.prevent="move(1)">
        <UButton color="neutral" variant="outline" icon="i-lucide-refresh-cw" class="touch justify-center" :loading="busy" aria-label="刷新图库" @click="load(true)" />
        <div v-if="slides.length > 1" class="flex items-center gap-2">
          <UButton color="neutral" variant="outline" icon="i-lucide-chevron-left" class="touch justify-center" :disabled="index <= 0" aria-label="上一张" @click="move(-1)" />
          <span aria-live="polite">{{ index + 1 }} / {{ slides.length }}</span>
          <UButton color="neutral" variant="outline" icon="i-lucide-chevron-right" class="touch justify-center" :disabled="index >= slides.length - 1" aria-label="下一张" @click="move(1)" />
        </div>
        <span v-if="failed" class="text-error" role="status">刷新失败，可重试</span>
      </div>
    </template>
  </UModal>
</template>

<style scoped>
.item-detail-cover { --browse-cover-size: 100%; }
</style>
