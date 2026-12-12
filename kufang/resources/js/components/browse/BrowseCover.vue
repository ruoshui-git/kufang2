<script setup lang="ts">
import { useIntersectionObserver } from '@vueuse/core'
import { computed, ref, watch } from 'vue'
import { useItemImageViewer, type Cover } from '../media/itemImageViewer'

const props = defineProps<{ cover?: Cover | null; name: string; placeId?: string | null }>()
const viewer = useItemImageViewer()
const failed = ref(false)
const root = ref<HTMLElement>()
const nearViewport = ref(false)
const { isSupported, stop } = useIntersectionObserver(root, entries => {
  if (entries.some(entry => entry.isIntersecting)) {
    nearViewport.value = true
    stop()
  }
}, { rootMargin: '300px 0px' })
const url = computed(() => {
  const path = props.cover?.url
  return props.cover?.state === 'ready' && path === `/api/v1/attachments/${props.cover.attachmentId}/thumbnail` ? path : ''
})
watch(() => props.cover, () => { failed.value = false })
const ready = computed(() => Boolean(url.value && !failed.value))
const load = computed(() => ready.value && (nearViewport.value || !isSupported.value))
const label = computed(() => {
  if (failed.value || props.cover?.state === 'failed') return '封面不可用'
  if (props.cover?.state === 'pending') return '封面处理中'
  return '无封面'
})

function open(event: MouseEvent) {
  if (!props.cover) return
  event.stopPropagation()
  viewer.open({ ...props.cover, placeId: props.cover.placeId ?? props.placeId ?? null }, props.name, event)
}
</script>

<template>
  <div ref="root" class="browse-cover" :data-m7-thumbnail="load ? url : undefined">
    <component :is="cover ? 'button' : 'div'" class="cover-button" :type="cover ? 'button' : undefined"
      :aria-label="cover ? `查看封面：${name}` : label" :aria-description="cover && !ready ? label : undefined" :role="cover ? undefined : 'img'" @click="open">
      <img v-if="load" :src="url" alt="" loading="lazy" decoding="async" @error="failed = true">
      <USkeleton v-else-if="ready" class="size-full" aria-hidden="true" />
      <span v-else class="cover-placeholder" :title="label">
        <UIcon :name="cover?.state === 'pending' ? 'i-lucide-clock-3' : 'i-lucide-image-off'" aria-hidden="true" />
      </span>
    </component>
  </div>
</template>

<style scoped>
.browse-cover { inline-size: var(--browse-cover-size, var(--cell-thumbnail)); aspect-ratio: 1; overflow: hidden; border-radius: var(--radius-inner); background: var(--canvas); }
.cover-button { display: block; padding: 0; border: 0; min-height: 0; width: 100%; height: 100%; border-radius: inherit; }
.cover-button:focus-visible { outline-offset: -2px; }
.browse-cover img { display: block; width: 100%; height: 100%; object-fit: contain; }
.cover-placeholder { display: grid; width: 100%; height: 100%; place-items: center; color: var(--secondary); }
@media (max-width: 599px), (pointer: coarse) {
  .browse-cover { inline-size: max(var(--touch-size), var(--browse-cover-size, var(--cell-thumbnail))); }
}
</style>
