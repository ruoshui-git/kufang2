<script setup lang="ts">
import { computed, onMounted, reactive, ref, useId } from 'vue'
import FieldInput from './FieldInput.vue'
import { textList } from '../admin'
import { useCategories, type CategorySource } from '../categories'
import CategoryField from './categories/CategoryField.vue'
import { errorMessage, useCommand } from '../api'
import type { CatalogItem, CatalogOptions, Session } from '../wire'

const props = defineProps<{
  session: Session
  options: CatalogOptions
  categorySource?: CategorySource
  item?: CatalogItem
  disabled?: boolean
  beginCreate?: () => { apply: (item: CatalogItem) => void; finish: () => void } | undefined
}>()
const emit = defineEmits<{ saved: [item: CatalogItem] }>()
const { busy, error, submit } = useCommand(() => props.session)
const id = props.item?.id ?? crypto.randomUUID()
const prefix = useId()
const field = (name: string) => `${prefix}-${name}`
const form = reactive({
  code: props.item?.code ?? '',
  name: props.item?.name ?? '',
  description: props.item?.description ?? '',
  category: props.item?.category ?? null,
  categoryId: props.item?.categoryId ?? null,
  variant: props.item?.variant ?? '',
  baseUnit: props.item?.baseUnit ?? '',
  tracking: props.item?.tracking ?? 'none',
  isSet: props.item?.isSet ?? false,
  compositionNote: props.item?.compositionNote ?? '',
  retired: props.item?.retired ?? false,
})
const localCategories = useCategories()
const categories = props.categorySource ?? localCategories
onMounted(() => { if (form.categoryId) void categories.load() })
const aliases = ref(props.item?.aliases.join('\n') ?? '')
let nextKey = 0
const conversions = ref((props.item?.conversions ?? []).map(row => ({ ...row, key: nextKey++ })))
const conversionUnits = computed(() => {
  const category = props.options.units.find(unit => unit.code === form.baseUnit)?.categoryCode
  return props.options.units.filter(unit => unit.code !== form.baseUnit && (unit.categoryCode === category
    || conversions.value.some(row => row.entryUnit === unit.code)))
})
const labels = { '/code': '物品编码', '/name': '物品名称', '/baseUnit': '基本单位', '/categoryId': '分类', '/aliases': '旧编码和别名' }

async function save() {
  if (props.disabled || busy.value) return
  const data = {
    ...form,
    variant: form.variant || null,
    compositionNote: form.compositionNote || null,
    aliases: textList(aliases.value),
    conversions: conversions.value.map(({ entryUnit, factor }) => ({ entryUnit, factor })),
  }
  if (props.item) {
    const updated = await submit<CatalogItem>(`/items/${id}`, { ...data, expectedVersion: props.item.version }, 'PUT')
    if (updated) emit('saved', updated)
  } else {
    const { retired, ...creation } = data
    if (retired) return
    const binding = props.beginCreate?.()
    if (props.beginCreate && !binding) return
    try {
      const created = await submit<CatalogItem>('/items', { id, ...creation })
      if (created && binding) binding.apply(created)
      else if (created) emit('saved', created)
    } finally {
      binding?.finish()
    }
  }
}
</script>

<template>
  <form class="panel stack" :aria-label="item ? '编辑物品' : '新建物品'" @submit.prevent="save">
    <fieldset class="stack" :disabled="disabled || busy">
      <legend>{{ item ? '物品资料' : '新建物品' }}</legend>
      <div class="fields">
        <FieldInput :id="field('code')" v-model="form.code" label="物品编码" required />
        <FieldInput :id="field('name')" v-model="form.name" label="物品名称" required />
        <div class="field">
          <span>分类</span>
          <CategoryField v-model="form.categoryId" :source="categories" :fallback="options.categories" mode="assign" :disabled="disabled || busy" />
          <small>物品归入所选分类。</small>
          <small v-if="form.category">旧分类：{{ form.category }}</small>
        </div>
        <div class="field">
          <label :for="field('unit')">基本单位</label>
          <select :id="field('unit')" v-model="form.baseUnit" class="touch" required>
            <option disabled value="">请选择</option>
            <option v-for="unit in options.units" :key="unit.code" :value="unit.code">{{ unit.label }} · {{ unit.code }}</option>
          </select>
        </div>
        <div class="field">
          <label :for="field('tracking')">跟踪方式</label>
          <select :id="field('tracking')" v-model="form.tracking" class="touch">
            <option value="none">按数量</option><option value="lot">按批次</option><option value="serial">按单件</option>
          </select>
        </div>
        <FieldInput :id="field('variant')" v-model="form.variant" label="规格" />
      </div>
      <div class="field">
        <label :for="field('description')">描述</label>
        <textarea :id="field('description')" v-model="form.description" rows="2" class="admin-textarea" />
      </div>
      <div class="field">
        <label :for="field('aliases')">旧编码和别名（每行一个）</label>
        <textarea :id="field('aliases')" v-model="aliases" rows="2" class="admin-textarea" />
      </div>
      <label class="place-choice touch"><input v-model="form.isSet" type="checkbox" /> 套装</label>
      <FieldInput v-if="form.isSet || form.compositionNote" :id="field('composition')" v-model="form.compositionNote" label="组成说明" />
      <fieldset class="stack">
        <legend>单位换算</legend>
        <div v-for="(conversion, index) in conversions" :key="conversion.key" class="fields">
          <div class="field">
            <label :for="field(`entry-${conversion.key}`)">录入单位</label>
            <select :id="field(`entry-${conversion.key}`)" v-model="conversion.entryUnit" class="touch" required>
              <option disabled value="">请选择</option>
              <option v-for="unit in conversionUnits" :key="unit.code" :value="unit.code">{{ unit.label }} · {{ unit.code }}</option>
            </select>
          </div>
          <FieldInput :id="field(`factor-${conversion.key}`)" v-model="conversion.factor" label="换算为基本单位的倍数" inputmode="decimal" required />
          <UButton class="touch self-end w-fit" color="neutral" variant="outline" type="button" @click="conversions.splice(index, 1)">移除此换算</UButton>
        </div>
        <UButton type="button" class="touch w-fit" color="neutral" variant="outline" :disabled="!form.baseUnit"
          @click="conversions.push({ entryUnit: '', factor: '1', key: nextKey++ })">添加换算</UButton>
      </fieldset>
      <label v-if="item" class="place-choice touch"><input v-model="form.retired" type="checkbox" /> 停用物品</label>
      <p v-if="error" ref="errorSummary" tabindex="-1" class="error" role="alert">{{ errorMessage(error, labels) }}</p>
      <UButton class="touch w-fit" type="submit" :disabled="busy">{{ item ? '保存物品' : '创建物品' }}</UButton>
    </fieldset>
  </form>
</template>
