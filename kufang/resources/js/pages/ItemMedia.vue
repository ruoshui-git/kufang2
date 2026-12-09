<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { onMounted, ref, shallowRef } from 'vue'
import Shell from '../OperatorShell.vue'
import { api, ApiError, handleAccessError, useCommand } from '../api'
import MediaPreview from '../components/media/MediaPreview.vue'
import MediaUpload from '../components/media/MediaUpload.vue'
import { mediaProblem } from '../media'
import type { ItemMediaData, MediaScope } from '../media'
import type { Session } from '../wire'

const props = defineProps<{ session: Session; data: ItemMediaData }>()
const { busy, error, showError, submit } = useCommand(() => props.session)
const path = `/items/${props.data.itemId}/media`
const selected = new URLSearchParams(window.location.search).get('placeId')
const scopes = shallowRef(props.data.scopes)
const selectedCover = ref<string | null>(null)
const labels = ref<Record<string, string>>({})
const search = ref('')
const places = ref<{ id: string; label: string }[]>([])
const cursor = ref<string | null>(null)
const searched = ref(false)
const loadingPlaces = ref(false)
const ready = ref(selected === null)
const reload = () => window.location.reload()

onMounted(async () => {
  try {
    if (selected !== null) {
      const initial = await api<ItemMediaData>(path)
      const explicit = initial.scopes.find(scope => scope.placeId === selected)
      const fallback = initial.scopes.find(scope => scope.placeId === null)?.cover ?? null
      selectedCover.value = explicit?.cover?.id ?? null
      scopes.value = explicit ? [{ ...explicit, cover: explicit.cover ?? fallback }]
        : props.data.scopes.map(scope => ({ ...scope, cover: fallback }))
      ready.value = true
    }
    for (const scope of scopes.value) {
      if (scope.placeId) {
        const place = await api<{ label: string }>(`/places/${scope.placeId}`)
        labels.value[scope.placeId] = place.label
      }
    }
  } catch (failure) {
    const problem = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
    if (!handleAccessError(problem)) await showError(problem)
  }
})

async function findPlaces(more = false) {
  if (loadingPlaces.value) return
  loadingPlaces.value = true
  error.value = undefined
  try {
    const query = new URLSearchParams()
    if (search.value.trim()) query.set('q', search.value.trim())
    if (more && cursor.value) query.set('cursor', cursor.value)
    const result = await api<{ rows: { id: string; label: string }[]; nextCursor: string | null }>(`/places?${query}`)
    places.value = more ? [...places.value, ...result.rows] : result.rows
    cursor.value = result.nextCursor
    searched.value = true
  } catch (failure) {
    const problem = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
    if (!handleAccessError(problem)) await showError(problem)
  } finally {
    loadingPlaces.value = false
  }
}

function ownCover(scope: MediaScope) {
  return selected !== null ? selectedCover.value : scope.cover?.id ?? null
}

async function layout(scope: MediaScope, coverAttachmentId: string | null, galleryAttachmentIds = scope.gallery.map(file => file.id)) {
  if (!ready.value) return
  if (await submit(`${path}/layout`, { placeId: scope.placeId, expectedVersion: scope.version, coverAttachmentId, galleryAttachmentIds }, 'PUT')) reload()
}

async function move(scope: MediaScope, index: number, direction: -1 | 1) {
  const ids = scope.gallery.map(file => file.id)
  const next = index + direction
  if (next < 0 || next >= ids.length) return
  ;[ids[index], ids[next]] = [ids[next], ids[index]]
  await layout(scope, ownCover(scope), ids)
}

async function detach(scope: MediaScope, id: string) {
  if (window.confirm('移除此附件？') && await submit(`${path}/${id}`, { expectedVersion: scope.version }, 'DELETE')) reload()
}
</script>

<template>
  <Head title="物品图片和附件" />
  <Shell :session="session">
    <h1>物品图片和附件</h1>
    <a v-if="selected" class="touch text-link" :href="path">所有可见库位</a>
    <details class="panel stack">
      <summary class="touch">按库位查看</summary>
      <form class="actions" @submit.prevent="findPlaces()">
        <label for="media-place">库位名称或编码</label>
        <input id="media-place" v-model="search" class="touch" type="search" :disabled="loadingPlaces" />
        <UButton class="touch" type="submit" variant="outline" :disabled="loadingPlaces">查找库位</UButton>
      </form>
      <p v-if="searched && !places.length">未找到可见库位。</p>
      <ul class="stack">
        <li v-for="place in places" :key="place.id"><a class="touch text-link" :href="`${path}?placeId=${place.id}`">{{ place.label }}</a></li>
      </ul>
      <UButton v-if="cursor" class="touch" type="button" variant="outline" :disabled="loadingPlaces" @click="findPlaces(true)">更多库位</UButton>
    </details>
    <p v-if="error" ref="errorSummary" class="error" tabindex="-1" role="alert">{{ mediaProblem(error) }}</p>
    <section v-for="scope in scopes" :key="scope.placeId ?? 'global'" class="panel stack" :aria-label="scope.placeId ? labels[scope.placeId] ?? '指定库位' : '全局附件'">
      <h2>{{ scope.placeId ? labels[scope.placeId] ?? '指定库位' : '全局附件' }}</h2>
      <div v-if="scope.cover" class="stack">
        <h3>{{ ready && !ownCover(scope) ? '全局封面' : '封面' }}</h3>
        <MediaPreview :file="scope.cover" thumbnail />
        <UButton v-if="scope.canEdit && ready && ownCover(scope)" class="touch w-fit" type="button" variant="outline" :disabled="busy"
          @click="layout(scope, null)">清除封面</UButton>
      </div>
      <div v-if="scope.gallery.length" class="stack">
        <h3>图片库</h3>
        <ol aria-label="图片库" class="grid gap-4 sm:grid-cols-2">
          <li v-for="(file, index) in scope.gallery" :key="file.id" class="panel stack min-w-0">
            <MediaPreview :file="file" thumbnail />
            <div v-if="scope.canEdit && ready" class="actions">
              <UButton class="touch" type="button" variant="outline" :disabled="busy" @click="layout(scope, file.id)">设为封面</UButton>
              <UButton class="touch" type="button" variant="outline" :disabled="busy || index === 0" @click="move(scope, index, -1)">上移</UButton>
              <UButton class="touch" type="button" variant="outline" :disabled="busy || index === scope.gallery.length - 1" @click="move(scope, index, 1)">下移</UButton>
              <UButton v-if="file.canDetach" class="touch" type="button" variant="outline" color="error" :disabled="busy" @click="detach(scope, file.id)">移除</UButton>
            </div>
          </li>
        </ol>
      </div>
      <div v-if="scope.files.length" class="stack">
        <h3>文件</h3>
        <ul class="stack">
          <li v-for="file in scope.files" :key="file.id" class="panel stack">
            <MediaPreview :file="file" />
            <UButton v-if="file.canDetach" class="touch w-fit" type="button" variant="outline" color="error" :disabled="busy" @click="detach(scope, file.id)">移除</UButton>
          </li>
        </ul>
      </div>
      <details v-if="scope.retained.length" class="stack">
        <summary class="touch">保留的封面</summary>
        <ul class="stack">
          <li v-for="file in scope.retained" :key="file.id" class="panel"><MediaPreview :file="file" /></li>
        </ul>
      </details>
      <p v-if="!scope.cover && !scope.gallery.length && !scope.files.length && !scope.retained.length">暂无图片或附件。</p>
      <MediaUpload v-if="scope.canEdit" :session="session" :scope="scope" :path="path" label="添加图片或附件" @saved="reload" />
    </section>
  </Shell>
</template>
