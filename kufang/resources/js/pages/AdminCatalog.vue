<script setup lang="ts">
import { ref } from 'vue'
import type { TableColumn } from '@nuxt/ui'
import AdminShell from '../components/AdminShell.vue'
import CatalogStructure from '../components/CatalogStructure.vue'
import ItemForm from '../components/ItemForm.vue'
import OperatorUnitList from '../components/OperatorUnitList.vue'
import FieldInput from '../components/FieldInput.vue'
import { categoryName, queryPath } from '../admin'
import type { CatalogItem, CatalogOptions, PageRows, Session } from '../wire'

const { writable } = defineProps<{ session: Session; data: PageRows<CatalogItem>; catalogOptions: CatalogOptions; writable: boolean }>()
const path = '/admin/catalog'
const query = new URLSearchParams(location.search)
const original = {
  q: query.get('q'), categoryId: query.get('categoryId'), uncategorized: query.get('uncategorized'),
  includeRetired: query.get('includeRetired'),
}
const q = ref(original.q ?? '')
const category = ref(original.uncategorized === 'true' ? 'uncategorized' : original.categoryId ?? '')
const inactive = ref(original.includeRetired === 'true')
const creating = ref(writable && location.hash === '#new-item')
const unitPath = ref('/operator/units')
function filter() {
  location.assign(queryPath(path, { q: q.value, categoryId: category.value === 'uncategorized' ? null : category.value,
    uncategorized: category.value === 'uncategorized' || null, includeRetired: inactive.value || null }))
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
    <CatalogStructure :session="session" :options="catalogOptions" :writable="writable" />
    <UModal title="计量单位" description="查看当前目录中引用每个单位的物品数。">
      <UButton type="button" variant="outline" color="neutral">查看计量单位</UButton>
      <template #body>
        <OperatorUnitList :key="unitPath" :path="unitPath" :categories="catalogOptions.unitCategories" @filter="unitPath = $event" />
      </template>
    </UModal>
    <UButton v-if="writable" class="touch" type="button" :aria-expanded="creating" @click="creating = !creating">{{ creating ? '关闭新建物品' : '新建物品' }}</UButton>
    <div v-if="creating" id="new-item">
      <ItemForm :session="session" :options="catalogOptions" @saved="openItem" />
    </div>
    <form class="panel stack" aria-label="筛选物品目录" @submit.prevent="filter">
      <div class="fields">
        <FieldInput id="catalog-q" v-model="q" label="物品名称或编码" type="search" />
        <div class="field">
          <label for="category-filter">分类</label>
          <select id="category-filter" v-model="category" class="touch">
            <option value="">全部分类</option><option value="uncategorized">未分类</option>
            <option v-for="row in catalogOptions.categories" :key="row.id" :value="row.id">{{ categoryName(row, catalogOptions.categories) }}</option>
          </select>
        </div>
      </div>
      <div class="actions">
        <label class="place-choice touch"><input v-model="inactive" type="checkbox" /> 包含停用物品</label>
        <UButton type="submit" class="touch">筛选</UButton>
      </div>
    </form>
    <UTable v-if="data.rows.length" :data="data.rows" :columns="columns" caption="物品目录">
      <template #name-cell="{ row: { original: item } }">
        <ULink :to="`${path}/items/${item.id}`" external class="text-primary">{{ item.name }}</ULink>
      </template>
      <template #baseUnit-cell="{ row }">
        {{ catalogOptions.units.find(unit => unit.code === row.original.baseUnit)?.label ?? row.original.baseUnit }}
      </template>
      <template #state-cell="{ row }">
        <UBadge :color="row.original.retired ? 'neutral' : 'primary'" variant="soft">{{ row.original.retired ? '已停用' : '在用' }}</UBadge>
      </template>
    </UTable>
    <UEmpty v-else icon="i-lucide-package" title="没有符合条件的物品" />
    <a v-if="data.nextCursor" class="text-link touch" :href="queryPath(path, { ...original, cursor: data.nextCursor })">下一页</a>
  </AdminShell>
</template>
