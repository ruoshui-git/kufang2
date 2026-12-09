<script setup lang="ts">
import { ref } from 'vue'
import ScanLookup from './ScanLookup.vue'
import LotDates from './LotDates.vue'
import FieldInput from './FieldInput.vue'
import BarcodeForm from './BarcodeForm.vue'
import { queryPath } from '../admin'
import { ApiError, api, errorMessage, handleAccessError, useCommand } from '../api'
import { emptyLotEvidence, lotEvidence } from '../trace'
import { kindName, siteTime } from '../locale'
import type { CatalogItem, LotEvidence, PageRows, Posted, ScanMatch, Session } from '../wire'

type Trace = { id: string; itemId: string; version: number; printCode: string; barcodes: string[] }
type Lot = Trace & LotEvidence & { code: string }
type Unit = Trace & { assetTag: string; manufacturerSerial: string | null; codePath: string | null; state: keyof typeof states }
const states = { physical: '在库', on_loan: '借出', terminal: '已离开库存', never_stocked: '未入库' }
const props = defineProps<{ session: Session; item: CatalogItem; writable: boolean }>()
const { busy, error, submit } = useCommand(() => props.session)
const lot = ref<Lot>()
const unit = ref<Unit>()
const history = ref<PageRows<Posted>>()
const message = ref('')
const reading = ref(false)
const register = ref(false)
const dates = ref(emptyLotEvidence())
const code = ref('')
const serial = ref('')
let id = ''

async function lookup(match: ScanMatch) {
  message.value = ''
  if (match.type !== props.item.tracking && !(match.type === 'unit' && props.item.tracking === 'serial') || match.itemId !== props.item.id) {
    message.value = '请选择属于此物品的批次或单件。'
    return
  }
  reading.value = true
  register.value = false
  history.value = undefined
  lot.value = unit.value = undefined
  try {
    if (match.type === 'lot') {
      lot.value = await api<Lot>(`/lots/${match.id}`)
      dates.value = lotEvidence(lot.value)
    } else {
      unit.value = await api<Unit>(`/units/tracked/${match.id}`)
      serial.value = unit.value.manufacturerSerial ?? ''
      await loadHistory()
    }
  } catch (failure) {
    readError(failure)
  } finally {
    reading.value = false
  }
}
function readError(failure: unknown) {
  if (failure instanceof ApiError && failure.status === 401 && handleAccessError(failure)) return
  message.value = '无法查看记录，请重新搜索。'
}
async function loadHistory(cursor?: string) {
  if (!unit.value) return
  try {
    history.value = await api<PageRows<Posted>>(queryPath(`/units/tracked/${unit.value.id}/history`, { cursor }))
  } catch (failure) {
    readError(failure)
  }
}

function generateTag() {
  code.value = `ASSET-${crypto.randomUUID()}`
}
function create() {
  register.value = true
  lot.value = unit.value = undefined
  history.value = undefined
  code.value = serial.value = ''
  dates.value = emptyLotEvidence()
  id = crypto.randomUUID()
}

async function save() {
  const itemId = props.item.id
  if (props.item.tracking === 'lot') {
    const result = lot.value
      ? await submit<Lot>(`/lots/${lot.value.id}`, { ...dates.value, expectedVersion: lot.value.version }, 'PUT')
      : await submit<Lot>('/lots', { id, itemId, code: code.value, ...dates.value })
    if (result) await lookup({ type: 'lot', id: result.id, itemId, code: '', label: '', codePath: null })
  } else {
    const manufacturerSerial = serial.value || null
    const result = unit.value
      ? await submit<Unit>(`/units/tracked/${unit.value.id}`, { manufacturerSerial, expectedVersion: unit.value.version }, 'PUT')
      : await submit<Unit>('/units/tracked', { id, itemId, assetTag: code.value, manufacturerSerial })
    if (result) await lookup({ type: 'unit', id: result.id, itemId, code: '', label: '', codePath: null })
  }
}
</script>

<template>
  <section class="panel stack" aria-labelledby="trace-heading">
    <h2 id="trace-heading">{{ item.tracking === 'lot' ? '批次' : '单件' }}</h2>
    <ScanLookup browse :types="[item.tracking === 'lot' ? 'lot' : 'unit']" :item-id="item.id" :disabled="busy || reading" @pick="lookup" />
    <p v-if="message" role="status" class="muted">{{ message }}</p>
    <UButton v-if="writable && !item.retired" class="touch w-fit" color="neutral" variant="outline" type="button" @click="create">
      {{ item.tracking === 'lot' ? '登记批次' : '登记单件' }}
    </UButton>

    <div v-if="lot || unit" class="stack">
      <dl class="details">
        <dt>{{ lot ? '批次编码' : '资产标签' }}</dt><dd>{{ lot?.code ?? unit?.assetTag }}</dd>
        <dt>打印编码</dt><dd>{{ lot?.printCode ?? unit?.printCode }}</dd>
        <template v-if="unit">
          <dt>状态</dt><dd>{{ states[unit.state] }}</dd>
          <dt v-if="unit.codePath">库位</dt><dd v-if="unit.codePath">{{ unit.codePath }}</dd>
          <dt>制造商序列号</dt><dd>{{ unit.manufacturerSerial ?? '—' }}</dd>
        </template>
        <template v-else-if="lot">
          <dt>生产日期</dt><dd>{{ lot.manufacturedOn ?? '未知' }}</dd>
          <dt>有效期</dt><dd>{{ lot.first ?? '未知' }}<template v-if="lot.last && lot.last !== lot.first"> 至 {{ lot.last }}</template></dd>
        </template>
      </dl>
      <a v-if="unit" class="text-link touch" :href="queryPath('/browse/locations', { profile: 'operator', unitId: unit.id, serialDetail: true })">查看此单件库存</a>
      <template v-if="history">
        <h3>流转记录</h3>
        <ul v-if="history.rows.length">
          <li v-for="event in history.rows" :key="event.eventId">
            <a class="text-link touch" :href="`/events/${event.eventId}/print`">{{ kindName(event.kind) }} · {{ siteTime(event.effectiveAt) }}</a>
          </li>
        </ul>
        <p v-else>没有可查看的流转记录。</p>
        <UButton v-if="history.nextCursor" type="button" class="touch w-fit" color="neutral" variant="outline" @click="loadHistory(history.nextCursor)">下一页记录</UButton>
      </template>
    </div>
    <form v-if="writable && (register || lot || unit)" class="stack" aria-label="维护批次或单件" @submit.prevent="save">
      <fieldset class="stack" :disabled="busy || reading">
        <FieldInput v-if="register" id="trace-code" v-model="code" :label="item.tracking === 'lot' ? '批次编码' : '资产标签'" required />
        <UButton v-if="register && item.tracking === 'serial'" type="button" class="touch w-fit" color="neutral" variant="outline"
          @click="generateTag">生成资产标签</UButton>
        <LotDates v-if="item.tracking === 'lot'" v-model="dates" />
        <FieldInput v-else id="trace-serial" v-model="serial" label="制造商序列号" />
        <p v-if="error" ref="errorSummary" tabindex="-1" class="error" role="alert">{{ errorMessage(error) }}</p>
        <UButton class="touch w-fit" type="submit">{{ register ? '登记' : '保存资料' }}</UButton>
      </fieldset>
    </form>
    <BarcodeForm v-if="writable && lot" :key="lot.id" :session="session" kind="lot" :id="lot.id" :barcodes="lot.barcodes" />
    <BarcodeForm v-if="writable && unit" :key="unit.id" :session="session" kind="unit" :id="unit.id" :barcodes="unit.barcodes" />
  </section>
</template>
