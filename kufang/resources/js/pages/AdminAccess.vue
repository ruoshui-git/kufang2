<script setup lang="ts">
import { ref } from 'vue'
import type { TableColumn } from '@nuxt/ui'
import AdminSearch from '../components/AdminSearch.vue'
import AdminShell from '../components/AdminShell.vue'
import OperatorCommands from '../components/OperatorCommands.vue'
import { queryPath } from '../admin'
import type { Account, PageRows, Session } from '../wire'

defineProps<{ session: Session; data: PageRows<Account>; operatorCommandPrefix?: string }>()
const q = new URLSearchParams(window.location.search).get('q') ?? ''
const search = ref(q)
const columns: TableColumn<Account>[] = [{ id: 'login', header: '登录名' }, { id: 'status', header: '状态' }]
function filter() {
  window.location.assign(queryPath('/admin/access', { q: search.value }))
}
</script>

<template>
  <AdminShell title="账号和权限" :session="session">
    <AdminSearch v-model="search" label="登录名" @submit="filter" />
    <UTable v-if="data.rows.length" :data="data.rows" :columns="columns" caption="账号"
      class="table-scroll" :ui="{ th: 'whitespace-nowrap', td: 'whitespace-normal' }">
      <template #login-cell="{ row: { original: account } }">
        <ULink class="text-link touch break-anywhere" :to="`/admin/access/${account.id}`" external>{{ account.login }}</ULink>
      </template>
      <template #status-cell="{ row: { original: account } }">
        <UBadge :color="account.enabled ? 'primary' : 'neutral'" variant="soft">{{ account.enabled ? '已启用' : '已停用' }}</UBadge>
      </template>
    </UTable>
    <UEmpty v-else icon="i-lucide-user" title="没有符合条件的账号。" />
    <UButton v-if="data.nextCursor" :to="queryPath('/admin/access', { q, cursor: data.nextCursor })"
      external color="neutral" variant="outline" class="touch">下一页</UButton>
    <OperatorCommands :operator-command-prefix="operatorCommandPrefix" />
  </AdminShell>
</template>
