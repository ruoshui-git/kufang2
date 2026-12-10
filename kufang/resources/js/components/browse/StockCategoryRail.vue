<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import type { TreeItem } from '@nuxt/ui'
import { ApiError, api } from '../../api'
import { requireLogin } from '../../privacy'
import { reportPath } from '../../reportBrowse'
import type { Category, PageRows } from '../../wire'

type CategoryNode = TreeItem & { id: string; category: Category; children?: CategoryNode[] }

const props = defineProps<{ selected: string[] }>()
const emit = defineEmits<{ change: [ids: string[], category: Category] }>()
const collapsed = ref(false)
const q = ref('')
const rows = ref<Category[]>([])
const busy = ref(false)
const next = ref<string | null>(null)
const failure = ref(false)
const request = new AbortController()

const nodes = computed(() => {
  const byParent = new Map<string | null, Category[]>()
  const ids = new Set(rows.value.map(row => row.id))
  for (const row of rows.value) {
    const parent = row.parentId && ids.has(row.parentId) ? row.parentId : null
    const siblings = byParent.get(parent) ?? []
    siblings.push(row)
    byParent.set(parent, siblings)
  }
  const term = q.value.trim().normalize('NFKC').toLocaleLowerCase()
  function build(parent: string | null): CategoryNode[] {
    return (byParent.get(parent) ?? []).flatMap(category => {
      const children = build(category.id)
      const match = category.label.normalize('NFKC').toLocaleLowerCase().includes(term)
      return match || children.length ? [{ id: category.id, label: category.label, category, children: children.length ? children : undefined }] : []
    })
  }
  return build(null)
})
const selected = computed(() => new Set(props.selected))

async function load(more = false) {
  if (busy.value) return
  busy.value = true
  failure.value = false
  try {
    const result = await api<PageRows<Category>>(reportPath('/catalog/categories', { cursor: more ? next.value : null, limit: 100 }), { signal: request.signal })
    if (request.signal.aborted) return
    rows.value = more ? [...rows.value, ...result.rows] : result.rows
    next.value = result.nextCursor
  } catch (error) {
    if (request.signal.aborted) return
    if (error instanceof ApiError && error.status === 401) requireLogin()
    if (error instanceof ApiError && [403, 404].includes(error.status)) rows.value = []
    failure.value = true
  } finally {
    busy.value = false
  }
}

function toggle(item: CategoryNode) {
  const ids = selected.value.has(item.id) ? props.selected.filter(id => id !== item.id) : [...props.selected, item.id]
  if (ids.length <= 20) emit('change', ids, item.category)
}

onMounted(() => void load())
onBeforeUnmount(() => request.abort())
</script>

<template>
  <UDashboardSidebar id="stock-category-rail" v-model:collapsed="collapsed" collapsible :toggle="false"
    :ui="{ root: 'stock-category-rail min-h-0 min-w-0 w-full border-0', body: 'gap-0 p-0 overflow-visible' }">
    <UCollapsible :open="!collapsed" @update:open="collapsed = !$event">
      <UButton v-if="!collapsed" class="stock-rail-trigger" type="button" color="neutral" variant="ghost"
        trailing-icon="i-lucide-panel-left-close">筛选库存</UButton>
      <UButton v-else type="button" color="neutral" variant="ghost"
        icon="i-lucide-panel-left-open" aria-label="展开库存筛选" />
      <template #content>
        <section aria-label="物品类别" class="stock-categories">
          <h2>物品类别</h2>
          <UInput v-model="q" type="search" aria-label="搜索类别" placeholder="搜索类别" icon="i-lucide-search" class="w-full" />
          <UTree v-if="nodes.length" :items="nodes" :get-key="item => item.id" :as="{ root: 'ul', link: 'div' }"
            aria-label="物品类别" :ui="{ link: 'items-center gap-2 py-1', listWithChildren: 'gap-0' }"
            @select="(event, item) => { event.preventDefault(); toggle(item) }">
            <template #item-leading="{ item }">
              <UCheckbox :model-value="selected.has(item.id)" :aria-label="item.label"
                @click.stop @update:model-value="toggle(item)" />
            </template>
          </UTree>
          <p v-else-if="busy" role="status">正在加载类别…</p>
          <UButton v-if="failure" type="button" color="neutral" variant="outline" @click="load()">重试加载类别</UButton>
          <UButton v-else-if="next" type="button" color="neutral" variant="ghost" :loading="busy" @click="load(true)">加载更多类别</UButton>
        </section>
      </template>
    </UCollapsible>
  </UDashboardSidebar>
</template>

<style scoped>
.stock-category-rail { align-self: start; position: sticky; top: calc(var(--operator-header-height) + 5rem); }
.stock-rail-trigger { width: 100%; justify-content: space-between; font-weight: 650; }
.stock-categories { display: grid; gap: .65rem; padding: .55rem .4rem 0; max-height: 62dvh; overflow: auto; }
.stock-categories h2 { font-size: var(--text-label); }
</style>
