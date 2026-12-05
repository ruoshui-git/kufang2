<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { ref } from 'vue'
import Shell from '../OperatorShell.vue'
import { queryPath } from '../admin'
import { errorMessage, useCommand } from '../api'
import { kindName, siteTime } from '../locale'
import type { DraftInfo, PageRows, Session } from '../wire'

const props = defineProps<{ data: PageRows<DraftInfo>; session: Session }>()
const { busy, error, submit } = useCommand(() => props.session)
const rows = ref([...props.data.rows])
const removing = ref<string>()
async function remove(row: DraftInfo) {
  if (removing.value !== row.id || !await submit(`/drafts/${row.id}`, { expectedVersion: row.version }, 'DELETE')) return
  rows.value = rows.value.filter(candidate => candidate.id !== row.id)
  removing.value = undefined
}
</script>

<template>
  <Head title="草稿" />
  <Shell :session="session">
    <h1>我的草稿</h1>
    <p v-if="error" ref="errorSummary" class="error" tabindex="-1" role="alert">{{ errorMessage(error) }}</p>
    <p v-if="!rows.length">没有可查看的草稿。</p>
    <ul v-else class="stack">
      <li v-for="row in rows" :key="row.id" class="panel stack">
        <a class="text-link touch w-fit" :href="`/drafts/${row.id}`">{{ kindName(row.kind) }}草稿 · 版本 {{ row.version }}</a>
        <p class="muted"><time :datetime="row.lastSavedAt">{{ siteTime(row.lastSavedAt) }}</time> · {{ row.status === 'posted' ? '已入账' : '待入账' }}</p>
        <p class="identifier">{{ row.id }}</p>
        <div v-if="row.status === 'draft'" class="actions">
          <UButton v-if="removing !== row.id" class="touch" type="button" color="neutral" variant="outline"
            :disabled="busy" @click="removing = row.id">移除草稿</UButton>
          <template v-else>
            <UButton class="touch" type="button" color="error" :disabled="busy" @click="remove(row)">确认移除</UButton>
            <UButton class="touch" type="button" color="neutral" variant="outline" @click="removing = undefined">取消</UButton>
          </template>
        </div>
      </li>
    </ul>
    <a v-if="data.nextCursor" class="touch text-link" :href="queryPath('/drafts', { cursor: data.nextCursor })">下一页</a>
  </Shell>
</template>
