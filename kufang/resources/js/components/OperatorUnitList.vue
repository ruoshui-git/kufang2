<script setup lang="ts">
import type { TableColumn } from '@nuxt/ui'
import { computed, ref } from 'vue'
import AdminSearch from './AdminSearch.vue'
import { reportPath } from '../reportBrowse'
import { usePrivatePages } from '../privatePages'
import type { CatalogUnit, UnitCategory } from '../wire'

type UnitUsage = CatalogUnit & { usageCount: string }
const props = defineProps<{ categories: UnitCategory[]; path?: string }>()
const { rows, next, busy, failed, load } = usePrivatePages<UnitUsage>(props.path ?? '/operator/units')
const initial = new URL(props.path ?? '/operator/units', window.location.origin).searchParams
const applied = { categoryId: initial.get('categoryId') ?? '', wholeNumber: initial.get('wholeNumber') ?? '' }
const search = ref(initial.get('q') ?? '')
const category = ref(applied.categoryId)
const precision = ref(applied.wholeNumber)
const categories = computed(() => [{ label: '全部类别', value: '' },
  ...props.categories.map(row => ({ label: row.label, value: row.code }))])
const formats = [{ label: '全部', value: '' }, { label: '仅整数', value: 'true' }, { label: '支持小数', value: 'false' }]
const chips = computed(() => [
  ...(applied.categoryId ? [{ key: 'categoryId', label: '单位类别',
    text: categories.value.find(option => option.value === applied.categoryId)?.label ?? '单位类别' }] : []),
  ...(applied.wholeNumber ? [{ key: 'wholeNumber', label: '数字格式',
    text: formats.find(option => option.value === applied.wholeNumber)?.label ?? '数字格式' }] : []),
])
const emit = defineEmits<{ filter: [path: string] }>()
function filter(selectors = applied) {
  emit('filter', reportPath('/operator/units', { ...selectors, q: search.value.trim() || null }))
}
const columns: TableColumn<UnitUsage>[] = [
  { accessorKey: 'label', header: '单位名称' },
  { accessorKey: 'code', header: '编码' },
  { id: 'categoryCode', header: '类别' },
  { accessorKey: 'scale', header: '小数位', meta: { class: { th: 'text-end', td: 'text-end tabular-nums' } } },
  { accessorKey: 'usageCount', header: '物品数', meta: { class: { th: 'text-end', td: 'text-end tabular-nums' } } },
]
</script>

<template>
  <AdminSearch v-model="search" label="搜索计量单位" :chips="chips" class="mb-3"
    @submit="filter()" @apply="filter({ categoryId: category, wholeNumber: precision })"
    @remove="key => filter({ ...applied, [key]: '' })"
    @open-filters="category = applied.categoryId; precision = applied.wholeNumber">
    <template #filters>
      <UFormField label="单位类别">
        <USelectMenu v-model="category" :items="categories" value-key="value" class="w-full" />
      </UFormField>
      <UFormField label="数字格式">
        <USelectMenu v-model="precision" :items="formats" value-key="value" :search-input="false" class="w-full" />
      </UFormField>
    </template>
  </AdminSearch>
  <USkeleton v-if="busy && !rows.length" role="status" aria-label="正在加载单位" class="h-10 w-full" />
  <UTable v-if="rows.length" :data="rows" :columns="columns" caption="计量单位使用情况" class="table-scroll"
    role="region" aria-label="计量单位使用情况" tabindex="0"
    :ui="{ th: 'whitespace-nowrap', td: 'whitespace-normal' }">
    <template #categoryCode-cell="{ row }">
      {{ categories.find(category => category.value === row.original.categoryCode)?.label ?? row.original.categoryCode }}
    </template>
  </UTable>
  <UEmpty v-if="!busy && !failed && !rows.length" icon="i-lucide-list" title="没有可查看的计量单位" />
  <UAlert v-if="failed" color="error" variant="soft" title="无法加载计量单位" role="alert" />
  <UButton v-if="next || failed" type="button" color="neutral" variant="outline" class="mt-2" :loading="busy" @click="load">
    {{ failed ? '重试' : '加载更多' }}
  </UButton>
</template>
