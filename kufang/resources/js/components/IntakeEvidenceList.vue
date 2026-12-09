<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { ApiError, api, handleAccessError } from '../api'
import ListDate from './ListDate.vue'

type EvidenceRow = { observationId: string; revision: number; sourceClass: 'opening' | 'operation'; eventHref: string; effectiveAt: string }
type EvidencePage = { rows: EvidenceRow[]; nextCursor: string | null }
const props = defineProps<{ parentType: 'room' | 'event'; id: string }>()
const busy = ref(false)
const failed = ref(false)
const rows = ref<EvidenceRow[]>([])
const next = ref<string | null>(null)
const request = new AbortController()

async function load() {
  if (busy.value) return
  busy.value = true
  failed.value = false
  const cursor = next.value ? `?cursor=${encodeURIComponent(next.value)}` : ''
  try {
    const result = await api<EvidencePage>(`/operator/intake-evidence/${props.parentType}/${props.id}${cursor}`, { signal: request.signal })
    rows.value = [...rows.value, ...result.rows]
    next.value = result.nextCursor
  } catch (error) {
    if (request.signal.aborted) return
    if (error instanceof ApiError && [401, 403, 404].includes(error.status)) {
      rows.value = []
      next.value = null
      handleAccessError(error)
    } else {
      failed.value = true
    }
  } finally {
    busy.value = false
  }
}

onMounted(load)
onBeforeUnmount(() => request.abort())
</script>

<template>
  <UCard v-if="props.parentType === 'room' || rows.length || busy || failed">
    <template #header><h2>导入来源</h2></template>
    <USkeleton v-if="busy && !rows.length" class="h-10 w-full" role="status" aria-label="正在加载导入来源" />
    <ul v-if="rows.length" class="grid gap-2">
      <li v-for="row in rows" :key="`${row.eventHref}:${row.observationId}:${row.revision}`" class="flex flex-wrap items-center gap-x-3">
        <ULink :to="row.eventHref" external class="text-primary">{{ row.sourceClass === 'opening' ? '期初凭证' : '作业凭证' }} {{ row.eventHref.split('/').at(-1) }}</ULink>
        <ListDate :value="row.effectiveAt" show-time />
        <span class="text-muted break-all">来源 {{ row.observationId }} · 版本 {{ row.revision }}</span>
      </li>
    </ul>
    <UEmpty v-if="!rows.length && !busy && !failed" icon="i-lucide-file-search" title="暂无可查看的导入来源" />
    <UAlert v-if="failed" color="error" variant="soft" title="无法加载导入来源" role="alert" />
    <UButton v-if="next || failed" type="button" color="neutral" variant="outline" class="mt-2" :loading="busy" @click="load">
      {{ failed ? '重试' : '加载更多' }}
    </UButton>
  </UCard>
</template>
