<script setup lang="ts">
import { useEditorUnitName } from '../components/editors/editorUnitName'
import { Head } from '@inertiajs/vue3'
import { useMediaQuery } from '@vueuse/core'
import { computed, nextTick, ref } from 'vue'
import Shell from '../OperatorShell.vue'
import EditorActions from '../components/editors/EditorActions.vue'
import EditorDisclosure from '../components/editors/EditorDisclosure.vue'
import EditorHeader from '../components/editors/EditorHeader.vue'
import EditorWorkspace from '../components/editors/EditorWorkspace.vue'
import ScanLookup from '../components/ScanLookup.vue'
import { useEditorAsync, type ScanSession } from '../editorAsync'
import { placeName } from '../admin'
import { errorMessage, useCommand } from '../api'
import { traceLabel } from '../movement'
import { conditions, siteTime } from '../locale'
import NavigationRetry from '../components/NavigationRetry.vue'
import type { CountContext } from '../loanCount'
import type { Count, Display, Posted, ScanMatch, Session } from '../wire'

const unitName = useEditorUnitName()

const { data, session, display, countContext } = defineProps<{
  data: Count; session: Session; display?: Display; countContext?: CountContext
}>()
const { error, submit } = useCommand(() => session)
const editor = useEditorAsync()
const { locked: busy, pending, notice: scanMessage } = editor
const hasDifference = computed(() => data.rows.some(row => row.observed !== null && row.observed !== row.baseline))
const approvalId = ref(countContext?.approvalId ?? '')
const stale = computed(() => countContext?.binding?.current === false
  || error.value?.code === 'STALE_VERSION' || error.value?.code === 'REVIEW_REQUIRED')
const renewedVersion = computed(() => countContext?.binding?.current ? countContext.binding.version : undefined)
function difference(index: number) {
  const delta = countContext?.differences[index]
  return delta && delta !== '0' && !delta.startsWith('-') ? '+' + delta : delta ?? '—'
}
const phone = useMediaQuery('(max-width: 599px)')
const filter = ref('')
const varianceOnly = ref(false)
const reviewedRows = computed(() => {
  const search = filter.value.trim().toLocaleLowerCase()
  return data.rows.flatMap((row, index) => {
    if (varianceOnly.value && (row.observed === null || row.observed === row.baseline)) return []
    const item = display?.items[row.key.itemId]
    const place = placeName(display?.places[row.key.placeId])
    const trace = display ? traceLabel(display, row.key) : ''
    return !search || [item?.name, item?.code, place, trace].some(value => value?.toLocaleLowerCase().includes(search))
      ? [{ row, index, name: item?.name ?? '物品', place, trace }] : []
  })
})
let renewalId: string | undefined
let proposalId: string | undefined

const scanRows = ref<number[]>([])
const focusedRow = ref<number>()
const scanned = ref(false)
function beginScan(): ScanSession | undefined {
  const { id, reviewDigest, rows } = data
  const binding = editor.bind(() => {
    if (data.id !== id || data.reviewDigest !== reviewDigest || data.rows !== rows) return '盘点明细已变更，请重新扫描。'
  })
  if (!binding) return
  scanMessage.value = ''
  return { ...binding, apply: match => locate(match, rows) }
}

async function focusRow(index: number) {
  if (busy.value) return
  filter.value = ''
  varianceOnly.value = false
  focusedRow.value = index
  await nextTick()
  document.getElementById(`count-row-${index}`)?.focus()
}
async function locate(match: ScanMatch, rows: Count['rows']) {
  scanned.value = true
  focusedRow.value = undefined
  const key = { item: 'itemId', place: 'placeId', lot: 'lotId', unit: 'unitId' } as const
  scanRows.value = rows.flatMap((row, index) => row.key[key[match.type]] === match.id ? [index] : [])
  if (scanRows.value.length === 1) await focusRow(scanRows.value[0]!)
  return scanRows.value.length > 0
}

function confirm() {
  return editor.run(async navigate => {
    const result = await submit<Posted>(`/counts/${data.id}/confirm`, { reviewDigest: data.reviewDigest })
    if (result) navigate(`/events/${result.eventId}/print`)
  })
}

function renewStandalone() {
  if (!countContext) return
  return editor.run(async navigate => {
    renewalId ??= crypto.randomUUID()
    const result = await submit<Count>('/counts', {
      id: renewalId,
      placeIds: countContext.places.map(place => place.id),
      observedAt: countContext.explicitBackdate ? data.observedAt : null,
      observations: data.rows.flatMap(row => row.observed === null ? []
        : [{ key: row.key, qty: row.observed, reason: row.reason, damageFrom: row.damageFrom }]),
    })
    if (result) navigate(`/counts/${result.id}`)
  })
}

function requestApproval() {
  return editor.run(async () => {
    proposalId ??= crypto.randomUUID()
    const result = await submit<{ id: string }>('/approvals', {
      id: proposalId,
      command: 'count_confirm',
      input: { countId: data.id, reviewDigest: data.reviewDigest },
    })
    if (result) approvalId.value = result.id
  })
}
</script>

<template>
  <Head title="审核盘点" />
  <Shell :session="session" title="审核盘点">
    <EditorHeader title="审核盘点" description="复核账面数量、实盘数量和差异。" icon="i-lucide-clipboard-check"
      :back="countContext?.binding ? `/drafts/${countContext.binding.id}` : '/browse/counts?profile=operator'" />
    <EditorWorkspace :count="data.rows.length" summary-title="盘点摘要">
      <p>盘点时间 <time :datetime="data.observedAt">{{ siteTime(data.observedAt) }}</time></p>
      <EditorDisclosure v-if="data.rows.length" label="扫描定位盘点明细">
        <ScanLookup :disabled="busy" :begin="beginScan" />
        <p v-if="scanned && !scanRows.length" class="muted" role="status">此盘点中没有对应明细。</p>
        <ul v-if="scanRows.length > 1" class="stack" aria-label="可定位的盘点明细">
          <li v-for="index in scanRows" :key="index">
            <UButton type="button" class="touch break-anywhere" color="neutral" variant="outline" :disabled="busy" @click="focusRow(index)">
              {{ display?.items[data.rows[index]!.key.itemId]?.name ?? '物品' }} · {{ placeName(display?.places[data.rows[index]!.key.placeId]) }} · 第 {{ index + 1 }} 项
            </UButton>
          </li>
        </ul>
      </EditorDisclosure>
      <p v-if="scanMessage" class="muted" role="status">{{ scanMessage }}</p>
      <div v-if="data.rows.length" class="fields">
        <UFormField label="筛选审核明细">
          <UInput v-model="filter" type="search" class="w-full" :ui="{ base: 'touch' }" />
        </UFormField>
        <UCheckbox v-model="varianceOnly" label="只显示数量差异" />
      </div>
      <ul v-if="phone && reviewedRows.length" class="stack" aria-label="盘点明细">
        <li v-for="{ row, index, name, place, trace } in reviewedRows" :id="`count-row-${index}`" :key="index" tabindex="-1">
          <UCard>
            <template #header><h2>{{ name }}</h2></template>
            <div class="stack">
              <p>{{ place }} · {{ conditions[row.key.condition] }}<template v-if="trace"> · {{ trace }}</template></p>
              <dl class="details">
                <dt>账面数量</dt><dd>{{ row.baseline }} {{ unitName(display?.items[row.key.itemId]?.baseUnit ?? '') }}</dd>
                <dt>实盘数量</dt><dd>{{ row.observed ?? '未盘点' }}</dd>
                <template v-if="countContext">
                  <dt>差异</dt><dd>{{ difference(index) }}
                    <span v-if="countContext.serialChanges[index]">{{ countContext.serialChanges[index] === 'found' ? '发现单件' : '缺少单件' }}</span>
                  </dd>
                </template>
                <template v-if="row.reason"><dt>原因</dt><dd class="verbatim">{{ row.reason }}</dd></template>
                <template v-if="row.damageFrom.length">
                  <dt>损坏库存来源</dt><dd>
                    <ul><li v-for="source in row.damageFrom" :key="source.deltaId">数量 {{ source.qty }}，来源 {{ source.deltaId }}</li></ul>
                  </dd>
                </template>
              </dl>
            </div>
          </UCard>
        </li>
      </ul>
      <div v-else-if="reviewedRows.length" class="table-scroll" tabindex="0" role="region" aria-label="盘点明细">
        <table>
          <thead>
            <tr>
              <th scope="col">物品</th>
              <th scope="col">账面数量</th>
              <th scope="col">实盘数量</th>
              <th v-if="countContext" scope="col">差异</th>
              <th scope="col">库位</th>
              <th scope="col">状态</th>
              <th scope="col">批次或单件编号</th>
              <th scope="col">原因</th>
              <th scope="col">损坏库存来源</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="{ row, index, name, place, trace } in reviewedRows" :id="`count-row-${index}`" :key="JSON.stringify(row.key)" tabindex="-1" :class="{ 'bg-emerald-50': focusedRow === index }">
              <th scope="row" class="identifier">{{ name }}</th>
              <td class="numeric">{{ row.baseline }}</td>
              <td class="numeric">{{ row.observed ?? '未盘点' }}</td>
              <td v-if="countContext" class="numeric">
                {{ difference(index) }}
                <span v-if="countContext.serialChanges[index]">{{ countContext.serialChanges[index] === 'found' ? '发现单件' : '缺少单件' }}</span>
              </td>
              <td class="identifier">{{ place }}</td>
              <td>{{ conditions[row.key.condition] }}</td>
              <td>{{ trace || '—' }}</td>
              <td class="verbatim">{{ row.reason ?? '—' }}</td>
              <td>
                <ul v-if="row.damageFrom.length">
                  <li v-for="source in row.damageFrom" :key="source.deltaId">
                    数量 {{ source.qty }}，来源 {{ source.deltaId }}
                  </li>
                </ul>
                <span v-else>—</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <UEmpty v-else :title="data.rows.length ? '没有符合条件的盘点明细' : '此盘点没有库存明细'" />
      <p v-if="error" ref="errorSummary" tabindex="-1" class="error" role="alert">{{ errorMessage(error) }}</p>
      <NavigationRetry :editor="editor" />
      <div v-if="countContext?.eventId" class="actions">
        <a class="touch text-link" :href="`/events/${countContext.eventId}`">查看盘点凭证</a>
      </div>
      <div v-else-if="stale" class="actions">
        <a v-if="countContext?.binding" class="text-link touch"
          :href="`/drafts/${countContext.binding.id}${renewedVersion ? `?renewVersion=${renewedVersion}` : ''}`">返回草稿，重新审核</a>
        <UButton v-else-if="countContext" class="touch" type="button" :disabled="busy || pending > 0" @click="renewStandalone">
          重新生成盘点审核
        </UButton>
        <a v-else class="text-link touch" :href="`/counts/${data.id}`">重新加载审核</a>
      </div>
      <div v-else-if="approvalId" class="stack">
        <UBadge color="warning" variant="subtle" class="w-fit">待审批</UBadge>
        <a class="text-link touch" :href="`/approvals/${approvalId}`">查看盘点审批</a>
      </div>
      <EditorActions v-else :count="data.rows.length">
        <UButton class="touch" type="button" :disabled="busy || pending > 0" @click="confirm">确认盘点</UButton>
        <UButton v-if="hasDifference" class="touch" type="button" color="neutral" variant="outline"
          :disabled="busy || pending > 0" @click="requestApproval">提交审批</UButton>
      </EditorActions>
      <template #summary>
      <dl class="details">
        <dt>盘点编号</dt><dd>{{ data.id }}</dd>
        <dt>盘点时间</dt><dd><time :datetime="data.observedAt">{{ siteTime(data.observedAt) }}</time></dd>
        <template v-if="countContext">
          <dt>审核摘要</dt><dd class="break-anywhere">{{ data.reviewDigest }}</dd>
          <template v-if="countContext.binding"><dt>草稿版本</dt><dd>{{ countContext.binding.version }}</dd></template>
          <dt>盘点库位</dt>
          <dd><ul><li v-for="place in countContext.places" :key="place.id">{{ placeName(place) }}</li></ul></dd>
        </template>
      </dl>
      <section v-if="countContext" class="stack" aria-label="盘点差异汇总">
        <h2>盘点差异</h2>
        <p>数量一致 {{ countContext.unchanged }} 项 · 未盘点 {{ countContext.blank }} 项</p>
        <ul v-if="countContext.summaries.length" class="stack">
          <li v-for="total in countContext.summaries" :key="total.baseUnit">
            {{ unitName(total.baseUnit) }} · 增加 {{ total.increases }} · 减少 {{ total.decreases }} · 净差 {{ total.net }} · 变动合计 {{ total.touched }}
          </li>
        </ul>
      </section>
      </template>
    </EditorWorkspace>
  </Shell>
</template>
