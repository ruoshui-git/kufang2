<script setup lang="ts">
import { ref, watch } from 'vue'
import { errorMessage, useCommand } from '../../api'
import type { ReportQuery, SavedView, View } from '../../reportBrowse'
import type { Session } from '../../wire'

const props = defineProps<{ session: Session; view: View; query: ReportQuery | undefined }>()
const open = ref(false)
const name = ref('')
const saved = ref('')
const { busy, error, submit } = useCommand(() => props.session)
watch(() => props.query, () => { open.value = false })

function edit(value: boolean) {
  if (busy.value) return
  open.value = value
  if (value) {
    name.value = ''
    saved.value = ''
    error.value = undefined
  }
}

async function save() {
  if (!props.query || !name.value.trim()) return
  const query: ReportQuery = { ...props.query, profile: 'operator' }
  delete query.cursor
  delete query.limit
  const result = await submit<SavedView>('/saved-views', { name: name.value.trim(), view: props.view, query, relativePeriod: null })
  if (result) {
    open.value = false
    saved.value = '视图已保存。'
  }
}
</script>

<template>
  <UModal :open="open" :dismissible="!busy" title="保存视图" description="保存当前查询，用于稍后重新运行。" @update:open="edit">
    <UButton type="button" color="neutral" variant="ghost" icon="i-lucide-bookmark-plus" :disabled="!query" aria-label="保存视图">
      <span class="hidden sm:inline">保存视图</span>
    </UButton>
    <template #body>
      <UForm id="save-browse-view" :state="{ name }" @submit="save">
        <UFormField label="视图名称" name="name" required>
          <UInput v-model="name" required :maxlength="120" class="w-full" />
        </UFormField>
        <p v-if="error" ref="errorSummary" class="error" role="alert" tabindex="-1">
          {{ errorMessage(error, { '/name': '视图名称' }) }}
        </p>
      </UForm>
    </template>
    <template #footer>
      <UButton type="submit" form="save-browse-view" :disabled="!name.trim()" :loading="busy">保存</UButton>
      <UButton type="button" color="neutral" variant="ghost" :disabled="busy" @click="edit(false)">取消</UButton>
    </template>
  </UModal>
  <span v-if="saved" role="status">{{ saved }}</span>
</template>
