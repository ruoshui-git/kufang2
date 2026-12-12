<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, onBeforeUnmount, onMounted } from 'vue'
import Shell from '../OperatorShell.vue'
import type { Session } from '../wire'

const { data } = defineProps<{
  session: Session
  data: { actions: string[]; rooms: { id: string; label: string; codePath: string }[] }
}>()

const entries = [
  { href: '/drafts', label: '草稿', actions: [] },
  { href: '/movements/new/receipt', label: '入库', actions: ['receipt'] },
  { href: '/movements/new/issue', label: '出库', actions: ['issue'] },
  { href: '/movements/new/transfer', label: '调拨', actions: ['transfer'] },
  { href: '/movements/new/damage', label: '登记损坏', actions: ['damage'] },
  { href: '/browse/damage?profile=operator&locationDetail=true&lotDetail=true', label: '待处理损坏', actions: ['repair', 'dispose'] },
  { href: '/movements/new/damage?action=loss', label: '登记盘亏', actions: ['adjust'] },
  { href: '/loans/new', label: '借出', actions: ['lend'] },
  { href: '/settlements/new', label: '归还结算', actions: ['settle'] },
  { href: '/browse/loans?profile=operator', label: '借用记录', actions: [] },
  { href: '/counts/new', label: '开始盘点', actions: ['count'] },
  { href: '/approvals', label: '审批', actions: [] },
  { href: '/browse/movements?profile=operator', label: '作业记录', actions: [] },
]
const visible = computed(() => entries.filter(
  entry => !entry.actions.length || entry.actions.some(action => data.actions.includes(action)),
))
function redirectSettings() {
  if (location.hash === '#display-preferences') location.replace('/settings')
}

onMounted(() => {
  redirectSettings()
  window.addEventListener('hashchange', redirectSettings)
})
onBeforeUnmount(() => window.removeEventListener('hashchange', redirectSettings))
</script>

<template>
  <Head title="作业" />
  <Shell :session="session">
    <h1>作业</h1>
    <ul class="fields">
      <li v-for="entry in visible" :key="entry.href" class="panel">
        <a class="text-link touch font-semibold" :href="entry.href">{{ entry.label }}</a>
      </li>
    </ul>
    <section v-if="data.rooms.length" class="stack">
      <h2>启用库房</h2>
      <ul class="fields">
        <li v-for="room in data.rooms" :key="room.id" class="panel">
          <a class="text-link touch break-anywhere" :href="`/admin/places/rooms/${room.id}/go-live`">
            {{ room.codePath }} · {{ room.label }}
          </a>
        </li>
      </ul>
    </section>
  </Shell>
</template>
