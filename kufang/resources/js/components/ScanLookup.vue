<script lang="ts">
import type { ScanMatch } from '../wire'

export type ScanSession = {
  valid: () => boolean
  apply: (match: ScanMatch, signal: AbortSignal) => void | Promise<void>
  finish: () => void
}
</script>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, useId } from 'vue'
import FieldInput from './FieldInput.vue'
import { queryPath } from '../admin'
import { ApiError, api, handleAccessError } from '../api'
import type { PageRows, ScanType } from '../wire'

const props = defineProps<{
  disabled?: boolean; browse?: boolean; itemId?: string; types?: ScanType[]; begin?: () => ScanSession | undefined
}>()
const emit = defineEmits<{ pick: [match: ScanMatch] }>()
const names = { item: '物品', place: '库位', lot: '批次', unit: '单件' }
const id = useId()
const input = ref('')
const kind = ref<ScanType>(props.types?.[0] ?? 'item')
const matches = ref<ScanMatch[]>([])
const message = ref('')
const busy = ref(false)
const pending = ref(false)
const cursor = ref<string | null>(null)
const previousSearch = ref('')
const browseTypes = computed(() => props.types ?? ['item', 'place', 'lot', 'unit'] as ScanType[])
const video = ref<HTMLVideoElement>()
const camera = ref(false)
const cameraPending = ref(false)
let request: AbortController | undefined
let session: ScanSession | undefined
let applying = false
let stream: MediaStream | undefined
let timer: number | undefined
let mounted = true
let heldCodes = new Set<string>()

type Detector = { detect(source: HTMLVideoElement): Promise<{ rawValue: string }[]> }
const DetectorClass = (window as Window & { BarcodeDetector?: new () => Detector }).BarcodeDetector

function finish(controller = request) {
  if (!controller || request !== controller) return
  request = undefined
  session?.finish()
  session = undefined
  pending.value = false
  busy.value = false
  applying = false
}

function cancel() {
  request?.abort()
  finish()
  matches.value = []
  cursor.value = null
}

async function choose(match: ScanMatch) {
  if (busy.value || (props.disabled && !session)) return
  const controller = request
  if (!controller) return
  matches.value = []
  cursor.value = null
  message.value = ''
  input.value = ''
  if (!session) {
    finish(controller)
    emit('pick', match)
    return
  }
  applying = true
  busy.value = true
  try {
    if (session.valid()) await session.apply(match, controller.signal)
  } catch (failure) {
    if (request === controller) lookupFailed(failure)
  } finally {
    finish(controller)
  }
}

async function load(task: (signal: AbortSignal) => Promise<ScanMatch[]>, exact: boolean) {
  if (props.disabled || busy.value) return
  cancel()
  message.value = ''
  session = props.begin?.()
  if (props.begin && !session) return
  const controller = new AbortController()
  request = controller
  pending.value = !!session
  busy.value = true
  try {
    const result = await task(controller.signal)
    if (request !== controller) return
    if (session && !session.valid()) {
      cursor.value = null
      finish(controller)
      return
    }
    matches.value = result
    busy.value = false
    if (exact && result.length === 1) await choose(result[0]!)
    else if (!result.length) {
      message.value = '没有可查看的结果。'
      finish(controller)
    } else message.value = result.length > 1 && exact ? '此编码有多个匹配，请选择一项。' : '请选择一项。'
  } catch (failure) {
    if (request !== controller) return
    finish(controller)
    lookupFailed(failure)
  }
}

function lookupFailed(failure: unknown) {
  if (failure instanceof ApiError && failure.status === 401 && handleAccessError(failure)) return
  message.value = failure instanceof ApiError && failure.status === 404 ? '没有可查看的结果。' : '无法完成查找，请重试。'
}

function resolve(code = input.value) {
  if (!code || props.disabled || busy.value) return
  void load(async signal => (await api<{ matches: ScanMatch[] }>(queryPath('/scan/candidates', { code }), { signal })).matches, true)
}

type LookupRow = { id: string; itemId?: string; code?: string; name?: string; label?: string; codePath?: string | null; assetTag?: string }
function search(next?: string) {
  if (props.disabled || busy.value) return
  const type = kind.value
  const q = next ? previousSearch.value : input.value
  previousSearch.value = q
  const paths = { item: '/catalog/items', place: '/places', lot: '/lots', unit: '/units/tracked' }
  const params = { [type === 'lot' ? 'code' : 'q']: q, itemId: type === 'lot' || type === 'unit' ? props.itemId : undefined, cursor: next }
  void load(async signal => {
    const result = await api<PageRows<LookupRow>>(queryPath(paths[type], params), { signal })
    if (!signal.aborted) cursor.value = result.nextCursor
    return result.rows.map(row => ({
      type, id: row.id, itemId: type === 'item' ? row.id : row.itemId ?? null,
      code: row.code ?? row.assetTag ?? '', label: row.name ?? row.label ?? row.code ?? row.assetTag ?? '', codePath: row.codePath ?? null,
    }))
  }, false)
}

async function startCamera() {
  if (!DetectorClass || !navigator.mediaDevices?.getUserMedia || cameraPending.value) return
  cameraPending.value = true
  message.value = ''
  try {
    const detector = new DetectorClass()
    const opened = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false })
    if (!mounted) {
      opened.getTracks().forEach(track => track.stop())
      return
    }
    stream = opened
    camera.value = true
    await nextTick()
    const element = video.value
    if (!element) return
    element.srcObject = opened
    await element.play()

    const frame = async () => {
      if (stream !== opened) return
      try {
        const marks = await detector.detect(element)
        if (stream !== opened) return
        const visible = new Set(marks.map(mark => mark.rawValue).filter(Boolean))
        const next = [...visible].find(code => !heldCodes.has(code))
        heldCodes = visible
        if (next && !matches.value.length && !busy.value && !props.disabled) resolve(next)
      } catch {
        // A frame can arrive before the stream has enough video data.
      }
      if (stream === opened) timer = window.setTimeout(() => void frame(), 150)
    }
    void frame()
  } catch {
    stopCamera()
    message.value = '无法打开相机。请检查权限，或输入编码。'
  } finally {
    cameraPending.value = false
  }
}

function stopCamera() {
  window.clearTimeout(timer)
  stream?.getTracks().forEach(track => track.stop())
  stream = undefined
  camera.value = false
  heldCodes = new Set()
}

onBeforeUnmount(() => {
  mounted = false
  if (!applying) session?.valid()
  cancel()
  stopCamera()
})
</script>

<template>
  <div class="stack" :aria-busy="busy">
    <div class="fields">
      <FieldInput :id="`${id}-code`" v-model="input" :label="browse ? '名称、路径或编码' : '扫描或输入编码'" type="search"
        autocomplete="off" autocapitalize="off" spellcheck="false" :disabled="disabled || busy" @keydown.enter.prevent="resolve()" />
      <div v-if="browse && browseTypes.length > 1" class="field">
        <label :for="`${id}-kind`">查找类型</label>
        <select :id="`${id}-kind`" v-model="kind" class="touch" :disabled="disabled || busy"
          @change="cancel(); message = ''">
          <option v-for="type in browseTypes" :key="type" :value="type">{{ names[type] }}</option>
        </select>
      </div>
    </div>
    <div class="actions">
      <UButton type="button" class="touch" :disabled="disabled || busy || !input" @click="resolve()">解析编码</UButton>
      <UButton v-if="browse" type="button" class="touch" color="neutral" variant="outline" :disabled="disabled || busy" @click="search()">搜索</UButton>
      <UButton v-if="pending" type="button" class="touch" color="neutral" variant="outline" @click="cancel(); message = '已取消查找。'">取消查找</UButton>
      <UButton v-if="camera" type="button" class="touch" color="neutral" variant="outline" @click="stopCamera">关闭相机</UButton>
      <UButton v-else-if="DetectorClass" type="button" class="touch" color="neutral" variant="outline"
        :disabled="disabled || cameraPending" @click="startCamera">打开相机</UButton>
    </div>
    <video v-if="camera" ref="video" muted playsinline class="max-h-64 w-full rounded bg-black" aria-label="扫码取景" />
    <p v-if="message" class="muted" role="status">{{ message }}</p>
    <ul v-if="matches.length" class="stack" aria-label="查找结果">
      <li v-for="match in matches" :key="`${match.type}:${match.id}`">
        <UButton type="button" class="touch max-w-full break-anywhere text-start" color="neutral" variant="outline"
          :disabled="disabled || busy" @click="choose(match)">
          {{ names[match.type] }} · {{ match.label }}<template v-if="(match.codePath ?? match.code) !== match.label"> · {{ match.codePath ?? match.code }}</template>
        </UButton>
      </li>
    </ul>
    <UButton v-if="cursor" type="button" class="touch w-fit" color="neutral" variant="outline" :disabled="disabled || busy" @click="search(cursor)">下一页</UButton>
  </div>
</template>
