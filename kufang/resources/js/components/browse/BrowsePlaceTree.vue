<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import type { TreeItem } from '@nuxt/ui'
import { ApiError, api } from '../../api'
import { requireLogin } from '../../privacy'
import { reportPath } from '../../reportBrowse'

type Place = { id: string; code: string; label: string; pathSegments: { code: string; label: string }[]; childCount: number | string }
type Branch = { rows: Place[]; nextCursor: string | null }
type PlaceNode = TreeItem & { id: string; place?: Place; branch?: string; retry?: boolean; more?: boolean; children?: PlaceNode[] }

const model = defineModel<string[]>({ required: true })
const emit = defineEmits<{ label: [id: string, label: string] }>()
const ROOT = ''
const branches = reactive(new Map<string, Branch>())
const requests = new Map<string, AbortController>()
const pending = reactive(new Set<string>())
const errors = reactive(new Set<string>())
const expanded = ref<string[]>([])
const searchInput = ref('')
const search = ref('')

function nodes(parent: string): PlaceNode[] {
  const branch = branches.get(parent)
  const rows: PlaceNode[] = (branch?.rows ?? []).map(place => ({
    id: place.id, place, label: search.value ? place.pathSegments.map(segment => segment.code).join(' / ') : `${place.code} · ${place.label}`,
    children: !search.value && Number(place.childCount) > 0 ? nodes(place.id) : undefined,
  }))
  if (errors.has(parent)) rows.push({ id: `retry:${parent}`, branch: parent, retry: true, label: '加载失败，重试' })
  else if (pending.has(parent)) rows.push({ id: `loading:${parent}`, disabled: true, label: '正在加载…' })
  else if (branch?.nextCursor) rows.push({ id: `more:${parent}`, branch: parent, more: true, label: '加载更多库位' })
  else if (!branch && parent) rows.push({ id: `expand:${parent}`, disabled: true, label: '展开后加载' })
  return rows
}
const items = computed(() => nodes(ROOT))
const keyOf = (item: PlaceNode) => item.id

async function load(parent: string, more = false) {
  if (requests.has(parent)) return
  const current = new AbortController()
  requests.set(parent, current)
  pending.add(parent)
  errors.delete(parent)
  try {
    const previous = more ? branches.get(parent) : undefined
    const next = await api<Branch>(reportPath('/operator/places', {
      parentId: parent || null, q: search.value || null, cursor: previous?.nextCursor ?? null,
    }), { signal: current.signal })
    if (current.signal.aborted) return
    branches.set(parent, { rows: [...(previous?.rows ?? []), ...next.rows], nextCursor: next.nextCursor })
  } catch (error) {
    if (current.signal.aborted) return
    if (error instanceof ApiError && error.status === 401) requireLogin()
    if (error instanceof ApiError && (error.status === 403 || error.status === 404)) branches.delete(parent)
    errors.add(parent)
  } finally {
    if (requests.get(parent) === current) {
      requests.delete(parent)
      pending.delete(parent)
    }
  }
}

function open(keys: string[]) {
  expanded.value = keys
  for (const key of keys) if (!branches.has(key) && !errors.has(key)) void load(key)
}

function choose(item: PlaceNode) {
  if (item.more || item.retry) {
    void load(item.branch ?? ROOT, item.more)
  } else if (item.place) {
    const id = item.place.id
    if (model.value.includes(id)) model.value = model.value.filter(selected => selected !== id)
    else if (model.value.length < 20) {
      model.value = [...model.value, id]
      emit('label', id, item.place.pathSegments.map(segment => segment.code).join(' / ') || item.place.code)
    }
  }
}

function select(event: { preventDefault: () => void }, item: PlaceNode) {
  event.preventDefault()
  choose(item)
}

function cancel() {
  for (const request of requests.values()) request.abort()
  requests.clear()
  pending.clear()
}

function find() {
  const next = [...searchInput.value.trim()].slice(0, 120).join('')
  if (next === search.value) return
  cancel()
  branches.clear()
  errors.clear()
  expanded.value = []
  search.value = next
  void load(ROOT)
}

onMounted(() => void load(ROOT))
onBeforeUnmount(cancel)
</script>

<template>
  <div class="browse-place-tree">
    <UFieldGroup>
      <UInput v-model="searchInput" aria-label="搜索库位" placeholder="库位名称或路径" type="search" @keydown.enter.prevent="find" />
      <UButton type="button" color="neutral" variant="outline" @click="find">查找</UButton>
    </UFieldGroup>
    <p v-if="model.length" class="tree-selection">{{ model.length }} 个已选范围</p>
    <UTree v-if="items.length" :items="items" :get-key="keyOf" :expanded="expanded" multiple
      aria-label="可查看的库位" @update:expanded="open" @select="select">
      <template #item-label="{ item }">
        <span v-if="item.place" class="tree-choice">
          <UIcon :name="model.includes(item.id) ? 'i-lucide-square-check' : 'i-lucide-square'" aria-hidden="true" />
          <span v-if="model.includes(item.id)" class="sr-only">已选择</span>{{ item.label }}
        </span>
        <span v-else>{{ item.label }}</span>
      </template>
    </UTree>
    <p v-else class="tree-selection">没有可查看的库位。</p>
  </div>
</template>

<style scoped>
.browse-place-tree { min-width: 0; display: grid; gap: .4rem; }
.tree-selection { color: var(--secondary); font-size: var(--text-small); }
.tree-choice { display: flex; align-items: center; gap: .35rem; overflow-wrap: anywhere; }
.browse-place-tree :deep([role='treeitem'] > [data-slot='link']) { min-height: var(--filter-row-height); }
@media (max-width: 599px), (pointer: coarse) {
  .browse-place-tree :deep([role='treeitem'] > [data-slot='link']) { min-height: var(--touch-size); }
}
</style>
