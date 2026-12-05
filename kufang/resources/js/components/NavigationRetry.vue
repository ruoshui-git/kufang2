<script setup lang="ts">
import type { EditorAsync } from '../editorAsync'
const { editor } = defineProps<{ editor: EditorAsync }>()
</script>

<template>
  <div v-if="editor.navigationRetry.value" class="panel stack" role="status">
    <p>操作已完成。页面尚未打开。</p>
    <UButton class="touch w-fit" type="button" @click="editor.retryNavigation">重新打开页面</UButton>
  </div>
</template>
