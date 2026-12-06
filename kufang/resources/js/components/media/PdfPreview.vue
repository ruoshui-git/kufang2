<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue'
import type { PDFDocumentLoadingTask, PDFDocumentProxy, RenderTask } from 'pdfjs-dist'

const props = defineProps<{ bytes: Uint8Array }>()
const canvas = useTemplateRef<HTMLCanvasElement>('canvas')
const pageNumber = ref(1)
const total = ref(0)
const loading = ref(true)
const failed = ref(false)
let disposed = false
let loadingTask: PDFDocumentLoadingTask | undefined
let document: PDFDocumentProxy | undefined
let renderTask: RenderTask | undefined
let annotationsDisabled = 0

async function render(number: number) {
  if (!document || !canvas.value || disposed) return
  loading.value = true
  try {
    const page = await document.getPage(number)
    if (disposed || !canvas.value) return
    const dimensions = page.getViewport({ scale: 1 })
    const viewport = page.getViewport({ scale: Math.min(2, 2048 / Math.max(dimensions.width, dimensions.height)) })
    canvas.value.width = Math.max(1, Math.ceil(viewport.width))
    canvas.value.height = Math.max(1, Math.ceil(viewport.height))
    // Render only drawing operations. No link, annotation, form, or script layer is constructed.
    renderTask = page.render({ canvas: canvas.value, viewport, annotationMode: annotationsDisabled })
    await renderTask.promise
    pageNumber.value = number
  } catch {
    if (!disposed) failed.value = true
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  try {
    const [pdf, { default: workerUrl }] = await Promise.all([
      import('pdfjs-dist'),
      import('pdfjs-dist/build/pdf.worker.min.mjs?worker&url'),
    ])
    if (disposed) return
    pdf.GlobalWorkerOptions.workerSrc = workerUrl
    annotationsDisabled = pdf.AnnotationMode.DISABLE
    loadingTask = pdf.getDocument({
      data: props.bytes, enableXfa: false, useWasm: false, useWorkerFetch: false, useSystemFonts: true,
      disableRange: true, disableStream: true, disableAutoFetch: true, stopAtErrors: true,
      maxImageSize: 16_000_000, canvasMaxAreaInBytes: 16_000_000,
    })
    document = await loadingTask.promise
    if (disposed) return
    total.value = document.numPages
    await render(1)
  } catch {
    if (!disposed) {
      failed.value = true
      loading.value = false
    }
  }
})

onBeforeUnmount(() => {
  disposed = true
  renderTask?.cancel()
  void loadingTask?.destroy().catch(() => {})
})
</script>

<template>
  <div class="stack">
    <p v-if="failed" role="alert">无法预览此 PDF。可下载原件。</p>
    <template v-else>
      <p v-if="loading" role="status">正在读取 PDF…</p>
      <canvas ref="canvas" v-show="!loading" class="h-auto max-w-full" role="img" :aria-label="`PDF 第 ${pageNumber} 页`" />
      <div v-if="total > 1" class="actions">
        <UButton class="touch" type="button" variant="outline" :disabled="loading || pageNumber <= 1" @click="render(pageNumber - 1)">上一页</UButton>
        <p aria-live="polite">第 {{ pageNumber }} 页 / 共 {{ total }} 页</p>
        <UButton class="touch" type="button" variant="outline" :disabled="loading || pageNumber >= total" @click="render(pageNumber + 1)">下一页</UButton>
      </div>
    </template>
  </div>
</template>
