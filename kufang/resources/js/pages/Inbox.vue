<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { nextTick, ref, useTemplateRef, watch } from 'vue'
import Shell from '../OperatorShell.vue'
import { queryPath } from '../admin'
import { errorMessage, useCommand } from '../api'
import NotificationSettings from '../components/NotificationSettings.vue'
import { siteTime } from '../locale'
import type { InboxEntry, InboxPage } from '../notifications'
import type { Session } from '../wire'

const props = defineProps<{ session: Session; data: InboxPage }>()
const inbox = ref(props.data)
watch(() => props.data, replacement => { inbox.value = replacement })
const heading = useTemplateRef<HTMLElement>('inboxHeading')
const unreadOnly = new URLSearchParams(window.location.search).get('unreadOnly') === 'true'
const { busy, error, submit } = useCommand(() => props.session)

async function changeRead(row: InboxEntry) {
  const read = row.readAt === null
  const changed = await submit<InboxEntry>(`/inbox/${row.id}/read`, { read }, 'PUT')
  if (!changed) return
  const rows = unreadOnly && changed.readAt
    ? inbox.value.rows.filter(candidate => candidate.id !== row.id)
    : inbox.value.rows.map(candidate => candidate.id === row.id ? changed : candidate)
  inbox.value = {
    ...inbox.value, rows,
    unreadCount: Math.max(0, inbox.value.unreadCount + (read ? -1 : 1)),
  }
  if (unreadOnly && changed.readAt) {
    await nextTick()
    heading.value?.focus()
  }
}
</script>

<template>
  <Head title="收件箱" />
  <Shell :session="session">
    <h1 ref="inboxHeading" tabindex="-1">收件箱</h1>
    <p aria-live="polite">未读通知 {{ inbox.unreadCount }} 条</p>
    <nav aria-label="通知筛选" class="flex flex-wrap gap-3">
      <a href="/inbox" class="text-link touch" :aria-current="unreadOnly ? undefined : 'page'">全部通知</a>
      <a href="/inbox?unreadOnly=true" class="text-link touch" :aria-current="unreadOnly ? 'page' : undefined">只看未读</a>
    </nav>
    <p v-if="error" ref="errorSummary" class="error" role="alert" tabindex="-1">{{ errorMessage(error) }}</p>
    <p v-if="inbox.rows.length === 0">{{ unreadOnly ? '没有未读通知。' : '暂无通知。' }}</p>
    <ul v-else class="stack">
      <li v-for="row in inbox.rows" :key="row.id" class="panel stack">
        <h2><a class="text-link touch" :href="row.href">{{ row.title }}</a></h2>
        <p>{{ row.body }}</p>
        <p>{{ row.readAt ? '已读' : '未读' }} · <time :datetime="row.createdAt">{{ siteTime(row.createdAt) }}</time></p>
        <UButton class="touch w-fit" color="neutral" variant="outline" :disabled="busy" @click="changeRead(row)">
          {{ row.readAt ? '标记为未读' : '标记为已读' }}
        </UButton>
      </li>
    </ul>
    <a v-if="inbox.nextCursor" class="text-link touch w-fit" :href="queryPath('/inbox', {
      cursor: inbox.nextCursor, unreadOnly: unreadOnly ? 'true' : null,
    })">下一页</a>
    <NotificationSettings id="notification-settings" :session="session" />
  </Shell>
</template>
