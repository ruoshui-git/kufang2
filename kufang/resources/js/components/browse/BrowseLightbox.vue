<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
import { requireLogin } from '../../privacy'

const preview = defineModel<{ url: string; name: string } | undefined>({ required: true })
const src = ref('')
const failed = ref(false)
let trigger: HTMLElement | undefined

watch(preview, async (value, _old, cleanup) => {
  src.value = ''
  failed.value = false
  if (!value) {
    const focus = trigger
    trigger = undefined
    await nextTick()
    focus?.focus()
    return
  }

  if (document.activeElement instanceof HTMLElement) trigger = document.activeElement
  const controller = new AbortController()
  cleanup(() => {
    controller.abort()
    if (src.value) URL.revokeObjectURL(src.value)
  })
  try {
    const response = await fetch(value.url, {
      signal: controller.signal, cache: 'no-store', redirect: 'error', credentials: 'same-origin',
    })
    if (response.status === 401) requireLogin()
    if (!response.ok) throw new Error('Cover unavailable')
    const image = await response.blob()
    if (!controller.signal.aborted) src.value = URL.createObjectURL(image)
  } catch {
    if (!controller.signal.aborted) failed.value = true
  }
})
</script>

<template>
  <UModal :open="!!preview" :title="preview?.name ?? '物品封面'" description="物品当前封面。"
    @update:open="!$event && (preview = undefined)">
    <template #body>
      <UEmpty v-if="failed" icon="i-lucide-image-off" title="封面不可用" />
      <img v-else-if="src" :src="src" :alt="`${preview?.name}的封面`" class="browse-lightbox" @error="failed = true">
      <USkeleton v-else role="status" aria-label="正在加载封面" class="browse-lightbox-placeholder" />
    </template>
  </UModal>
</template>

<style scoped>
.browse-lightbox { display: block; width: 100%; max-height: 65dvh; object-fit: contain; }
.browse-lightbox-placeholder { aspect-ratio: 1; max-height: 65dvh; }
</style>
