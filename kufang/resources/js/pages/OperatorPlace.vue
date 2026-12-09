<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../OperatorShell.vue'
import IntakeEvidenceList from '../components/IntakeEvidenceList.vue'
import ListDate from '../components/ListDate.vue'
import { reportPath } from '../reportBrowse'
import type { Session } from '../wire'

defineProps<{ session: Session; data: {
  id: string; code: string; label: string; kind: string; retired: boolean; storable: boolean;
  phase: 'commissioning' | 'live' | null; liveAt: string | null; parentId: string | null; roomId: string | null
} }>()
</script>

<template>
  <Head :title="data.label" />
  <Shell :session="session" :title="data.label">
    <UCard>
      <div class="flex flex-wrap items-center gap-3">
        <h1>{{ data.label }}</h1>
        <UBadge color="neutral" variant="soft">{{ data.code }}</UBadge>
        <UBadge v-if="data.retired" color="neutral" variant="outline">已停用</UBadge>
        <UBadge v-else-if="data.phase" color="primary" variant="soft">{{ data.phase === 'live' ? '已启用' : '筹备中' }}</UBadge>
      </div>
      <p v-if="data.liveAt" class="mt-2 text-muted">启用时间 <ListDate :value="data.liveAt" show-time /></p>
      <nav class="flex flex-wrap gap-2 mt-3" aria-label="库位相关记录">
        <UButton :to="reportPath('/browse/locations', { profile: 'operator', placeId: data.id })" external variant="outline" color="neutral">查看库存</UButton>
        <UButton v-if="data.parentId" :to="`/places/${data.parentId}`" external color="neutral" variant="outline">上级库位</UButton>
        <UButton v-if="data.roomId && data.roomId !== data.id" :to="`/places/${data.roomId}`" external color="neutral" variant="outline">所属库房</UButton>
      </nav>
    </UCard>
    <IntakeEvidenceList v-if="data.kind === 'room'" parent-type="room" :id="data.id" />
  </Shell>
</template>
