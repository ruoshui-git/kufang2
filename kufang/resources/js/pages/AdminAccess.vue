<script setup lang="ts">
import { ref } from 'vue'
import AdminShell from '../components/AdminShell.vue'
import FieldInput from '../components/FieldInput.vue'
import OperatorCommands from '../components/OperatorCommands.vue'
import { queryPath } from '../admin'
import type { Account, PageRows, Session } from '../wire'

defineProps<{ session: Session; data: PageRows<Account>; operatorCommandPrefix?: string }>()
const q = new URLSearchParams(window.location.search).get('q') ?? ''
const search = ref(q)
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
    <ul v-if="data.rows.length" class="panel stack">
      <li v-for="account in data.rows" :key="account.id" class="actions">
        <a class="text-link touch break-anywhere" :href="`/admin/access/${account.id}`">{{ account.login }}</a>
        <span class="muted">{{ account.enabled ? '已启用' : '已停用' }}</span>
      </li>
    </ul>
    <p v-else>没有符合条件的账号。</p>
    <a v-if="data.nextCursor" class="text-link touch" :href="queryPath('/admin/access', { q, cursor: data.nextCursor })">下一页</a>
    <OperatorCommands :operator-command-prefix="operatorCommandPrefix" />
  </AdminShell>
</template>
