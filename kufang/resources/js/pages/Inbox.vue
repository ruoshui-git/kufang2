<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue'
import Shell from '../OperatorShell.vue'
import { queryPath } from '../admin'
import { errorMessage, useCommand } from '../api'
import NotificationSettings from '../components/NotificationSettings.vue'
import { siteTime } from '../locale'
import { inboxKinds, type InboxEntry, type OperatorInboxPage } from '../notifications'
import type { Session } from '../wire'

const props = defineProps<{ session: Session; data: OperatorInboxPage }>()
const inbox = ref(props.data)
watch(() => props.data, replacement => { inbox.value = replacement })
const heading = useTemplateRef<HTMLElement>('inboxHeading')
const params = new URLSearchParams(window.location.search)
const unreadOnly = params.get('unreadOnly') === 'true'
const appliedKinds = (params.get('kinds') ?? '').split(',').filter((kind): kind is InboxEntry['kind'] => Object.hasOwn(inboxKinds, kind))
const kinds = ref([...appliedKinds])
const options = computed(() => inbox.value.kindCounts.map(({ kind, count }) => ({ value: kind, label: `${inboxKinds[kind]} (${count})` })))
const { busy, error, submit } = useCommand(() => props.session)

function inboxHref(onlyUnread: boolean, selected = appliedKinds, cursor: string | null = null) {
  return queryPath('/inbox', { unreadOnly: onlyUnread ? 'true' : null, kinds: selected.join(',') || null, cursor })
}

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
    kindCounts: inbox.value.kindCounts.map(entry => ({ ...entry,
      count: unreadOnly && entry.kind === changed.kind ? Math.max(0, entry.count + (read ? -1 : 1)) : entry.count,
    })),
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
      <UButton :to="inboxHref(false)" external variant="ghost" color="neutral" :aria-current="unreadOnly ? undefined : 'page'">全部通知</UButton>
      <UButton :to="inboxHref(true)" external variant="ghost" color="neutral" :aria-current="unreadOnly ? 'page' : undefined">只看未读</UButton>
    </nav>
    <form action="/inbox" class="actions">
      <input v-if="unreadOnly" type="hidden" name="unreadOnly" value="true">
      <input v-if="kinds.length" type="hidden" name="kinds" :value="kinds.join(',')">
      <UFormField label="通知类型">
        <USelectMenu v-model="kinds" :items="options" multiple value-key="value" placeholder="全部类型" class="min-w-44" />
      </UFormField>
      <UButton type="submit" color="neutral" variant="outline">应用</UButton>
    </form>
    <p v-if="error" ref="errorSummary" class="error" role="alert" tabindex="-1">{{ errorMessage(error) }}</p>
    <p v-if="inbox.rows.length === 0">{{ unreadOnly ? '没有未读通知。' : '暂无通知。' }}</p>
    <ul v-else class="stack" aria-label="通知">
      <li v-for="row in inbox.rows" :key="row.id">
        <UCard :ui="{ body: 'stack' }">
          <h2><a class="text-link touch" :href="row.href">{{ row.title }}</a></h2>
          <p>{{ row.body }}</p>
          <div class="actions">
            <UBadge color="neutral" variant="soft">{{ inboxKinds[row.kind] }}</UBadge>
            <UBadge :color="row.readAt ? 'neutral' : 'primary'" variant="soft">{{ row.readAt ? '已读' : '未读' }}</UBadge>
            <time :datetime="row.createdAt">{{ siteTime(row.createdAt) }}</time>
          </div>
          <UButton class="touch w-fit" color="neutral" variant="outline" :disabled="busy" @click="changeRead(row)">
            {{ row.readAt ? '标记为未读' : '标记为已读' }}
          </UButton>
        </UCard>
      </li>
    </ul>
    <UButton v-if="inbox.nextCursor" :to="inboxHref(unreadOnly, appliedKinds, inbox.nextCursor)" external variant="ghost" color="neutral">下一页</UButton>
    <NotificationSettings :session="session" />
  </Shell>
</template>
