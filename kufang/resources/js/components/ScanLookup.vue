<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, useId } from 'vue'
import FieldInput from './FieldInput.vue'
import { queryPath } from '../admin'
import { ApiError, api, handleAccessError } from '../api'
import type { ScanSession } from '../editorAsync'
import type { PageRows, ScanMatch, ScanType } from '../wire'

const props = defineProps<{
  disabled?: boolean; browse?: boolean; itemId?: string; types?: ScanType[]; begin?: () => ScanSession | undefined
  context?: string | number
}>()
const emit = defineEmits<{ pick: [match: ScanMatch] }>()
const names = { item: '物品', place: '库位', lot: '批次', unit: '单件' }
const id = useId()
const input = ref('')
const kind = ref<ScanType>(props.types?.[0] ?? 'item')
const matches = ref<ScanMatch[]>([])
const message = ref('')
const busy = ref(false)
const panel = ref<HTMLElement>()
const cursor = ref<string | null>(null)
const previousSearch = ref('')
const browseTypes = computed(() => props.types ?? ['item', 'place', 'lot', 'unit'] as ScanType[])
const video = ref<HTMLVideoElement>()
const camera = ref(false)
const cameraPending = ref(false)
type CameraCode = { code: string; accept: () => void }
type Lookup = { controller: AbortController; session?: ScanSession; cameraCode?: CameraCode; sameQuery: () => boolean }
const request = shallowRef<Lookup>()
const codeToRescan = ref('')
let stream: MediaStream | undefined
let timer: number | undefined
let cameraRun = 0

type Detector = { detect(source: HTMLVideoElement): Promise<{ rawValue: string }[]> }
const DetectorClass = (window as Window & { BarcodeDetector?: new () => Detector }).BarcodeDetector

function visible() {
  const element = panel.value
  return document.visibilityState === 'visible' && !!element?.getClientRects().length
    && (element.checkVisibility?.({ visibilityProperty: true }) ?? true)
    && !element.closest('details:not([open])')
}

function finish(lookup: Lookup) {
  if (request.value !== lookup) return
  request.value = undefined
  lookup.session?.finish()
  busy.value = false
}

function cancel(reason = '已取消查找。') {
  const lookup = request.value
  if (lookup) {
    lookup.controller.abort()
    if (lookup.session) lookup.session.cancel(reason)
    else message.value = reason
    finish(lookup)
  }
  matches.value = []
  cursor.value = null
}

function current(lookup: Lookup) {
  if (request.value !== lookup) return false
  if (visible()) return true
  panelHidden()
  return false
}

async function choose(match: ScanMatch) {
  const lookup = request.value
  if (!lookup || busy.value || !current(lookup)) return
  if (!lookup.sameQuery()) {
    cancel('查找条件已变更，请重新查找。')
    return
  }
  const { session, controller, cameraCode } = lookup
  if (!session && props.disabled) return
  matches.value = []
  cursor.value = null
  message.value = ''
  input.value = ''
  busy.value = true
  try {
    if (!session) {
      emit('pick', match)
      cameraCode?.accept()
      return
    }
    if (!session.valid()) return
    const applied = session.apply(match, controller.signal)
    // An explicit selection may close its picker during Vue's next render.
    const accepted = typeof applied === 'boolean' ? applied : await applied
    if (accepted && !controller.signal.aborted) cameraCode?.accept()
  } catch (failure) {
    if (current(lookup)) lookupFailed(failure)
  } finally {
    finish(lookup)
  }
}

async function load(task: (signal: AbortSignal) => Promise<{ rows: ScanMatch[]; next?: string | null }>, exact: boolean, cameraCode?: CameraCode) {
  if (props.disabled || busy.value || !visible()) return
  message.value = ''
  const session = props.begin?.()
  if (props.begin && !session) return
  cancel()
  const origin = { input: input.value, kind: kind.value, item: props.itemId, context: props.context }
  const lookup = { controller: new AbortController(), session, cameraCode,
    sameQuery: () => (!!cameraCode || origin.input === input.value) && origin.kind === kind.value
      && origin.item === props.itemId && origin.context === props.context }
  request.value = lookup
  busy.value = true
  try {
    const { rows: result, next } = await task(lookup.controller.signal)
    if (!current(lookup)) return
    if (!lookup.sameQuery()) {
      cancel('查找条件已变更，请重新查找。')
      return
    }
    if (session && !session.valid()) {
      cursor.value = null
      finish(lookup)
      return
    }
    cursor.value = next ?? null
    matches.value = result
    busy.value = false
    if (exact && result.length === 1 && !session?.needsSelection?.(result[0]!)) {
      await choose(result[0]!)
      return
    }
    if (!result.length) {
      message.value = '没有可查看的结果。'
      finish(lookup)
    } else message.value = result.length > 1 && exact ? '此编码有多个匹配，请选择一项。' : '请选择一项。'
  } catch (failure) {
    if (failure instanceof ApiError && failure.status === 401 && handleAccessError(failure)) {
      finish(lookup)
      return
    }
    if (current(lookup)) {
      finish(lookup)
      lookupFailed(failure)
    }
  }
}

function lookupFailed(failure: unknown) {
  if (failure instanceof ApiError && failure.status === 401 && handleAccessError(failure)) return
  message.value = failure instanceof ApiError && failure.status === 404 ? '没有可查看的结果。' : '无法完成查找，请重试。'
}

function resolve(code = input.value, cameraCode?: CameraCode) {
  if (!code) return
  if (!cameraCode) codeToRescan.value = ''
  void load(async signal => ({ rows: (await api<{ matches: ScanMatch[] }>(queryPath('/scan/candidates', { code }), { signal })).matches }),
    true, cameraCode)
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
    return { next: result.nextCursor, rows: result.rows.map(row => ({
      type, id: row.id, itemId: type === 'item' ? row.id : row.itemId ?? null,
      code: row.code ?? row.assetTag ?? '', label: row.name ?? row.label ?? row.code ?? row.assetTag ?? '', codePath: row.codePath ?? null,
    })) }
  }, false)
}

const rescanMessage = '编码在完成前离开取景框，请重新扫描。'

async function startCamera() {
  if (!DetectorClass || !navigator.mediaDevices?.getUserMedia || cameraPending.value || props.disabled || !visible()) return
  const run = ++cameraRun
  cameraPending.value = true
  message.value = ''
  codeToRescan.value = ''
  try {
    const detector = new DetectorClass()
    const opened = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false })
    if (run !== cameraRun || !visible()) {
      opened.getTracks().forEach(track => track.stop())
      return
    }
    stream = opened
    camera.value = true
    await nextTick()
    const element = video.value
    if (run !== cameraRun) return
    if (!element || !visible()) {
      panelHidden()
      return
    }
    element.srcObject = opened
    await element.play()

    // A code stays eligible while busy. A rejected lookup waits for the code to leave
    // before retrying, so a stationary invalid code cannot repeatedly call the API.
    const codes = new Map<string, { lookedUp: boolean; context?: string | number; accepted: boolean }>()
    const frame = async () => {
      if (run !== cameraRun) return
      if (!visible()) {
        panelHidden()
        return
      }
      try {
        if (!props.disabled) {
          const marks = await detector.detect(element)
          if (run !== cameraRun) return
          if (!visible()) {
            panelHidden()
            return
          }
          const seen = new Set(marks.map(mark => mark.rawValue).filter(Boolean))
          for (const [code, state] of codes) {
            if (seen.has(code)) continue
            if (!state.accepted) {
              if (request.value?.cameraCode?.code === code && matches.value.length === 0) cancel(rescanMessage)
              else codeToRescan.value = code
            }
            codes.delete(code)
          }
          for (const code of seen) {
            if (!codes.has(code)) codes.set(code, { lookedUp: false, accepted: false })
          }
          if (!busy.value && !matches.value.length && !props.disabled) {
            const next = [...codes].find(([, state]) => !state.accepted
              && (!state.lookedUp || (state.context === undefined && props.context !== undefined)))
            if (next) {
              const [code, state] = next
              state.lookedUp = true
              state.context = props.context
              resolve(code, {
                code,
                accept() {
                  state.accepted = true
                  if (codeToRescan.value === code) codeToRescan.value = ''
                },
              })
            }
          }
        }
      } catch {
        // A frame can arrive before the stream has enough video data.
      }
      if (run === cameraRun) timer = window.setTimeout(() => void frame(), 150)
    }
    void frame()
  } catch {
    if (run !== cameraRun) return
    stopCamera()
    message.value = '无法打开相机。请检查权限，或输入编码。'
  } finally {
    if (run === cameraRun) cameraPending.value = false
  }
}

function stopCamera() {
  cameraRun++
  window.clearTimeout(timer)
  stream?.getTracks().forEach(track => track.stop())
  stream = undefined
  camera.value = false
  cameraPending.value = false
  if (request.value?.cameraCode && matches.value.length === 0) cancel()
}

function panelHidden() {
  cancel()
  stopCamera()
}

function visibilityChanged(event: Event) {
  if (event.type === 'toggle' && (!(event.target instanceof HTMLDetailsElement)
    || !panel.value || !event.target.contains(panel.value))) return
  if (!visible()) panelHidden()
}

onMounted(() => {
  document.addEventListener('toggle', visibilityChanged, true)
  document.addEventListener('visibilitychange', visibilityChanged)
})

onBeforeUnmount(() => {
  document.removeEventListener('toggle', visibilityChanged, true)
  document.removeEventListener('visibilitychange', visibilityChanged)
  panelHidden()
})
</script>

<template>
  <div ref="panel" class="stack" :aria-busy="busy">
    <div class="fields">
      <FieldInput :id="`${id}-code`" v-model="input" :label="browse ? '名称、路径或编码' : '扫描或输入编码'" type="search"
        autocomplete="off" autocapitalize="off" spellcheck="false" :disabled="disabled || busy" @keydown.enter.prevent="resolve()" />
      <div v-if="browse && browseTypes.length > 1" class="field">
        <label :for="`${id}-kind`">查找类型</label>
        <select :id="`${id}-kind`" v-model="kind" class="touch" :disabled="disabled || busy"
          @change="cancel()">
          <option v-for="type in browseTypes" :key="type" :value="type">{{ names[type] }}</option>
        </select>
      </div>
    </div>
    <div class="actions">
      <UButton type="button" class="touch" :disabled="disabled || busy || !input" @click="resolve()">解析编码</UButton>
      <UButton v-if="browse" type="button" class="touch" color="neutral" variant="outline" :disabled="disabled || busy" @click="search()">搜索</UButton>
      <UButton v-if="request" type="button" class="touch" color="neutral" variant="outline" @click="cancel()">取消查找</UButton>
      <UButton v-if="camera" type="button" class="touch" color="neutral" variant="outline" @click="stopCamera">关闭相机</UButton>
      <UButton v-else-if="DetectorClass" type="button" class="touch" color="neutral" variant="outline"
        :disabled="disabled || cameraPending" @click="startCamera">打开相机</UButton>
    </div>
    <video v-if="camera" ref="video" muted playsinline class="max-h-64 w-full rounded bg-black" aria-label="扫码取景" />
    <p v-if="message" class="muted" role="status">{{ message }}</p>
    <p v-if="codeToRescan" class="muted" role="status">{{ rescanMessage }}</p>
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
