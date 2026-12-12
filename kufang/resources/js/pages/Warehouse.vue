<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import type { TreeItem } from '@nuxt/ui'
import { computed, onBeforeUnmount, reactive, ref } from 'vue'
import Shell from '../OperatorShell.vue'
import WarehouseRollup from '../components/WarehouseRollup.vue'
import { kinds, queryPath } from '../admin'
import { ApiError, api, handleAccessError } from '../api'
import { refreshScope } from '../privacy'
import type { Session } from '../wire'
import type { WarehousePage, WarehouseRow } from '../warehouse'

type Node = TreeItem & { id: string; row?: WarehouseRow; loadParent?: string; children?: Node[] }
const props = defineProps<{ session: Session; data: WarehousePage; adminSections: string[] }>()
const query = new URLSearchParams(location.search)
const parentId = query.get('parentId')
const q = query.get('q')
const treeRoot = parentId ?? ''
const search = ref(q ?? '')
const expanded = ref<string[]>([])
const branches = reactive(new Map([[treeRoot, props.data]]))
const requests = new Map<string, AbortController>()
const pending = reactive(new Set<string>())
const errors = reactive(new Set<string>())
const selected = ref<WarehouseRow | undefined>(props.data.rows[0])

function path(row: WarehouseRow) {
  return row.pathSegments.map(segment => segment.code).join(' / ')
}
function rollupLabel(rollup: WarehouseRow['own']) {
  const totals = rollup.byUnit.map(unit => `${unit.quantities.total} ${unit.baseUnit}`)
  return [`${rollup.itemCount} 种`, ...totals].join(' · ')
}

function phase(row: WarehouseRow) {
  if (!row.active) return '已停用'
  if (row.roomPhase === 'commissioning') return '调试中'
  if (row.roomPhase === 'live') return '已启用'
  return null
}

function nodes(parent: string): Node[] {
  const branch = branches.get(parent)
  const rows: Node[] = (branch?.rows ?? []).map(row => ({
    id: row.id, row, label: row.label,
    children: !q && row.childCount ? nodes(row.id) : undefined,
  }))
  if (pending.has(parent)) rows.push({ id: `loading:${parent}`, label: '正在加载…', disabled: true })
  else if (errors.has(parent)) rows.push({ id: `retry:${parent}`, label: '加载失败，重试', loadParent: parent })
  else if (branch?.nextCursor) rows.push({ id: `more:${parent}`, label: '加载更多库位', loadParent: parent })
  else if (!branch && parent !== treeRoot) rows.push({ id: `expand:${parent}`, label: '正在加载…', disabled: true })
  return rows
}
const items = computed(() => nodes(treeRoot))
const selectedNode = computed<Node | undefined>(() => selected.value
  ? { id: selected.value.id, label: selected.value.label, row: selected.value }
  : undefined)
const keyOf = (item: Node) => item.id

async function load(parent: string) {
  if (requests.has(parent)) return
  const controller = new AbortController()
  requests.set(parent, controller)
  pending.add(parent)
  errors.delete(parent)
  const previous = branches.get(parent)
  try {
    const next = await api<WarehousePage>(queryPath('/operator/warehouse', {
      parentId: parent || null, cursor: previous?.nextCursor, q,
    }), { signal: controller.signal })
    if (controller.signal.aborted) return
    branches.set(parent, { ...next, rows: [...(previous?.rows ?? []), ...next.rows] })
  } catch (error) {
    if (controller.signal.aborted) return
    if (error instanceof ApiError) {
      if (handleAccessError(error)) return
      if (error.field === '/cursor' && previous?.nextCursor) {
        refreshScope()
        return
      }
    }
    errors.add(parent)
  } finally {
    if (requests.get(parent) === controller) {
      requests.delete(parent)
      pending.delete(parent)
    }
  }
}

function expand(keys: string[]) {
  expanded.value = keys
  for (const key of keys) if (!branches.has(key) && !errors.has(key)) void load(key)
}
function select(event: { preventDefault: () => void }, item: Node) {
  event.preventDefault()
  if (item.loadParent !== undefined) void load(item.loadParent)
  if (item.row) selected.value = item.row
}
function find() {
  location.assign(queryPath('/warehouse', { parentId, q: [...search.value.trim()].slice(0, 120).join('') }))
}
onBeforeUnmount(() => requests.forEach(controller => controller.abort()))
</script>

<template>
  <Head title="库房" />
  <Shell :session="session">
    <header class="flex flex-wrap items-center justify-between gap-2">
      <h1>库房</h1>
      <UButton v-if="adminSections.includes('places')" :to="queryPath('/warehouse', { view: 'structure', parentId, q })"
        external icon="i-lucide-settings-2" color="neutral" variant="outline" class="touch">结构管理</UButton>
    </header>
    <form class="flex flex-wrap items-center gap-2" role="search" aria-label="搜索库房" @submit.prevent="find">
      <UInput v-model="search" class="min-w-0 max-w-full" :ui="{ base: 'touch' }"
        type="search" aria-label="库位名称或路径" placeholder="库位名称或路径" />
      <UButton type="submit" class="touch" icon="i-lucide-search">搜索库位</UButton>
      <UButton v-if="parentId || q" to="/warehouse" external class="touch" color="neutral" variant="ghost">查看全部库位</UButton>
    </form>

    <div v-if="items.length" class="warehouse-layout">
      <UCard class="min-w-0">
        <UTree :items="items" :get-key="keyOf" :model-value="selectedNode" :expanded="expanded"
          aria-label="库位树" :ui="{ link: 'touch min-w-0', linkLabel: 'min-w-0 whitespace-normal break-anywhere' }"
          @update:expanded="expand" @select="select">
          <template #item-label="{ item }">
            <span v-if="item.row" class="flex flex-wrap items-baseline gap-x-2 gap-y-1 text-start">
              <span class="font-semibold">{{ item.row.label }}</span>
              <span class="text-muted">{{ q ? path(item.row) : item.row.code }}</span>
              <UBadge v-if="phase(item.row)" :color="item.row.active ? 'primary' : 'neutral'" variant="soft">{{ phase(item.row) }}</UBadge>
              <span class="flex basis-full flex-wrap gap-x-3 gap-y-1 text-muted">
                <span v-if="item.row.type === 'room'">本库房 {{ rollupLabel(item.row.own) }}</span>
                <span>含下级 {{ rollupLabel(item.row.subtree) }}</span>
              </span>
            </span>
            <span v-else>{{ item.label }}</span>
          </template>
        </UTree>
      </UCard>
      <UCard v-if="selected" class="min-w-0">
        <section class="grid min-w-0 gap-4" aria-labelledby="warehouse-selected">
          <header class="grid gap-1">
            <h2 id="warehouse-selected" class="break-anywhere">{{ selected.label }}</h2>
            <p class="break-anywhere text-muted">{{ path(selected) }} · {{ kinds[selected.type] }}</p>
          </header>
          <div class="warehouse-metrics">
            <WarehouseRollup v-if="selected.storable || selected.type === 'room'"
              :title="selected.type === 'room' ? '本库房' : '本库位'" :rollup="selected.own" />
            <WarehouseRollup title="含下级" :rollup="selected.subtree" />
          </div>
          <div class="flex flex-wrap gap-2">
            <UButton :to="selected.actions.stockHref" external class="touch" icon="i-lucide-package-search">查看库存</UButton>
            <UButton v-if="selected.actions.countHref" :to="selected.actions.countHref" external class="touch"
              color="neutral" variant="outline" icon="i-lucide-clipboard-check">盘点</UButton>
            <UButton v-if="selected.actions.goLiveHref" :to="selected.actions.goLiveHref" external class="touch"
              color="neutral" variant="outline" icon="i-lucide-circle-play">启用</UButton>
          </div>
        </section>
      </UCard>
    </div>
    <UEmpty v-else icon="i-lucide-warehouse" title="没有符合条件的库位。" />
  </Shell>
</template>

<style scoped>
.warehouse-layout, .warehouse-metrics {
  display: grid;
  gap: 1rem;
  min-width: 0;
}
@media (min-width: 64rem) {
  .warehouse-layout { grid-template-columns: minmax(0, 2fr) minmax(0, 3fr); align-items: start; }
  .warehouse-metrics { grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr)); }
}
</style>
