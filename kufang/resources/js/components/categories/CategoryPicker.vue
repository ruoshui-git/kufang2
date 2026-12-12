<script setup lang="ts">
import type { TreeItem } from '@nuxt/ui'
import { computed, onMounted, ref, useId, watch } from 'vue'
import { categoryForest, topCategory, uncategorized, type CategorySource } from '../../categories'
import type { OperatorCategory } from '../../wire'
import CategoryChips from './CategoryChips.vue'

type CategoryNode = TreeItem & {
  id: string; label: string; path: string; category?: OperatorCategory; children?: CategoryNode[]
}

const props = withDefaults(defineProps<{
  source: CategorySource; mode?: 'filter' | 'subtree' | 'assign' | 'parent' | 'manage'
  exclude?: string; chips?: boolean; disabled?: boolean
}>(), { mode: 'filter', chips: true })
const selected = defineModel<string[]>({ required: true })
const query = ref('')
const inclusionId = useId()
const expanded = ref<string[]>([])
const searchExpanded = ref<string[]>([])
const normal = (text: string) => text.normalize('NFKC').toLocaleLowerCase()
const term = computed(() => normal(query.value.trim()))
const forest = computed(() => categoryForest(props.source.rows.value))
const choices = computed(() => new Set(forest.value.roots(selected.value)))
const includesDescendants = computed(() => props.mode === 'filter' || props.mode === 'subtree')
const included = (id: string) => includesDescendants.value && forest.value.ancestors(id).some(row => choices.value.has(row.id))
const limitReached = computed(() => [...choices.value].filter(id => id !== uncategorized).length >= 20)
const special = computed(() => props.mode === 'manage' ? null : props.mode === 'parent' ? topCategory : uncategorized)
const nodes = computed(() => {
  const assignment = props.mode === 'assign' || props.mode === 'parent'
  const rows = props.source.rows.value.filter(row => (!assignment || !row.archived)
    && (!props.exclude || row.id !== props.exclude && !forest.value.ancestors(row.id).some(parent => parent.id === props.exclude)))
  const ids = new Set(rows.map(row => row.id))
  const byParent = new Map<string | null, OperatorCategory[]>()
  for (const row of rows) {
    const parent = row.parentId && ids.has(row.parentId) ? row.parentId : null
    const siblings = byParent.get(parent) ?? []
    siblings.push(row)
    byParent.set(parent, siblings)
  }
  function build(parent: string | null): CategoryNode[] {
    return (byParent.get(parent) ?? []).flatMap(category => {
      const children = build(category.id)
      const path = forest.value.path(category.id)
      return normal(path).includes(term.value) || children.length
        ? [{ id: category.id, label: category.label, path, category, children: children.length ? children : undefined }]
        : []
    })
  }
  return build(null)
})
function findNode(items: CategoryNode[], id: string | undefined): CategoryNode | undefined {
  for (const item of items) {
    if (item.id === id) return item
    const child = item.children && findNode(item.children, id)
    if (child) return child
  }
}

const tree = computed(() => special.value
  ? [{ id: special.value, label: forest.value.path(special.value), path: forest.value.path(special.value) }, ...nodes.value]
  : nodes.value)
const activeExpanded = computed({
  get: () => term.value ? searchExpanded.value : expanded.value,
  set: (value: string[]) => { if (term.value) searchExpanded.value = value; else expanded.value = value },
})
function branchIds(items: CategoryNode[]): string[] {
  return items.flatMap(item => item.children ? [item.id, ...branchIds(item.children)] : [])
}
watch(nodes, value => { if (term.value) searchExpanded.value = branchIds(value) })
watch([selected, forest], () => {
  const paths = selected.value.flatMap(id => forest.value.ancestors(id).map(parent => parent.id))
  const subtrees = includesDescendants.value
    ? branchIds(nodes.value).filter(id => choices.value.has(id) || included(id))
    : []
  expanded.value = [...new Set([...expanded.value, ...paths, ...subtrees])]
}, { immediate: true })

function choose(id: string) {
  if (props.disabled || included(id)) return
  if (props.mode !== 'filter') {
    selected.value = [id]
    return
  }
  const next = new Set(choices.value)
  if (!next.delete(id)) next.add(id)
  const roots = forest.value.roots([...next])
  if (roots.filter(value => value !== uncategorized).length <= 20) selected.value = roots
}

function selectFromTree(event: Event, item: CategoryNode) {
  event.preventDefault()
  choose(item.id)
}

function toggleFromTree(event: Event) {
  if ((event as CustomEvent<{ originalEvent?: Event }>).detail?.originalEvent?.type === 'click') event.preventDefault()
}

onMounted(() => void props.source.load())
</script>

<template>
  <section class="category-picker" aria-label="物品分类">
    <UInput v-model="query" type="search" aria-label="搜索分类" placeholder="搜索分类或路径" icon="i-lucide-search"
      class="w-full" :disabled="source.status.value === 'denied' || disabled" @keydown.enter.prevent />
    <CategoryChips v-if="chips && (mode === 'filter' || mode === 'subtree')" :selected="selected"
      :rows="source.rows.value" clear @change="selected = $event" />
    <p v-if="source.status.value === 'loading'" role="status">正在加载分类…</p>
    <p v-else-if="source.status.value === 'denied'" role="status">当前账号无法查看分类目录。</p>
    <div v-else-if="source.status.value === 'error'" class="actions">
      <p role="status">分类加载失败。</p>
      <UButton class="touch" type="button" color="neutral" variant="outline" @click="source.load()">重试</UButton>
    </div>
    <UTree v-if="tree.length" v-model:expanded="activeExpanded" :items="tree" :get-key="(item: CategoryNode) => item.id"
      :model-value="mode === 'filter' ? undefined : findNode(tree, selected[0])"
      :as="{ root: 'ul', link: 'div' }" aria-label="分类树"
      :ui="{ link: 'min-w-0 gap-0.5 py-0 ps-0 cursor-default', listWithChildren: 'ms-2 gap-0', root: 'min-w-0' }"
      @select="selectFromTree" @toggle="toggleFromTree">
      <template #item="{ item, expanded: open, handleToggle }">
        <div class="category-row">
          <UButton v-if="item.children?.length" class="touch category-expand" :icon="open ? 'i-lucide-chevron-down' : 'i-lucide-chevron-right'"
            type="button" color="neutral" variant="ghost" :aria-label="`${open ? '收起' : '展开'} ${item.path}`"
            :aria-expanded="open" :disabled="disabled" @click.stop="handleToggle()" />
          <div v-else class="category-indent" />
          <div class="category-option">
            <UCheckbox v-if="mode === 'filter'" :model-value="choices.has(item.id) || included(item.id)"
              :disabled="included(item.id) || disabled" :aria-label="item.path"
              :label="term ? item.path : item.label"
              :aria-describedby="included(item.id) ? `${inclusionId}-${item.id}` : undefined"
              @click.stop @update:model-value="choose(item.id)" />
            <UButton v-else type="button" class="touch category-choice" :aria-pressed="selected[0] === item.id || included(item.id)" :aria-label="item.path"
              :disabled="disabled || included(item.id)" :icon="selected[0] === item.id || included(item.id) ? 'i-lucide-check' : undefined"
              :color="selected[0] === item.id ? 'primary' : 'neutral'" variant="ghost" @click.stop="choose(item.id)">
              {{ term ? item.path : item.label }}
            </UButton>
            <span v-if="included(item.id)" :id="`${inclusionId}-${item.id}`" class="category-inclusion">已包含子分类</span>
            <UBadge v-if="item.category?.archived" color="neutral" variant="outline">已归档</UBadge>
            <span v-if="mode === 'manage' && item.category" class="text-muted tabular-nums">直属 {{ item.category.itemCount }} 种</span>
          </div>
        </div>
      </template>
    </UTree>
    <p v-if="!nodes.length && source.status.value === 'ready'" role="status">{{ term ? '没有匹配的分类。' : '暂无分类。' }}</p>
    <p v-if="mode === 'filter' && limitReached" role="status">最多选择 20 个独立分类。</p>
  </section>
</template>

<style scoped>
.category-picker { display: grid; gap: .4rem; min-width: 0; }
.category-picker :deep(input[type=search]) { font-size: max(16px, var(--text-label)); }
.category-row { display: flex; align-items: start; gap: .15rem; width: 100%; min-width: 0; }
.category-expand, .category-indent { width: var(--touch-size); flex: 0 0 auto; justify-content: center; }
.category-option { display: flex; flex: 1; flex-wrap: wrap; align-items: center; gap: .2rem .45rem; min-width: 0; padding-block: .2rem; }
.category-choice { min-width: 0; text-align: start; white-space: normal; overflow-wrap: anywhere; }
.category-option :deep([data-slot="root"]) { align-items: center; min-height: var(--touch-size); }
.category-option :deep(label) { overflow-wrap: anywhere; }
.category-inclusion { color: var(--secondary); font-size: var(--text-small); }
</style>
