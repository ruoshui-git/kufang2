<script setup lang="ts">
import type { TableColumn } from '@nuxt/ui'
import { computed, ref } from 'vue'
import { reportPath } from '../reportBrowse'
import { usePrivatePages } from '../privatePages'
import type { CatalogUnit, UnitCategory } from '../wire'

type UnitUsage = CatalogUnit & { usageCount: string }
const props = defineProps<{ categories: UnitCategory[]; path?: string }>()
const { rows, next, busy, failed, load } = usePrivatePages<UnitUsage>(props.path ?? '/operator/units')
const initial = new URL(props.path ?? '/operator/units', window.location.origin).searchParams
const search = ref(initial.get('q') ?? '')
const category = ref(initial.get('categoryId') ?? '')
const precision = ref(initial.get('wholeNumber') ?? '')
const filters = computed(() => reportPath('/operator/units', {
  q: search.value.trim() || null, categoryId: category.value,
  wholeNumber: precision.value,
}))
const emit = defineEmits<{ filter: [path: string] }>()
const columns: TableColumn<UnitUsage>[] = [
  { accessorKey: 'label', header: '单位名称' },
  { accessorKey: 'code', header: '编码' },
  { id: 'categoryCode', header: '类别' },
  { accessorKey: 'scale', header: '小数位', meta: { class: { th: 'text-end', td: 'text-end tabular-nums' } } },
  { accessorKey: 'usageCount', header: '物品数', meta: { class: { th: 'text-end', td: 'text-end tabular-nums' } } },
]
</script>

<template>
  <form class="flex flex-wrap items-end gap-2 mb-3" @submit.prevent="emit('filter', filters)">
    <UFormField label="搜索计量单位"><UInput v-model="search" type="search" /></UFormField>
    <UFormField label="单位类别">
      <USelect v-model="category" value-key="value"
        :items="[{ label: '全部类别', value: '' }, ...categories.map(row => ({ label: row.label, value: row.code }))]" />
    </UFormField>
    <UFormField label="数字格式">
      <USelect v-model="precision" :items="[{ label: '全部', value: '' }, { label: '仅整数', value: 'true' }, { label: '支持小数', value: 'false' }]" />
    </UFormField>
    <UButton type="submit" variant="outline" color="neutral">应用筛选</UButton>
  </form>
  <USkeleton v-if="busy && !rows.length" role="status" aria-label="正在加载单位" class="h-10 w-full" />
  <UTable v-if="rows.length" :data="rows" :columns="columns" caption="计量单位使用情况">
    <template #categoryCode-cell="{ row }">
      {{ categories.find(category => category.code === row.original.categoryCode)?.label ?? row.original.categoryCode }}
    </template>
  </UTable>
  <UEmpty v-if="!busy && !failed && !rows.length" icon="i-lucide-list" title="没有可查看的计量单位" />
  <UAlert v-if="failed" color="error" variant="soft" title="无法加载计量单位" role="alert" />
  <UButton v-if="next || failed" type="button" color="neutral" variant="outline" class="mt-2" :loading="busy" @click="load">
    {{ failed ? '重试' : '加载更多' }}
  </UButton>
</template>
