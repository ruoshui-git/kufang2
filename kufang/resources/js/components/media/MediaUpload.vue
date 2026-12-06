<script setup lang="ts">
import { ref, useId } from 'vue'
import { ApiError, handleAccessError, useCommand } from '../../api'
import { mediaAccept, mediaProblem, stageMedia } from '../../media'
import type { MediaScope } from '../../media'
import type { Session } from '../../wire'

const props = defineProps<{ session: Session; path: string; label: string; scope?: MediaScope }>()
const emit = defineEmits<{ saved: [] }>()
const inputId = useId()
const { error, showError, submit } = useCommand(() => props.session)
const file = ref<File>()
const uploading = ref(false)
let uploadKey = crypto.randomUUID()
let staged: Awaited<ReturnType<typeof stageMedia>> | undefined

function select(event: Event) {
  file.value = (event.target as HTMLInputElement).files?.[0]
  error.value = undefined
  staged = undefined
  uploadKey = crypto.randomUUID()
}

async function upload() {
  if (!file.value || uploading.value) return
  uploading.value = true
  try {
    staged ??= await stageMedia(file.value, props.session, uploadKey)
    const { uploadId, filename, role } = staged
    const input = props.scope
      ? { uploadId, filename, role, placeId: props.scope.placeId, expectedVersion: props.scope.version }
      : { uploadId, filename }
    if (await submit(props.path, input)) emit('saved')
    else if (error.value?.code === 'FILE_REQUIRED') {
      staged = undefined
      uploadKey = crypto.randomUUID()
    }
  } catch (failure) {
    const problem = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
    if (!handleAccessError(problem)) await showError(problem)
  } finally {
    uploading.value = false
  }
}
</script>

<template>
  <form class="panel stack" @submit.prevent="upload">
    <label :for="inputId">{{ label }}</label>
    <input :id="inputId" class="touch max-w-full" type="file" :accept="mediaAccept" :disabled="uploading" @change="select" />
    <p v-if="error" ref="errorSummary" class="error" tabindex="-1" role="alert">{{ mediaProblem(error) }}</p>
    <UButton class="touch w-fit" type="submit" :disabled="!file || uploading">{{ uploading ? '正在上传…' : '上传附件' }}</UButton>
  </form>
</template>
