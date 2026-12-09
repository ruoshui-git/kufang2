<script setup lang="ts">
import { portalTargetInjectionKey } from '@nuxt/ui/composables/usePortal'
import { useMediaQuery } from '@vueuse/core'
import { computed, inject, onBeforeUnmount, onMounted, provide, ref, useTemplateRef } from 'vue'
import { draftEditorKey } from '../../editorAsync'

defineProps<{ count: number; summaryTitle?: string }>()
const summaryOpen = ref(false)
const desktop = useMediaQuery('(min-width: 1024px)')
const editor = inject(draftEditorKey, undefined)
const workspace = useTemplateRef('workspace')
const overlays = useTemplateRef('overlays')

// Keep each library popup in this draft's workspace, including teleported drawers.
if (editor) provide(portalTargetInjectionKey, computed(() => overlays.value ?? false))
onMounted(() => { if (editor) editor.workspace.value = workspace.value })
onBeforeUnmount(() => {
  if (editor && editor.workspace.value === workspace.value) editor.workspace.value = null
})
</script>

<template>
  <div ref="workspace" class="editor-workspace" data-testid="editor-workspace">
    <UDrawer v-if="$slots.summary && !desktop" v-model:open="summaryOpen" :title="summaryTitle ?? '操作摘要'"
      description="查看作业明细和已保存的记录"
      :ui="{
        overlay: 'z-[var(--layer-overlay)]', content: 'z-[var(--layer-overlay)] max-h-[calc(100dvh-env(safe-area-inset-top))]',
        body: 'stack overflow-auto',
      }">
      <UButton type="button" color="neutral" variant="outline" icon="i-lucide-list" class="touch w-full justify-start"
        data-testid="editor-summary-trigger">
        {{ count ? (summaryTitle ?? '操作摘要') + ' · ' + count + ' 行' : summaryTitle ?? '操作摘要' }}
      </UButton>
      <template #body><slot name="summary" /></template>
      <template #footer>
        <UButton type="button" color="neutral" variant="outline" class="touch" @click="summaryOpen = false">关闭</UButton>
      </template>
    </UDrawer>
    <UCard class="editor-main min-w-0" :ui="{ body: 'stack min-w-0', root: 'overflow-visible rounded-[var(--radius-card)]' }">
      <slot />
    </UCard>
    <aside v-if="$slots.summary && desktop" class="min-w-0" :aria-label="summaryTitle ?? '操作摘要'">
      <UCard :ui="{ body: 'stack', root: 'rounded-[var(--radius-card)]' }">
        <h2>{{ summaryTitle ?? '操作摘要' }}</h2>
        <slot name="summary" />
      </UCard>
    </aside>
    <div v-if="editor" ref="overlays" class="contents" />
  </div>
</template>

<style scoped>
.editor-workspace { display: grid; gap: 1rem; align-items: start; }
@media (min-width: 1024px) {
  .editor-workspace { grid-template-columns: minmax(0, 1fr) minmax(16rem, 26%); }
  aside { position: sticky; top: calc(var(--operator-header-height) + 1rem); max-height: calc(100dvh - var(--operator-header-height) - 2rem); overflow: auto; }
}
@media (max-width: 1023px) {
  .editor-workspace { padding-bottom: .75rem; }
}
</style>
