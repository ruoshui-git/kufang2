<script setup lang="ts">
import AdminShell from '../components/AdminShell.vue'
import ItemForm from '../components/ItemForm.vue'
import ItemTrace from '../components/ItemTrace.vue'
import BarcodeForm from '../components/BarcodeForm.vue'
import { adminSections, categoryName } from '../admin'
import { errorMessage, useCommand } from '../api'
import type { CatalogItem, CatalogOptions, Session } from '../wire'

const props = defineProps<{ session: Session; data: CatalogItem; catalogOptions: CatalogOptions; writable: boolean }>()
const { busy, error, submit } = useCommand(() => props.session)
function reload() { location.reload() }
async function remove() {
  if (!window.confirm(`删除物品“${props.data.name}”？`)) return
  const result = await submit(`/items/${props.data.id}`, { expectedVersion: props.data.version }, 'DELETE')
  if (result) location.assign(adminSections.catalog.href)
}
</script>

<template>
  <AdminShell :title="data.name" :session="session" :parent="adminSections.catalog">
    <dl class="panel details">
      <dt>编码</dt><dd>{{ data.code }}</dd>
      <dt>打印编码</dt><dd>{{ data.printCode }}</dd>
      <dt>分类</dt><dd>{{ catalogOptions.categories.find(row => row.id === data.categoryId) ? categoryName(catalogOptions.categories.find(row => row.id === data.categoryId)!, catalogOptions.categories) : data.category ?? '未分类' }}</dd>
      <dt>状态</dt><dd>{{ data.retired ? '已停用' : '使用中' }}</dd>
      <template v-if="!writable">
        <dt>基本单位</dt><dd>{{ catalogOptions.units.find(unit => unit.code === data.baseUnit)?.label ?? data.baseUnit }}</dd>
        <dt v-if="data.description">描述</dt><dd v-if="data.description" class="verbatim">{{ data.description }}</dd>
      </template>
    </dl>
    <a :href="`/items/${data.id}/media`" class="text-link touch">图片与附件</a>
    <template v-if="writable">
      <ItemForm :session="session" :options="catalogOptions" :item="data" @saved="reload" />
      <BarcodeForm :session="session" kind="item" :id="data.id" :barcodes="data.barcodes" />
      <p v-if="error" ref="errorSummary" class="error" tabindex="-1" role="alert">{{ errorMessage(error) }}</p>
      <UButton class="touch" type="button" color="error" variant="outline" :disabled="busy" @click="remove">删除物品</UButton>
    </template>
    <a v-if="data.tracking !== 'none'" href="#trace-heading" class="text-link touch">{{ data.tracking === 'lot' ? '查找批次' : '查找单件' }}</a>
    <ItemTrace v-if="data.tracking !== 'none'" :session="session" :item="data" :writable="writable" />
  </AdminShell>
</template>
