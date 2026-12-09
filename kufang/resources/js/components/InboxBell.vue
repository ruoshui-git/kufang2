<script setup lang="ts">
import { onBeforeUnmount, shallowRef, ref } from 'vue'
import { ApiError, api } from '../api'
import { requireLogin } from '../privacy'
import { moreLinks } from '../operatorRoutes'
import { siteTime } from '../locale'
import type { InboxPage } from '../notifications'

const data = shallowRef<InboxPage>()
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
    if (!current.signal.aborted) data.value = next
  } catch (error) {
    if (current.signal.aborted) return
    if (error instanceof ApiError && error.status === 401) requireLogin()
    failure.value = true
  }
}

onBeforeUnmount(() => request?.abort())
</script>

<template>
  <UPopover :content="{ align: 'end' }" :ui="{ content: 'z-[var(--layer-menu)]' }" @update:open="load">
    <UButton color="neutral" variant="ghost" icon="i-lucide-bell" aria-label="收件箱" class="touch operator-link" />
    <template #content>
      <section class="grid w-[min(20rem,85vw)] gap-3 p-3" aria-label="最近通知">
        <p v-if="failure" role="alert">无法加载通知。</p>
        <p v-else-if="!data" role="status">正在加载通知…</p>
        <template v-else>
          <p>未读通知 {{ data.unreadCount }} 条</p>
          <ul v-if="data.rows.length" class="grid gap-2">
            <li v-for="row in data.rows" :key="row.id" class="grid gap-1">
              <ULink :to="row.href" external>{{ row.title }}</ULink>
              <time :datetime="row.createdAt" class="text-sm">{{ siteTime(row.createdAt) }}</time>
            </li>
          </ul>
        </template>
        <UButton :to="moreLinks.inbox.href" external color="neutral" variant="outline">查看全部</UButton>
      </section>
    </template>
  </UPopover>
</template>
