<script setup lang="ts">
import { ref } from 'vue'
import { textList } from '../admin'
import { errorMessage, useCommand } from '../api'
import type { ScanType, Session } from '../wire'

const props = defineProps<{ session: Session; kind: ScanType; id: string; barcodes: string[] }>()
const { busy, error, submit } = useCommand(() => props.session)
const codes = ref(props.barcodes.join('\n'))
const original = ref(codes.value)
const saved = ref(false)
async function save() {
  saved.value = false
  const result = await submit<{ barcodes: string[] }>(`/identifiers/${props.kind}/${props.id}/barcodes`, { barcodes: textList(codes.value) }, 'PUT')
  if (!result) return
  original.value = codes.value = result.barcodes.join('\n')
  saved.value = true
}
</script>

<template>
  <form class="panel stack" aria-label="维护条码" @submit.prevent="save">
    <label for="barcodes" class="font-semibold">当前条码（每行一个）</label>
    <textarea id="barcodes" v-model="codes" rows="2" class="admin-textarea" :disabled="busy" />
    <p v-if="error" ref="errorSummary" tabindex="-1" class="error" role="alert">{{ errorMessage(error) }}</p>
    <p v-if="saved && codes === original" role="status">条码已保存。</p>
    <UButton type="submit" class="touch w-fit" :disabled="busy || codes === original">保存条码</UButton>
  </form>
</template>
