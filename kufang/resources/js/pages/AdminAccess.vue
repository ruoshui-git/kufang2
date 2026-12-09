<script setup lang="ts">
import { ref } from 'vue'
import type { TableColumn } from '@nuxt/ui'
import AdminShell from '../components/AdminShell.vue'
import FieldInput from '../components/FieldInput.vue'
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
    <form class="panel actions" aria-label="搜索账号" @submit.prevent="filter">
      <FieldInput id="account-query" v-model="search" label="登录名" type="search" />
      <UButton type="submit" class="touch self-end">搜索</UButton>
    </form>
    <UTable v-if="data.rows.length" :data="data.rows" :columns="columns" caption="账号">
      <template #login-cell="{ row: { original: account } }">
        <ULink class="text-link touch break-anywhere" :to="`/admin/access/${account.id}`" external>{{ account.login }}</ULink>
      </template>
      <template #status-cell="{ row: { original: account } }">
        <UBadge :color="account.enabled ? 'primary' : 'neutral'" variant="soft">{{ account.enabled ? '已启用' : '已停用' }}</UBadge>
      </template>
    </UTable>
    <UEmpty v-else icon="i-lucide-user" title="没有符合条件的账号。" />
    <a v-if="data.nextCursor" class="text-link touch" :href="queryPath('/admin/access', { q, cursor: data.nextCursor })">下一页</a>
    <OperatorCommands :operator-command-prefix="operatorCommandPrefix" />
  </AdminShell>
</template>
