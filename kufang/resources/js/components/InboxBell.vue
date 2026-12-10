<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { computed, onBeforeUnmount, onMounted, shallowRef, ref } from 'vue'
import { ApiError, api } from '../api'
import { requireLogin } from '../privacy'
import { moreLinks } from '../operatorRoutes'
import { siteTime } from '../locale'
import type { InboxPage } from '../notifications'

const data = shallowRef<InboxPage>()
const props = defineProps<{ unreadCount?: number }>()
const initialCount = ref<number>()
const count = computed(() => props.unreadCount ?? data.value?.unreadCount ?? initialCount.value)
const initialRequest = new AbortController()
const failure = ref(false)
let request: AbortController | undefined

async function load(open: boolean) {
  request?.abort()
  data.value = undefined
  failure.value = false
  if (!open) return
  const current = new AbortController()
  request = current
  try {
    const next = await api<InboxPage>('/inbox?limit=5', { signal: current.signal })
    if (!current.signal.aborted) {
      data.value = next
      initialCount.value = next.unreadCount
    }
  } catch (error) {
    if (current.signal.aborted) return
    if (error instanceof ApiError && error.status === 401) requireLogin()
    failure.value = true
  }
}

onMounted(async () => {
  if (props.unreadCount !== undefined) return
  try {
    const result = await api<InboxPage>('/inbox?limit=1', { signal: initialRequest.signal })
    if (!initialRequest.signal.aborted && initialCount.value === undefined) initialCount.value = result.unreadCount
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) requireLogin()
  }
})
onBeforeUnmount(() => {
  request?.abort()
  initialRequest.abort()
})
</script>

<template>
  <UPopover :content="{ align: 'end' }" :ui="{ content: 'z-[var(--layer-menu)]' }" @update:open="load">
    <UButton color="neutral" variant="ghost" :aria-label="count === undefined ? '收件箱' : `收件箱 · 未读通知 ${count} 条`"
      class="touch operator-link">
      <UChip :show="count !== undefined && count > 0" :text="count" color="warning" size="3xl" inset aria-hidden="true">
        <UIcon name="i-lucide-bell" class="size-5" />
      </UChip>
    </UButton>
    <template #content>
      <section class="grid w-[min(20rem,85vw)] gap-3 p-3" aria-label="最近通知">
        <p v-if="failure" role="alert">无法加载通知。</p>
        <p v-else-if="!data" role="status">正在加载通知…</p>
        <template v-else>
          <p>未读通知 {{ count }} 条</p>
          <ul v-if="data.rows.length" class="grid gap-2">
            <li v-for="row in data.rows" :key="row.id" class="grid gap-1">
              <Link :href="row.href">{{ row.title }}</Link>
              <time :datetime="row.createdAt" class="text-sm">{{ siteTime(row.createdAt) }}</time>
            </li>
          </ul>
        </template>
        <UButton :to="moreLinks.inbox.href" external color="neutral" variant="outline">查看全部</UButton>
      </section>
    </template>
  </UPopover>
</template>
