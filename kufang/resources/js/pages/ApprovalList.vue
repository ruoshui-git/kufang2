<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../OperatorShell.vue'
import { queryPath } from '../admin'
import { approvalCommands } from '../movement'
import type { ApprovalPage } from '../movement'
import type { Session } from '../wire'

defineProps<{ session: Session; data: ApprovalPage }>()
const limit = new URLSearchParams(window.location.search).get('limit')
</script>

<template>
  <Head title="待审批" />
  <Shell :session="session" title="待审批">
    <h1>待审批</h1>
    <ul v-if="data.rows.length" class="grid gap-2" aria-label="审批申请">
      <li v-for="row in data.rows" :key="row.id">
        <UCard :ui="{ body: 'grid gap-2 px-3 py-2 sm:p-3' }">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <ULink class="text-link" :to="`/approvals/${row.id}`" external>审核{{ approvalCommands[row.command] }}</ULink>
            <UBadge color="warning" variant="soft">待审核</UBadge>
          </div>
          <p class="identifier text-muted">{{ row.id }}</p>
          <UCollapsible>
            <UButton color="neutral" variant="ghost" trailing-icon="i-lucide-chevron-down">依据摘要</UButton>
            <template #content>
              <p class="break-all text-sm">{{ row.basisDigest }}</p>
            </template>
          </UCollapsible>
        </UCard>
      </li>
    </ul>
    <UEmpty v-else icon="i-lucide-clipboard-check" title="没有待审批记录" />
    <UButton v-if="data.nextCursor" :to="queryPath('/approvals', { cursor: data.nextCursor, limit })" external
      color="neutral" variant="outline" class="w-fit">下一页</UButton>
  </Shell>
</template>
