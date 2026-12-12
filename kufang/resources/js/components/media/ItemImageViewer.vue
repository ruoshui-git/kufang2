<script setup lang="ts">
import { router } from '@inertiajs/vue3'
import { computed, onBeforeUnmount, provide, ref, shallowRef } from 'vue'
import { api, ApiError } from '../../api'
import { requireLogin } from '../../privacy'
import { itemImageViewerKey, type ItemImageTarget } from './itemImageViewer'

type Slide = Omit<ItemImageTarget, 'itemId'> & { role: 'cover' | 'gallery'; previewUrl: string; thumbnailUrl: string }
type ViewerTarget = ItemImageTarget & { name: string }
type Phase = 'listing' | 'loading' | 'ready' | 'empty' | 'pending' | 'unavailable' | 'list-error'

const target = shallowRef<ViewerTarget>()
const slides = shallowRef<Slide[]>([])
const index = ref(0)
const src = ref('')
const phase = ref<Phase>('listing')
const ordinal = computed(() => slides.value.length ? `${index.value + 1} / ${slides.value.length}` : '')
let request: AbortController | undefined
let trigger: HTMLElement | undefined
let fallback: HTMLElement | null = null
let swipe: { x: number; y: number; id: number } | undefined

function clearPreview() {
  if (src.value) URL.revokeObjectURL(src.value)
  src.value = ''
}

function cancelRequest() {
  request?.abort()
  request = undefined
  clearPreview()
}

function close() {
  cancelRequest()
  target.value = undefined
  slides.value = []
  swipe = undefined
}

function restoreFocus(event: Event) {
  event.preventDefault()
  if (target.value) return
  const focus = [trigger, fallback, document.getElementById('main')].find(element => element?.getClientRects().length && !element.closest('[inert]'))
  trigger = undefined
  fallback = null
  focus?.focus({ preventScroll: true })
}

function open(selection: ItemImageTarget, name: string, event: MouseEvent) {
  if (target.value) return
  trigger = event.currentTarget instanceof HTMLElement ? event.currentTarget : undefined
  fallback = trigger?.closest('[data-item-picker]')?.querySelector('input')
    ?? trigger?.closest('[data-browse-focus]') ?? trigger?.closest('tr')?.querySelector('[data-browse-focus]') ?? null
  target.value = { ...selection, name }
  void loadList(selection.attachmentId)
}

async function loadList(attachmentId: string, afterDenial = false) {
  const current = target.value
  if (!current) return
  cancelRequest()
  const controller = new AbortController()
  request = controller
  slides.value = []
  index.value = 0
  phase.value = 'listing'
  const query = current.placeId ? `?placeId=${encodeURIComponent(current.placeId)}` : ''
  try {
    const data = await api<{ itemId: string; images: Slide[] }>(
      `/operator/items/${encodeURIComponent(current.itemId)}/images${query}`, { signal: controller.signal },
    )
    if (controller.signal.aborted) return
    if (data.itemId !== current.itemId) throw new Error('Unexpected item image list')
    const images = data.images
    slides.value = images
    index.value = Math.max(images.findIndex(slide => slide.attachmentId === attachmentId), 0)
    if (afterDenial) {
      phase.value = images.length ? 'unavailable' : 'empty'
    } else if (images.length) {
      void loadPreview()
    } else {
      phase.value = 'empty'
    }
  } catch (error) {
    if (controller.signal.aborted) return
    if (error instanceof ApiError && error.status === 401) {
      close()
      requireLogin()
      return
    }
    phase.value = 'list-error'
  }
}

async function loadPreview() {
  const slide = slides.value[index.value]
  if (!target.value || !slide) return
  cancelRequest()
  phase.value = 'loading'
  const controller = new AbortController()
  request = controller
  try {
    const path = `/api/v1/attachments/${slide.attachmentId}/preview`
    if (slide.previewUrl !== path) throw new Error('Unexpected preview URL')
    const response = await fetch(path, {
      credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
    })
    if (controller.signal.aborted) return
    if (response.status === 401) {
      close()
      requireLogin()
      return
    }
    if (response.status === 403 || response.status === 404) {
      // A missing derivative and a revoked association intentionally share a status.
      // Refresh the list once to discard stale slide identities, then wait for a user action.
      void loadList(slide.attachmentId, true)
      return
    }
    if (!response.ok) {
      const payload = await response.json().catch(() => null)
      if (controller.signal.aborted) return
      phase.value = response.status === 409 && payload?.error?.code === 'FILE_PENDING' ? 'pending' : 'unavailable'
      return
    }
    if (!/^image\/(jpeg|png|webp)$/i.test(response.headers.get('Content-Type') ?? '')) throw new Error('Unexpected preview type')
    const image = await response.blob()
    if (!controller.signal.aborted) {
      src.value = URL.createObjectURL(image)
      phase.value = 'ready'
    }
  } catch {
    if (!controller.signal.aborted) phase.value = 'unavailable'
  }
}

function retry() {
  if (target.value) void loadList(slides.value[index.value]?.attachmentId ?? target.value.attachmentId)
}

function move(delta: number) {
  const next = index.value + delta
  if (next < 0 || next >= slides.value.length) return
  index.value = next
  void loadPreview()
}

function keydown(event: KeyboardEvent) {
  if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return
  event.preventDefault()
  move(event.key === 'ArrowLeft' ? -1 : 1)
}

function startSwipe(event: PointerEvent) {
  if (event.pointerType !== 'touch') return
  swipe = undefined
  if (!event.isPrimary || !(event.currentTarget instanceof HTMLElement)) return
  if (event.target instanceof Element && event.target.closest('button, a')) return
  swipe = { x: event.clientX, y: event.clientY, id: event.pointerId }
  event.currentTarget.setPointerCapture(event.pointerId)
}

function endSwipe(event: PointerEvent) {
  const start = swipe
  if (start?.id !== event.pointerId) return
  swipe = undefined
  const horizontal = event.clientX - start.x
  const vertical = event.clientY - start.y
  if (Math.abs(horizontal) >= 40 && Math.abs(horizontal) > Math.abs(vertical) * 1.5) move(horizontal < 0 ? 1 : -1)
}

const dialogContent = { onCloseAutoFocus: restoreFocus, onKeydown: keydown }

provide(itemImageViewerKey, { open, close })
const stopNavigation = router.on('beforeUpdate', close)
window.addEventListener('pagehide', close)
onBeforeUnmount(() => {
  stopNavigation()
  window.removeEventListener('pagehide', close)
  close()
})
</script>

<template>
  <slot />
  <UModal :open="!!target" :title="target?.name ?? '物品图片'" description="物品图片"
    :close="{ class: 'touch justify-center' }"
    :content="dialogContent" :ui="{ content: 'max-w-4xl', description: 'sr-only', body: 'p-3 sm:p-5' }"
    @update:open="!$event && close()">
    <template #body>
      <div class="item-image-stage" data-item-image-stage @pointerdown="startSwipe" @pointerup="endSwipe"
        @pointercancel="swipe = undefined">
        <img v-if="src" :src="src" :alt="target?.name && target.name !== '物品图片' ? `${target.name}的图片` : '物品图片'" draggable="false"
          @error="clearPreview(); phase = 'unavailable'">
        <USkeleton v-else-if="phase === 'listing' || phase === 'loading'" class="size-full"
          role="status" aria-label="正在加载图片" />
        <UEmpty v-else icon="i-lucide-image-off"
          :title="phase === 'pending' ? '图片预览处理中' : phase === 'empty' ? '没有可查看的图片' : phase === 'list-error' ? '无法加载图片列表' : '图片不可用'">
          <template #actions>
            <UButton v-if="phase !== 'empty'" class="touch justify-center" color="neutral" variant="outline" @click="retry">重试</UButton>
          </template>
        </UEmpty>
      </div>
    </template>
    <template #footer>
      <div class="flex w-full items-center justify-center gap-4">
        <UButton color="neutral" variant="outline" icon="i-lucide-chevron-left" class="touch justify-center"
          :aria-disabled="index <= 0" aria-label="上一张" @click="move(-1)" />
        <span aria-live="polite" aria-atomic="true" class="tabular-nums">{{ ordinal }}</span>
        <UButton color="neutral" variant="outline" icon="i-lucide-chevron-right" class="touch justify-center"
          :aria-disabled="index >= slides.length - 1" aria-label="下一张" @click="move(1)" />
      </div>
    </template>
  </UModal>
</template>

<style scoped>
.item-image-stage {
  display: grid;
  place-items: center;
  height: min(57dvh, 38rem);
  min-width: 0;
  touch-action: pan-y pinch-zoom;
}
.item-image-stage img { width: 100%; height: 100%; min-height: 0; object-fit: contain; }
</style>
