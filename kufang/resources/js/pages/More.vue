<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../OperatorShell.vue'
import { moreLinks } from '../operatorRoutes'
import type { Session } from '../wire'

defineProps<{ session: Session; adminSections: string[] }>()

const groups = [
  { label: '作业', links: [moreLinks.operations, moreLinks.drafts, moreLinks.approvals, moreLinks.counts] },
  { label: '记录与报表', links: [moreLinks.savedViews, moreLinks.inbox, moreLinks.exports, moreLinks.activities, moreLinks.reconciliation] },
  { label: '管理与设置', links: [moreLinks.admin, moreLinks.settings, moreLinks.notifications] },
]
</script>

<template>
  <Head title="更多" />
  <Shell :session="session">
    <h1>更多</h1>
    <section v-for="(group, index) in groups" :key="group.label" class="stack" :aria-labelledby="`more-${index}`">
      <h2 :id="`more-${index}`">{{ group.label }}</h2>
      <ul class="grid grid-cols-1 gap-3 min-[600px]:grid-cols-2 lg:grid-cols-3">
        <li v-for="entry in group.links.filter(link => link !== moreLinks.admin || adminSections.length)" :key="entry.href">
          <UCard :ui="{ body: 'p-0 sm:p-0' }">
            <UButton :to="entry.href" external color="neutral" variant="ghost" class="touch w-full justify-start px-4">
              {{ entry.label }}
            </UButton>
          </UCard>
        </li>
      </ul>
    </section>
  </Shell>
</template>
