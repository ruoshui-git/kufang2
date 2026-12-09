<script setup lang="ts">
import { computed, ref } from 'vue'
import FieldInput from './FieldInput.vue'
import { categoryName } from '../admin'
import { errorMessage, useCommand } from '../api'
import type { CatalogOptions, Session } from '../wire'

const props = defineProps<{ session: Session; options: CatalogOptions; writable: boolean }>()
const { busy, error, submit } = useCommand(() => props.session)
const mode = ref<'categories' | 'unit-categories' | 'units'>('categories')
const tabs = [
  { value: 'categories', label: '物品分类' },
  { value: 'unit-categories', label: '单位类别' },
  { value: 'units', label: '计量单位' },
]
const selected = ref('')
const label = ref('')
const parentId = ref<string | null>(null)
const code = ref('')
const categoryCode = ref('')
const scale = ref('0')
let id = crypto.randomUUID()
const category = computed(() => props.options.categories.find(row => row.id === selected.value))
const unitCategory = computed(() => props.options.unitCategories.find(row => row.code === selected.value))
const unit = computed(() => props.options.units.find(row => row.code === selected.value))
const choices = computed(() => mode.value === 'categories'
  ? props.options.categories.map(row => ({ value: row.id, label: categoryName(row, props.options.categories) }))
  : (mode.value === 'unit-categories' ? props.options.unitCategories : props.options.units)
      .map(row => ({ value: row.code, label: `${row.label} · ${row.code}` })))

function changeMode(value: string | number) {
  if (value !== 'categories' && value !== 'unit-categories' && value !== 'units') return
  mode.value = value
  selected.value = ''
  select()
}

function select() {
  id = crypto.randomUUID()
  if (mode.value === 'categories') {
    label.value = category.value?.label ?? ''
    parentId.value = category.value?.parentId ?? null
  } else {
    const current = mode.value === 'units' ? unit.value : unitCategory.value
    label.value = current?.label ?? ''
    code.value = current?.code ?? ''
    categoryCode.value = unit.value?.categoryCode ?? ''
    scale.value = String(unit.value?.scale ?? 0)
  }
}

async function save() {
  const path = `/catalog/${mode.value}`
  if (mode.value === 'categories') {
    const fields = { parentId: parentId.value, label: label.value }
    const result = category.value
      ? await submit(`${path}/${category.value.id}`, { ...fields, expectedVersion: category.value.version }, 'PUT')
      : await submit(path, { ...fields, id })
    if (result) window.location.reload()
  } else {
    const fields = mode.value === 'units'
      ? { label: label.value, categoryCode: categoryCode.value, scale: Number(scale.value) }
      : { label: label.value }
    const result = selected.value
      ? await submit(`${path}/${encodeURIComponent(selected.value)}`, fields, 'PUT')
      : await submit(path, { ...fields, code: code.value })
    if (result) window.location.reload()
  }
}

async function remove() {
  if (!category.value || !window.confirm(`删除分类“${category.value.label}”？`)) return
  const result = await submit(`/catalog/categories/${category.value.id}`, { expectedVersion: category.value.version }, 'DELETE')
  if (result) window.location.reload()
}
</script>

<template>
  <UCollapsible class="grid gap-2">
    <UButton color="neutral" variant="outline" trailing-icon="i-lucide-chevron-down" class="group touch w-fit"
      :ui="{ trailingIcon: 'group-aria-expanded:rotate-180' }">分类和单位</UButton>
    <template #content>
      <UCard>
        <UTabs :model-value="mode" :items="tabs" variant="link" aria-label="维护对象"
          :ui="{ trigger: 'touch' }" @update:model-value="changeMode">
          <template #content>
            <form class="stack" aria-label="分类和单位" @submit.prevent="save">
            <fieldset class="stack" :disabled="busy">
              <UFormField label="记录">
                <USelectMenu v-model="selected" value-key="value" class="w-full"
                  :items="[{ label: writable ? '新建' : '请选择', value: '' }, ...choices]" @update:model-value="select" />
              </UFormField>
              <template v-if="writable">
                <div class="fields">
                  <FieldInput id="structure-label" v-model="label" label="名称" required />
                  <div v-if="mode === 'categories'" class="field">
                    <label for="category-parent">上级分类</label>
                    <select id="category-parent" v-model="parentId" class="touch">
                      <option :value="null">顶级分类</option>
                      <option v-for="row in options.categories.filter(entry => entry.id !== selected)" :key="row.id" :value="row.id">{{ categoryName(row, options.categories) }}</option>
                    </select>
                  </div>
                  <FieldInput v-else id="unit-code" v-model="code" label="单位或类别编码" required :disabled="!!selected" />
                  <template v-if="mode === 'units'">
                    <div class="field">
                      <label for="unit-category">单位类别</label>
                      <select id="unit-category" v-model="categoryCode" class="touch" required>
                        <option value="" disabled>请选择</option>
                        <option v-for="row in options.unitCategories" :key="row.code" :value="row.code">{{ row.label }}</option>
                      </select>
                    </div>
                    <FieldInput id="unit-scale" v-model="scale" label="小数位数（0–6）" type="number" min="0" max="6" required />
                  </template>
                </div>
                <p v-if="error" ref="errorSummary" tabindex="-1" class="error" role="alert">{{ errorMessage(error) }}</p>
                <div class="actions">
                  <UButton type="submit" class="touch">保存{{ mode === 'categories' ? '分类' : '单位资料' }}</UButton>
                  <UButton v-if="mode === 'categories' && category" type="button" class="touch" color="error" variant="outline" @click="remove">删除分类</UButton>
                </div>
              </template>
              <p v-else-if="selected" class="muted">
                {{ mode === 'units' ? `类别：${options.unitCategories.find(row => row.code === unit?.categoryCode)?.label ?? ''} · 小数位：${unit?.scale}` : label }}
              </p>
            </fieldset>
            </form>
          </template>
        </UTabs>
      </UCard>
    </template>
  </UCollapsible>
</template>
