<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../OperatorShell.vue'
import BrowseTotals from '../components/browse/BrowseTotals.vue'
import ListDate from '../components/ListDate.vue'
import type { Restriction, Totals } from '../reportBrowse'
import type { Session } from '../wire'

defineProps<{ session: Session; data: {
  activity: { label: string; typeLabel: string; startsOn: string | null; endsOn: string | null; archived: boolean }
  asOf: string; restrictions: Restriction[]
  movementKinds: { kind: string; count: string; href: string }[]
  outstandingLoans: { recordCount: string; totals: Totals; href: string }
  links: { label: string; href: string }[]
} }>()

const labels: Record<string, string> = {
  receipt: '入库', issue: '出库', transfer: '移库', checkout: '借出', settle: '归还结算',
  damage: '报损', repair: '修复', opening_declaration: '声明期初', reverse: '冲销',
  correction: '更正', provenance: '来源更正', custody_recovery: '找回',
}
</script>

<template>
  <Head :title="data.activity.label" />
  <Shell :session="session" :title="data.activity.label">
    <div class="stack">
      <div class="flex flex-wrap items-center gap-3">
        <h1>{{ data.activity.label }}</h1>
        <UBadge color="neutral" variant="soft">{{ data.activity.typeLabel }}</UBadge>
        <UBadge v-if="data.activity.archived" color="neutral" variant="outline">已归档</UBadge>
      </div>
      <p class="muted">{{ data.activity.startsOn ?? '—' }} 至 {{ data.activity.endsOn ?? '—' }} · 截至 <ListDate :value="data.asOf" show-time /></p>
      <div class="flex flex-wrap gap-2">
        <UButton v-for="link in data.links" :key="link.href" :to="link.href" external variant="outline" color="neutral">{{ link.label }}</UButton>
      </div>
      <div class="grid gap-3 md:grid-cols-2">
        <UCard>
          <template #header><h2>货物流动</h2></template>
          <ul class="grid grid-cols-2 gap-x-3 gap-y-1">
            <li v-for="entry in data.movementKinds" :key="entry.kind">
              <ULink :to="entry.href" external class="flex min-h-11 justify-between gap-2 text-primary items-center">
                {{ labels[entry.kind] ?? entry.kind }} <span>{{ entry.count }}</span>
              </ULink>
            </li>
          </ul>
        </UCard>
        <UCard>
          <template #header><h2>未归还借用</h2></template>
          <BrowseTotals :totals="data.outstandingLoans.totals" />
          <UButton :to="data.outstandingLoans.href" external color="neutral" variant="outline" class="mt-3">查看未归还借用</UButton>
        </UCard>
      </div>
    </div>
  </Shell>
</template>
