<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed } from 'vue'
import Shell from '../OperatorShell.vue'
import DetailHeader from '../components/DetailHeader.vue'
import IntakeEvidenceList from '../components/IntakeEvidenceList.vue'
import ListDate from '../components/ListDate.vue'
import { kinds, queryPath } from '../admin'
import { reportPath } from '../reportBrowse'
import type { PlaceKind, Session } from '../wire'

const props = defineProps<{ session: Session; canManagePlace: boolean; roomStatusHref: string | null; data: {
  id: string; code: string; label: string; kind: PlaceKind; retired: boolean; storable: boolean;
  phase: 'commissioning' | 'live' | null; liveAt: string | null; parentId: string | null; roomId: string | null
} }>()
const inventory = computed(() => ({ label: '查看库存', icon: 'i-lucide-package-search',
  to: reportPath('/browse/locations', { profile: 'operator', placeId: props.data.id }) }))
const actions = computed(() => {
  const { id, parentId, roomId } = props.data
  return [
    ...(parentId ? [{ label: '上级库位', to: `/places/${parentId}`, external: true, icon: 'i-lucide-corner-left-up' }] : []),
    ...(roomId && roomId !== id && roomId !== parentId ? [{ label: '所属库房', to: `/places/${roomId}`, external: true, icon: 'i-lucide-warehouse' }] : []),
    ...(props.roomStatusHref ? [{ label: '库房启用状态', to: props.roomStatusHref, external: true, icon: 'i-lucide-clipboard-check' }] : []),
    ...(props.canManagePlace ? [{ label: '管理库位', to: queryPath('/warehouse', { view: 'structure', q: props.data.code, includeRetired: props.data.retired || null }), external: true, icon: 'i-lucide-settings' }] : []),
  ]
})
</script>

<template>
  <Head :title="data.label" />
  <Shell :session="session" :title="data.label">
    <DetailHeader :title="data.label" :back="{ label: '返回库位', to: '/browse/locations?profile=operator' }" :primary="inventory" :actions="actions" />
    <UCard data-detail-place>
      <dl class="grid grid-cols-2 gap-4 lg:grid-cols-5">
        <div><dt>库位编号</dt><dd class="break-anywhere font-medium">{{ data.code }}</dd></div>
        <div><dt>类型</dt><dd>{{ kinds[data.kind] }}</dd></div>
        <div><dt>可存放物品</dt><dd>{{ data.storable ? '是' : '否' }}</dd></div>
        <div v-if="data.retired || data.phase"><dt>状态</dt><dd><UBadge :color="data.retired ? 'neutral' : 'primary'" variant="soft">
          {{ data.retired ? '已停用' : data.phase === 'commissioning' ? '调试中' : '已启用' }}
        </UBadge></dd></div>
        <div v-if="data.liveAt"><dt>启用时间</dt><dd><ListDate :value="data.liveAt" show-time /></dd></div>
      </dl>
    </UCard>
    <IntakeEvidenceList v-if="data.kind === 'room'" parent-type="room" :id="data.id" />
  </Shell>
</template>
