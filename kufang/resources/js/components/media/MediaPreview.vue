<script setup lang="ts">
import { onBeforeUnmount, ref, shallowRef, useId } from 'vue'
import { ApiError, handleAccessError } from '../../api'
import { mediaProblem } from '../../media'
import type { MediaFile } from '../../media'
import PdfPreview from './PdfPreview.vue'

const props = defineProps<{ file: MediaFile; thumbnail?: boolean; filenameLink?: boolean }>()
const previewId = useId()
const opened = ref(false)
const busy = ref(false)
const problem = ref<ApiError>()
const text = ref<string>()
const image = ref<string>()
const pdf = shallowRef<Uint8Array>()
const thumbnailFailed = ref(false)
let pending: AbortController | undefined

function close() {
  pending?.abort()
  pending = undefined
  opened.value = false
  busy.value = false
  problem.value = undefined
  text.value = undefined
  if (image.value) URL.revokeObjectURL(image.value)
  image.value = undefined
  pdf.value = undefined
}
onBeforeUnmount(close)

async function show() {
  if (!props.file.previewUrl || busy.value) return
  opened.value = true
  busy.value = true
  problem.value = undefined
  const controller = new AbortController()
  pending = controller
  try {
    const response = await fetch(props.file.previewUrl, {
      credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
    })
    if (!response.ok) {
      const payload = await response.json().catch(() => null)
      throw new ApiError(response.status, payload?.error?.code ?? 'REQUEST_FAILED')
    }
    if (props.file.mediaType === 'text/plain') {
      const content = await response.text()
      if (!controller.signal.aborted) text.value = content
    } else if (props.file.mediaType === 'application/pdf') {
      const content = await response.arrayBuffer()
      if (!controller.signal.aborted) pdf.value = new Uint8Array(content)
    } else {
      const content = await response.blob()
      if (!controller.signal.aborted) image.value = URL.createObjectURL(content)
    }
  } catch (error) {
    if (controller.signal.aborted) return
    const failure = error instanceof ApiError ? error : new ApiError(0, 'NETWORK')
    if (!handleAccessError(failure)) problem.value = failure
  } finally {
    if (pending === controller) {
      busy.value = false
      pending = undefined
    }
  }
}
</script>

<template>
  <div class="stack">
    <img v-if="thumbnail && file.mediaType.startsWith('image/') && !thumbnailFailed && !opened"
      class="max-h-48 max-w-full object-contain object-left" :src="`/api/v1/attachments/${file.id}/thumbnail`"
      loading="lazy" alt="" @error="thumbnailFailed = true" />
    <p v-if="!filenameLink" class="break-anywhere">{{ file.filename }}</p>
    <div class="actions">
      <UButton v-if="file.previewUrl" class="touch" type="button" variant="outline" :aria-expanded="opened" :aria-controls="previewId"
        @click="opened ? close() : show()">{{ opened ? '关闭预览' : '预览' }}</UButton>
      <a v-if="filenameLink" class="touch text-link break-anywhere" :href="file.originalUrl" download>{{ file.filename }}</a>
      <a v-else class="touch text-link" :href="file.originalUrl" download :aria-label="`下载原件 ${file.filename}`">下载原件</a>
    </div>
    <div v-show="opened" :id="previewId" class="stack">
      <p v-if="busy" role="status">正在读取预览…</p>
      <p v-if="problem" class="error" role="alert">{{ mediaProblem(problem) }}</p>
      <UButton v-if="problem" class="touch w-fit" type="button" variant="outline" @click="show">重试预览</UButton>
      <pre v-if="text !== undefined" class="verbatim break-anywhere whitespace-pre-wrap">{{ text }}</pre>
      <img v-if="image" :src="image" class="h-auto max-w-full object-contain" :alt="file.filename" />
      <PdfPreview v-if="pdf" :bytes="pdf" />
    </div>
  </div>
</template>
