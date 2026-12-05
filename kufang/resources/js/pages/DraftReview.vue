<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Shell from '../OperatorShell.vue'
import ReceiptEditor from '../components/ReceiptEditor.vue'
import TransferEditor from '../components/TransferEditor.vue'
import { placeName } from '../admin'
import { errorMessage, useCommand } from '../api'
import { conditions, kindName, siteTime, unitName } from '../locale'
import type {
  CatalogOptions, Display, Draft, GeneratedLotGroup, ItemOption, NewDraftLot, PlaceOption,
  PlaceSummary, Posted, ReceiptInput, Session, TransferInput,
} from '../wire'

const { data, session, itemOptions, placeOptions, display } = defineProps<{
  data: Draft
  session: Session
  itemOptions?: ItemOption[]
  placeOptions?: PlaceOption[]
  display?: Display
  rememberedDestination?: PlaceSummary | null
  generatedLotGroups?: GeneratedLotGroup[]
  canGenerateLots?: boolean
  catalogOptions?: CatalogOptions
}>()
const { busy, error, showError, submit } = useCommand(() => session)
const dirty = ref(false)
const pendingScans = ref(0)
function startScan() {
  pendingScans.value++
  return () => { pendingScans.value-- }
}
const title = computed(() => `审核${kindName(data.kind)}草稿`)
const fields = computed(() => {
  const match = error.value?.field?.match(/^\/input\/lines\/(\d+)\/(itemId|to|entryUnit|qty|allocations)(?:\/|$)/)
  const names = { itemId: '物品', to: '入库库位', entryUnit: '录入单位', qty: '数量', allocations: '分配明细' }
  if (!match || !error.value?.field) return {}
  return {
    [error.value.field]: `第 ${Number(match[1]) + 1} 项 · ${names[match[2] as keyof typeof names]}`,
  }
})

const pendingPreference = ref<{ placeId: string | null }>()
async function savePreference() {
  if (!pendingPreference.value) return
  const result = await submit(`/preferences/destinations/${data.kind}`, pendingPreference.value, 'PUT')
  if (result) window.location.replace(`/drafts/${data.id}`)
}

async function save(input: ReceiptInput | TransferInput, newLots: NewDraftLot[], preference?: string | null) {
  if (pendingScans.value) return false
  const path = `/drafts/${data.id}`
  const result = newLots.length
    ? await submit<Draft>(`${path}/receipt-lots`, { expectedVersion: data.version, input, newLots })
    : await submit<Draft>(path, { expectedVersion: data.version, input }, 'PUT')
  if (!result) return false
  if (preference === undefined) {
    window.location.replace(path)
  } else {
    pendingPreference.value = { placeId: preference }
    await savePreference()
  }
  return true
}

function saveTransfer(input: TransferInput, preference?: string | null) {
  return save(input, [], preference)
}

async function confirm() {
  if (data.status !== 'draft' || dirty.value || pendingScans.value) return
  const result = await submit<Posted>(`/drafts/${data.id}/confirm`, { expectedVersion: data.version })
  if (result) window.location.assign(`/events/${result.eventId}/print`)
}
</script>

<template>
  <Head title="审核草稿" />
  <Shell :session="session">
    <h1>{{ title }}</h1>
    <section class="panel stack" aria-label="草稿信息">
      <dl class="details">
        <dt>草稿编号</dt><dd>{{ data.id }}</dd>
        <dt>版本</dt><dd>{{ data.version }}</dd>
        <dt>状态</dt><dd>{{ data.status === 'draft' ? '待入账' : '已入账' }}</dd>
        <dt>生效时间</dt><dd>{{ data.input.effectiveAt ? siteTime(data.input.effectiveAt) : '入账时生效' }}</dd>
        <template v-if="data.input.note"><dt>备注</dt><dd class="verbatim">{{ data.input.note }}</dd></template>
        <template v-if="data.input.replacesCorrectionId">
          <dt>替代的更正记录</dt><dd>{{ data.input.replacesCorrectionId }}</dd>
        </template>
        <template v-if="data.kind === 'receipt'">
          <template v-if="data.input.donorId"><dt>捐赠人编号</dt><dd>{{ data.input.donorId }}</dd></template>
          <template v-if="data.input.declared">
            <dt>申报金额</dt><dd>{{ data.input.declared.amount }} {{ data.input.declared.currency }}</dd>
          </template>
        </template>
        <template v-if="data.kind === 'issue'"><dt>用途</dt><dd>{{ kindName(data.input.purpose) }}</dd></template>
      </dl>

      <template v-if="data.kind === 'receipt' && data.input.evidence?.length">
        <h2>凭证</h2>
        <ul class="list-disc ps-5">
          <li v-for="attachment in data.input.evidence" :key="attachment.uploadId">
            {{ attachment.filename }}（{{ attachment.required ? '必需' : '可选' }}）
          </li>
        </ul>
      </template>
    </section>

    <p v-if="error" id="draft-error" ref="errorSummary" tabindex="-1" class="error" role="alert">{{ errorMessage(error, fields) }}</p>
    <a v-if="error?.code === 'STALE_VERSION'" class="text-link touch" :href="`/drafts/${data.id}`">重新加载草稿</a>

    <div v-if="pendingPreference" class="panel stack">
      <p>草稿已保存。请完成默认库位设置。</p>
      <div class="actions">
        <UButton class="touch" type="button" :disabled="busy" @click="savePreference">重试保存默认库位</UButton>
        <a class="touch text-link" :href="`/drafts/${data.id}`">返回已保存的草稿</a>
      </div>
    </div>

    <ReceiptEditor v-else-if="data.kind === 'receipt' && data.status === 'draft'" :id="data.id"
      v-model:dirty="dirty" :input="data.input" :item-options="itemOptions" :place-options="placeOptions"
      :session="session" :display="display" :remembered="rememberedDestination" :catalog-options="catalogOptions"
      :generated-lot-groups="generatedLotGroups" :can-generate-lots="canGenerateLots" :busy="busy" :error="error"
      :pending-scans="pendingScans" :start-scan="startScan" :save-draft="save" @validation="showError" />

    <TransferEditor v-else-if="data.kind === 'transfer' && data.status === 'draft'" v-model:dirty="dirty"
      :input="data.input" :places="placeOptions ?? []" :display="display" :remembered="rememberedDestination" :busy="busy" @save="saveTransfer" />

    <section v-else class="stack" aria-labelledby="draft-lines">
      <h2 id="draft-lines">物品明细</h2>
      <ol class="stack">
        <li v-for="(line, index) in data.input.lines" :key="index" class="panel">
          <dl class="details">
            <dt>物品</dt><dd>{{ display?.items[line.itemId]?.name ?? '—' }}</dd>
            <dt>数量</dt><dd>{{ line.qty }} {{ unitName(line.entryUnit) }}</dd>
            <template v-if="'from' in line"><dt>来源库位</dt><dd>{{ placeName(display?.places[line.from]) }}</dd></template>
            <template v-if="'to' in line"><dt>目标库位</dt><dd>{{ placeName(display?.places[line.to]) }}</dd></template>
            <template v-if="'condition' in line"><dt>状态</dt><dd>{{ conditions[line.condition] }}</dd></template>
            <template v-if="'confirmExpired' in line && line.confirmExpired">
              <dt>过期处理</dt><dd>已确认</dd>
            </template>
            <template v-if="line.allocations.length">
              <dt>分配数量</dt>
              <dd>
                <ul>
                  <li v-for="(allocation, number) in line.allocations" :key="number">
                    {{ allocation.qty }}
                    <span v-if="allocation.lotId"> · 批次 {{ display?.lots[allocation.lotId] ?? '—' }}</span>
                    <span v-if="allocation.unitId"> · 单件 {{ display?.units[allocation.unitId] ?? '—' }}</span>
                    <ul v-if="allocation.damageFrom?.length">
                      <li v-for="source in allocation.damageFrom" :key="source.deltaId">
                        损坏数量 {{ source.qty }}，来源 {{ source.deltaId }}
                      </li>
                    </ul>
                  </li>
                </ul>
              </dd>
            </template>
          </dl>
        </li>
      </ol>
    </section>

    <a v-if="data.eventId" class="text-link touch" :href="`/events/${data.eventId}/print`">查看打印凭证</a>
    <form v-if="data.status === 'draft'" class="actions" @submit.prevent="confirm">
      <UButton class="touch" type="submit" :disabled="busy || dirty || pendingScans > 0">{{ busy ? '正在处理…' : '确认入账' }}</UButton>
      <small v-if="pendingScans" class="muted">请先完成或取消查找。</small>
      <small v-else-if="dirty" class="muted">请先保存更改。</small>
    </form>
  </Shell>
</template>
