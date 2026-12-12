<script setup lang="ts">
import OverlayMenuScope from '../components/OverlayMenuScope.vue'
import { computed, onMounted, ref } from 'vue'
import type { TableColumn } from '@nuxt/ui'
import AdminSearch from '../components/AdminSearch.vue'
import AdminShell from '../components/AdminShell.vue'
import BrowseCover from '../components/browse/BrowseCover.vue'
import type { Cover } from '../components/browse/stockRegistry'
import CatalogStructure from '../components/CatalogStructure.vue'
import ItemForm from '../components/ItemForm.vue'
import OperatorUnitList from '../components/OperatorUnitList.vue'
import { queryPath } from '../admin'
import { categoryForest, uncategorized, useCategories } from '../categories'
import CategoryManagement from '../components/categories/CategoryManagement.vue'
import CategoryPicker from '../components/categories/CategoryPicker.vue'
import type { CatalogItem, CatalogOptions, PageRows, Session } from '../wire'

const { writable, catalogOptions } = defineProps<{
  session: Session; data: PageRows<CatalogItem>; catalogOptions: CatalogOptions; writable: boolean
  thumbnails?: Record<string, Cover | null>
}>()
const path = '/admin/catalog'
const query = new URLSearchParams(location.search)
const original = {
  q: query.get('q'), categoryId: query.get('categoryId'), uncategorized: query.get('uncategorized'),
  includeRetired: query.get('includeRetired'),
}
const q = ref(original.q ?? '')
const appliedCategory = original.uncategorized === 'true' ? uncategorized : original.categoryId
const category = ref<string[]>(appliedCategory ? [appliedCategory] : [])
const categorySource = useCategories()
const inactive = ref(original.includeRetired === 'true')
const categoryPath = computed(() => categoryForest(categorySource.rows.value.length ? categorySource.rows.value : catalogOptions.categories))
const chips = computed(() => [
  ...(appliedCategory ? [{ key: 'category', label: `分类 ${categoryPath.value.path(appliedCategory)}`,
    text: categoryPath.value.path(appliedCategory) }] : []),
  ...(original.includeRetired === 'true' ? [{ key: 'retired', label: '停用物品筛选', text: '包含停用物品' }] : []),
])
onMounted(() => { if (appliedCategory) void categorySource.load() })
const creating = ref(writable && location.hash === '#new-item')
const unitPath = ref('/operator/units')
function search() {
  location.assign(queryPath(path, { ...original, q: q.value }))
}
function filter() {
  const id = category.value[0]
  location.assign(queryPath(path, { q: q.value, categoryId: id === uncategorized ? null : id ?? null,
    uncategorized: id === uncategorized || null, includeRetired: inactive.value || null }))
}
function removeFilter(key: string) {
  location.assign(queryPath(path, key === 'category'
    ? { ...original, q: q.value, categoryId: null, uncategorized: null }
    : { ...original, q: q.value, includeRetired: null }))
}
function openItem(item: CatalogItem) {
  location.assign(`${path}/items/${item.id}`)
}
const columns: TableColumn<CatalogItem>[] = [
  { id: 'name', header: '物品名称' },
  { accessorKey: 'code', header: '物品编号' },
  { accessorKey: 'baseUnit', header: '基本单位' },
  { id: 'state', header: '状态' },
]
</script>

<template>
  <AdminShell title="物品目录" :session="session">
    <template #actions>
      <UModal title="计量单位" description="查看当前目录中引用每个单位的物品数。">
        <UButton class="touch" type="button" variant="outline" color="neutral">查看计量单位</UButton>
        <template #body>
          <OverlayMenuScope>
            <OperatorUnitList :key="unitPath" :path="unitPath" :categories="catalogOptions.unitCategories" @filter="unitPath = $event" />
          </OverlayMenuScope>
        </template>
      </UModal>
      <UButton v-if="writable" class="touch" type="button" icon="i-lucide-plus" aria-controls="new-item"
        :aria-expanded="creating" @click="creating = !creating">{{ creating ? '关闭新建物品' : '新建物品' }}</UButton>
    </template>
    <AdminSearch v-model="q" label="物品名称或编码" :chips="chips" @submit="search"
      @open-filters="category = appliedCategory ? [appliedCategory] : []; inactive = original.includeRetired === 'true'" @apply="filter" @remove="removeFilter">
      <template #filters>
        <CategoryPicker v-model="category" :source="categorySource" mode="subtree" />
        <UCheckbox v-model="inactive" label="包含停用物品" />
      </template>
    </AdminSearch>
    <CategoryManagement :session="session" :source="categorySource" :writable="writable" />
    <CatalogStructure :session="session" :options="catalogOptions" :writable="writable" />
    <div v-if="creating" id="new-item">
      <ItemForm :session="session" :options="catalogOptions" :category-source="categorySource" @saved="openItem" />
    </div>
    <UTable v-if="data.rows.length" :data="data.rows" :columns="columns" caption="物品目录" class="table-scroll"
      :ui="{ th: 'whitespace-nowrap', td: 'whitespace-normal table-cell-middle' }">
      <template #name-cell="{ row: { original: item } }">
        <div class="flex min-w-32 items-center gap-2">
          <BrowseCover v-if="thumbnails?.[item.id]" :cover="thumbnails[item.id]" :name="item.name" class="shrink-0" />
          <ULink :to="`${path}/items/${item.id}`" external class="text-link touch break-anywhere">{{ item.name }}</ULink>
        </div>
      </template>
      <template #baseUnit-cell="{ row }">
        {{ catalogOptions.units.find(unit => unit.code === row.original.baseUnit)?.label ?? row.original.baseUnit }}
      </template>
      <template #state-cell="{ row }">
        <UBadge :color="row.original.retired ? 'neutral' : 'primary'" variant="soft">{{ row.original.retired ? '已停用' : '在用' }}</UBadge>
      </template>
    </UTable>
    <UEmpty v-else icon="i-lucide-package" title="没有符合条件的物品" />
    <UButton v-if="data.nextCursor" :to="queryPath(path, { ...original, cursor: data.nextCursor })"
      external color="neutral" variant="outline" class="touch">下一页</UButton>
  </AdminShell>
</template>
