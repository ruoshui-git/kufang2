<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../OperatorShell.vue'
import { queryPath } from '../admin'
import { approvalCommands } from '../movement'
import type { ApprovalPage } from '../movement'
import type { Session } from '../wire'

defineProps<{ session: Session; data: ApprovalPage }>()
</script>

<template>
  <Head title="待审批" />
  <Shell :session="session">
    <h1>待审批</h1>
    <ul v-if="data.rows.length" class="stack">
      <li v-for="row in data.rows" :key="row.id" class="panel stack">
        <a class="text-link touch w-fit" :href="`/approvals/${row.id}`">审核{{ approvalCommands[row.command] }}</a>
        <span class="muted break-anywhere">依据摘要 {{ row.basisDigest }}</span>
      </li>
    </ul>
    <p v-else>没有待审批记录。</p>
    <a v-if="data.nextCursor" class="text-link touch" :href="queryPath('/approvals', { cursor: data.nextCursor })">下一页</a>
  </Shell>
</template>
