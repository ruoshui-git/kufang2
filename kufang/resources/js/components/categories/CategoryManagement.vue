<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { errorMessage, useCommand } from '../../api'
import { categoryForest, type CategorySource } from '../../categories'
import type { Category, Session } from '../../wire'
import FieldInput from '../FieldInput.vue'
import CategoryField from './CategoryField.vue'
import CategoryPicker from './CategoryPicker.vue'

const props = defineProps<{ session: Session; source: CategorySource; writable: boolean }>()
const { busy, error, submit } = useCommand(() => props.session)
const selection = ref<string[]>([])
const operation = ref<'create' | 'rename' | 'move'>()
const confirming = ref(false)
const label = ref('')
const parentId = ref<string | null>(null)
const notice = ref('')
const editor = ref<HTMLElement>()
const heading = ref<HTMLElement>()
let trigger: HTMLElement | null = null
let newId = ''
const current = computed(() => props.source.rows.value.find(row => row.id === selection.value[0]))
const path = computed(() => current.value ? categoryForest(props.source.rows.value).path(current.value.id) : '')
const hasChildren = computed(() => props.source.rows.value.some(row => row.parentId === current.value?.id && !row.archived))
const titles = { create: '新建分类', rename: '重命名', move: '移动' }
const fields = { '/label': '名称', '/parentId': '上级分类' }

async function begin(action: 'create' | 'rename' | 'move', event: MouseEvent) {
  trigger = event.currentTarget as HTMLElement
  error.value = undefined
  notice.value = ''
  operation.value = action
  label.value = action === 'create' ? '' : current.value?.label ?? ''
  parentId.value = action === 'create' ? null : current.value?.parentId ?? null
  if (action === 'create') newId = crypto.randomUUID()
  await nextTick()
  editor.value?.querySelector<HTMLElement>('input, button')?.focus()
}

async function cancel() {
  operation.value = undefined
  error.value = undefined
  await nextTick()
  if (trigger?.isConnected) trigger.focus()
  else heading.value?.focus()
  trigger = null
}

async function save() {
  const category = current.value
  const action = operation.value
  if (!action || (action !== 'create' && !category)) return
  const values = { label: action === 'move' ? category!.label : label.value, parentId: action === 'rename' ? category!.parentId : parentId.value }
  const result = action === 'create'
    ? await submit<Category>('/catalog/categories', { id: newId, ...values })
    : await submit<Category>(`/catalog/categories/${category!.id}`, { ...values, expectedVersion: category!.version }, 'PUT')
  if (result) {
    await props.source.load(true)
    selection.value = [result.id]
    notice.value = `已保存：${categoryForest(props.source.rows.value).path(result.id)}`
    await cancel()
  }
}

async function archive() {
  const category = current.value
  if (!category || !props.writable) return
  const result = await submit(`/operator/catalog/categories/${category.id}/archive`, { expectedVersion: category.version }, 'PUT')
  if (result) {
    confirming.value = false
    await props.source.load(true)
    notice.value = `已归档：${path.value}`
    await nextTick()
    heading.value?.focus()
  } else if (error.value?.code === 'STALE_VERSION' || error.value?.code === 'REFERENCE_IN_USE') {
    await props.source.load(true)
  }
}
</script>

<template>
  <UCollapsible class="grid gap-2">
    <UButton color="neutral" variant="outline" trailing-icon="i-lucide-chevron-down" class="group touch w-fit"
      :ui="{ trailingIcon: 'group-aria-expanded:rotate-180' }">管理分类</UButton>
    <template #content>
      <UCard class="category-management">
        <template #header>
          <div class="actions justify-between">
            <h2>物品分类</h2>
            <UButton v-if="writable" type="button" class="touch" icon="i-lucide-plus"
              :disabled="!!operation || busy || source.status.value !== 'ready'" @click="begin('create', $event)">新建分类</UButton>
          </div>
        </template>
        <div class="category-management-layout">
          <CategoryPicker v-model="selection" :source="source" mode="manage" :disabled="!!operation || confirming || busy" />
          <div class="stack min-w-0">
            <template v-if="current">
              <h3 ref="heading" class="break-anywhere" tabindex="-1">{{ path }}</h3>
              <div class="actions">
                <span>直接归入此分类的物品：{{ current.itemCount }} 种</span>
                <UBadge v-if="current.archived" color="neutral" variant="outline">已归档</UBadge>
              </div>
              <div v-if="writable && !operation" class="actions">
                <UButton type="button" class="touch" color="neutral" variant="outline" @click="begin('rename', $event)">重命名</UButton>
                <UButton type="button" class="touch" color="neutral" variant="outline" @click="begin('move', $event)">移动</UButton>
                <UModal v-if="!current.archived" v-model:open="confirming" title="归档分类"
                  description="保留现有物品的分类及历史记录。归档后无法新分配物品或添加下级分类。">
                  <UButton type="button" class="touch" color="error" variant="outline" :disabled="hasChildren"
                    :aria-describedby="hasChildren ? 'category-archive-blocked' : undefined">归档</UButton>
                  <template #body>
                    <p class="break-anywhere">归档「{{ path }}」？</p>
                    <p v-if="error" ref="errorSummary" tabindex="-1" class="error" role="alert">{{ errorMessage(error, fields) }}</p>
                  </template>
                  <template #footer="{ close }">
                    <UButton class="touch" type="button" color="error" :loading="busy" :disabled="hasChildren" @click="archive">确认归档</UButton>
                    <UButton class="touch" type="button" color="neutral" variant="ghost" :disabled="busy" @click="close(); error = undefined">取消</UButton>
                  </template>
                </UModal>
                <p v-if="hasChildren && !current.archived" id="category-archive-blocked" class="text-muted">请先移动或归档在用的下级分类。</p>
              </div>
            </template>
            <p v-else-if="!operation" class="text-muted">选择分类查看直接归入的物品数量。</p>
            <form v-if="operation" ref="editor" class="stack" :aria-label="titles[operation]" @submit.prevent="save">
              <h3>{{ titles[operation] }}</h3>
              <FieldInput v-if="operation !== 'move'" id="category-management-name" v-model="label" label="名称" required :disabled="busy" />
              <div v-if="operation !== 'rename'" class="field">
                <span>上级分类</span>
                <CategoryField v-model="parentId" mode="parent" :source="source"
                  :exclude="operation === 'move' ? current?.id : undefined" :disabled="busy" />
              </div>
              <p v-if="error" ref="errorSummary" tabindex="-1" class="error" role="alert">{{ errorMessage(error, fields) }}</p>
              <div class="actions">
                <UButton type="submit" class="touch" :loading="busy">保存分类</UButton>
                <UButton type="button" class="touch" color="neutral" variant="ghost" :disabled="busy" @click="cancel">取消</UButton>
              </div>
            </form>
            <p v-if="notice" role="status">{{ notice }}</p>
          </div>
        </div>
      </UCard>
    </template>
  </UCollapsible>
</template>

<style scoped>
.category-management-layout { display: grid; gap: 1rem; }
@media (min-width: 800px) {
  .category-management-layout { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
}
</style>
