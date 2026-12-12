<script setup lang="ts">
import OverlayMenuScope from '../components/OverlayMenuScope.vue'
import { Head } from '@inertiajs/vue3'
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import Shell from '../OperatorShell.vue'
import { queryPath } from '../admin'
import { ApiError, api, errorMessage, useCommand } from '../api'
import BrowseSearch from '../components/browse/BrowseSearch.vue'
import ListDate from '../components/ListDate.vue'
import { draftRecoveryEntries, draftRecoveryKey, storeDraftRecovery } from '../draftRecovery'
import { kindName } from '../locale'
import { requireLogin } from '../privacy'
import type { Draft, DraftInfo, DraftKind, PageRows, Session } from '../wire'

type OperatorDraft = DraftInfo & {
  summary: { firstItem: string | null; otherItemCount: number; place: string | null; source: 'server' }
}

const props = defineProps<{ data: PageRows<OperatorDraft>; session: Session }>()
const { busy, error, submit } = useCommand(() => props.session)
const rows = ref([...props.data.rows])
const removing = ref<OperatorDraft>()
const draftKinds = ['receipt', 'issue', 'transfer', 'damage', 'repair', 'checkout', 'settlement', 'count', 'correction'] as const
const kinds = [{ label: '全部类型', value: '' }, ...draftKinds.map(value => ({ label: kindName(value), value }))]
const statuses = [{ label: '全部状态', value: '' }, { label: '待入账', value: 'draft' }, { label: '已入账', value: 'posted' }]
const params = new URLSearchParams(window.location.search)
const applied = { kind: params.get('kind'), status: params.get('status'), q: params.get('q'), limit: params.get('limit') }
const kind = ref(applied.kind ?? '')
const status = ref(applied.status ?? '')
const search = ref(applied.q ?? '')
const next = computed(() => queryPath('/drafts', { ...applied, cursor: props.data.nextCursor }))
const recovered = shallowRef<ReturnType<typeof draftRecoveryEntries>>([])
const recoveryRequest = new AbortController()
const chips = [
  { key: 'kind', label: '单据类型', value: kinds.find(option => option.value === applied.kind)?.label },
  { key: 'status', label: '状态', value: statuses.find(option => option.value === applied.status)?.label },
] as const

function apply(filters: Partial<typeof applied> = {}) {
  const q = [...search.value.replaceAll('\u0000', '').trim()].slice(0, 120).join('')
  window.location.assign(queryPath('/drafts', { ...applied, q, ...filters }))
}

function resetFilterDraft() {
  kind.value = applied.kind ?? ''
  status.value = applied.status ?? ''
}

function discardLocal(id: string, draftKind: DraftKind) {
  storeDraftRecovery(draftRecoveryKey(props.session.accountId, draftKind, id), undefined)
  recovered.value = recovered.value.filter(entry => entry.id !== id)
}

async function remove(row: OperatorDraft) {
  if (removing.value?.id !== row.id || !await submit(`/drafts/${row.id}`, { expectedVersion: row.version }, 'DELETE')) return
  rows.value = rows.value.filter(candidate => candidate.id !== row.id)
  discardLocal(row.id, row.kind)
  removing.value = undefined
}

onMounted(async () => {
  const entries = draftRecoveryEntries(props.session.accountId, draftKinds)
  const authorized = await Promise.all(entries.map(async entry => {
    if (!entry.saved) return entry
    try {
      const draft = await api<Draft>(entry.href, { signal: recoveryRequest.signal })
      if (draft.kind === entry.kind && draft.status === 'draft') return entry
      discardLocal(entry.id, entry.kind)
    } catch (failure) {
      if (recoveryRequest.signal.aborted) return
      if (failure instanceof ApiError && failure.status === 401) requireLogin()
      if (failure instanceof ApiError && failure.status === 404) discardLocal(entry.id, entry.kind)
    }
  }))
  if (!recoveryRequest.signal.aborted) recovered.value = authorized.filter(entry => entry !== undefined)
})
onBeforeUnmount(() => recoveryRequest.abort())
</script>

<template>
  <Head title="我的草稿" />
  <Shell :session="session" title="我的草稿">
    <div class="grid items-center gap-3 sm:grid-cols-[auto_minmax(0,1fr)]">
      <h1>我的草稿</h1>
      <BrowseSearch v-model="search" label="搜索草稿" placeholder="物品名称或库位代码"
        @submit="apply()" @clear="search = ''; apply()">
        <template v-if="chips.some(chip => chip.value)" #chips>
          <template v-for="chip in chips" :key="chip.key">
            <UBadge v-if="chip.value" class="browse-chip" color="primary" variant="soft">
              {{ chip.label }} · {{ chip.value }}
              <UButton type="button" color="neutral" variant="ghost" size="xs" icon="i-lucide-x"
                :aria-label="`移除${chip.label}`" @click="apply({ [chip.key]: null })" />
            </UBadge>
          </template>
        </template>
        <template #actions>
          <UButton type="button" color="neutral" variant="ghost" icon="i-lucide-search" aria-label="提交草稿搜索" @click="apply()" />
          <UModal title="筛选草稿" description="按单据类型或状态缩小草稿范围。" @update:open="open => { if (open) resetFilterDraft() }">
            <UButton type="button" color="neutral" variant="ghost" icon="i-lucide-filter" aria-label="筛选草稿" />
            <template #body>
              <OverlayMenuScope>
                <div class="grid gap-3">
                  <UFormField label="单据类型"><USelect v-model="kind" :items="kinds" /></UFormField>
                  <UFormField label="状态"><USelect v-model="status" :items="statuses" /></UFormField>
                </div>
              </OverlayMenuScope>
            </template>
            <template #footer>
              <UButton type="button" @click="apply({ kind, status })">应用筛选</UButton>
            </template>
          </UModal>
        </template>
      </BrowseSearch>
    </div>
    <p v-if="error" ref="errorSummary" class="error" tabindex="-1" role="alert">{{ errorMessage(error) }}</p>
    <UEmpty v-if="!rows.length" icon="i-lucide-file-text" title="没有可查看的草稿" />
    <ul v-else class="grid gap-2" aria-label="服务器草稿">
      <li v-for="row in rows" :key="row.id">
        <UCard :ui="{ body: 'grid gap-2 px-3 py-2 sm:p-3' }">
          <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
            <div class="grid gap-1">
              <ULink class="text-link w-fit" :to="`/drafts/${row.id}`" external>
                {{ row.summary.firstItem ?? kindName(row.kind) + '草稿' }}
              </ULink>
              <div class="flex flex-wrap items-center gap-2 text-sm text-muted">
                <span v-if="row.summary.otherItemCount">另 {{ row.summary.otherItemCount }} 种物品</span>
                <span v-if="row.summary.place">{{ row.summary.place }}</span>
                <span>{{ kindName(row.kind) }} · 版本 {{ row.version }}</span>
                <UBadge :color="row.status === 'draft' ? 'neutral' : 'success'" variant="soft">
                  {{ row.status === 'draft' ? '待入账' : '已入账' }}
                </UBadge>
                <ListDate :value="row.lastSavedAt" show-time />
              </div>
            </div>
            <div class="actions">
              <UButton v-if="row.eventId" :to="`/events/${row.eventId}`" external color="neutral" variant="outline">查看入账记录</UButton>
              <UButton v-else :to="`/drafts/${row.id}`" external color="neutral" variant="outline">继续编辑</UButton>
              <UButton v-if="row.status === 'draft'" color="neutral" variant="ghost" :disabled="busy" @click="removing = row">移除草稿</UButton>
            </div>
          </div>
        </UCard>
      </li>
    </ul>
    <UButton v-if="data.nextCursor" :to="next" external color="neutral" variant="outline" class="w-fit">下一页</UButton>
    <section v-if="recovered.length" class="stack" aria-labelledby="recovered-drafts">
      <h2 id="recovered-drafts">此浏览器中的恢复草稿</h2>
      <ul class="grid gap-2">
        <li v-for="entry in recovered" :key="entry.id">
          <UCard :ui="{ body: 'flex flex-wrap items-center justify-between gap-2 px-3 py-2 sm:p-3' }">
            <span>{{ kindName(entry.kind) }}草稿</span>
            <UButton :to="entry.href" external color="neutral" variant="outline">打开恢复草稿</UButton>
          </UCard>
        </li>
      </ul>
    </section>
    <UModal :open="!!removing" title="移除草稿" description="移除后无法继续编辑此草稿。" :dismissible="!busy"
      @update:open="open => { if (!open) removing = undefined }">
      <template #footer>
        <UButton color="neutral" variant="outline" :disabled="busy" @click="removing = undefined">取消</UButton>
        <UButton color="error" :loading="busy" @click="removing && remove(removing)">确认移除</UButton>
      </template>
    </UModal>
  </Shell>
</template>
