<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Shell from '../OperatorShell.vue'
import FieldInput from '../components/FieldInput.vue'
import { errorMessage, useCommand } from '../api'
import { placeName } from '../admin'
import { useEditorAsync } from '../editorAsync'
import type { LoanContext } from '../loanCount'
import type { Display, Loan, PlaceOption, Posted, Session } from '../wire'

const { data, session, display, placeOptions, loanContext } = defineProps<{
  data: Loan; session: Session; display?: Display; placeOptions?: PlaceOption[]; loanContext?: LoanContext
}>()
const outstanding = computed(() => data.allocations.filter(allocation => allocation.remaining !== '0'))
const chosen = ref(outstanding.value[0]?.id ?? '')
const allocation = computed(() => outstanding.value.find(line => line.id === chosen.value))
const qty = ref(allocation.value?.remaining ?? '')
const to = ref(allocation.value?.origin ?? '')
const outcome = ref<'returned' | 'damaged' | 'lost'>('returned')
const { error, submit } = useCommand(() => session)
const { locked: busy, run } = useEditorAsync()
const fields = { '/lines/0/qty': '数量', '/lines/0/to': '归还库位', '/lines/0/outcome': '结算结果' }

function selectAllocation() {
  qty.value = allocation.value?.remaining ?? ''
  to.value = allocation.value?.origin ?? ''
}

function settle() {
  const selected = allocation.value
  if (!selected) return
  return run(async navigate => {
    const result = await submit<Posted>('/settlements', {
      effectiveAt: null,
      lines: [{
        loanAllocationId: selected.id,
        memberId: data.memberId,
        qty: qty.value,
        lotId: selected.lotId,
        unitId: selected.unitId,
        outcome: outcome.value,
        to: outcome.value === 'lost' ? null : to.value,
      }],
    })
    if (result) navigate(`/events/${result.eventId}/print`)
  })
}
</script>

<template>
  <Head title="借用结算" />
  <Shell :session="session">
    <h1>借用结算</h1>
    <dl class="details panel">
      <dt>借用记录</dt><dd>{{ data.checkoutId }}</dd>
      <dt>借用人</dt><dd>{{ loanContext?.memberName ?? data.memberId }}</dd>
      <dt>应还日期</dt><dd>{{ data.dueOn ?? '未指定' }}</dd>
    </dl>
    <div class="actions">
      <a class="touch text-link" :href="`/loans/${data.checkoutId}`">查看借出记录</a>
      <a v-if="allocation" class="touch text-link" :href="`/settlements/new?allocation=${allocation.id}`">使用草稿结算</a>
    </div>
    <p v-if="!outstanding.length">此借用记录已全部结算。</p>
    <template v-else>
      <p v-if="error" id="settlement-error" ref="errorSummary" class="error" tabindex="-1" role="alert">
        {{ errorMessage(error, fields) }}
      </p>
      <form class="panel" @submit.prevent="settle">
        <fieldset :disabled="busy" class="stack">
          <legend>结算明细</legend>
          <div class="field">
            <label for="allocation">借用明细</label>
            <select id="allocation" v-model="chosen" class="touch" @change="selectAllocation">
              <option v-for="line in outstanding" :key="line.id" :value="line.id">
                {{ display?.items[line.itemId]?.name ?? '物品' }} · {{ placeName(display?.places[line.origin]) }} · 未还 {{ line.remaining }}
              </option>
            </select>
          </div>
          <dl v-if="allocation" class="details">
            <dt>借出库位</dt><dd>{{ placeName(display?.places[allocation.origin]) }}</dd>
            <dt>借出数量</dt><dd>{{ allocation.lent }}</dd>
            <dt>未还数量</dt><dd>{{ allocation.remaining }}</dd>
            <template v-if="allocation.lotId"><dt>批次</dt><dd>{{ display?.lots[allocation.lotId] ?? '—' }}</dd></template>
            <template v-if="allocation.unitId"><dt>单件编号</dt><dd>{{ display?.units[allocation.unitId] ?? '—' }}</dd></template>
          </dl>
          <div class="fields">
            <FieldInput id="quantity" v-model="qty" label="数量（基本单位）" inputmode="decimal" required
              :invalid="error?.field === '/lines/0/qty'"
              :aria-describedby="error?.field === '/lines/0/qty' ? 'settlement-error' : undefined" />
            <div class="field">
              <label for="outcome">结算结果</label>
              <select id="outcome" v-model="outcome" class="touch"
                :aria-invalid="error?.field === '/lines/0/outcome' || undefined"
                :aria-describedby="error?.field === '/lines/0/outcome' ? 'settlement-error' : undefined">
                <option value="returned">完好归还</option>
                <option value="damaged">损坏归还</option>
                <option value="lost">遗失</option>
              </select>
            </div>
          </div>
          <div v-if="outcome !== 'lost'" class="field">
            <label for="destination">归还库位</label>
            <select id="destination" v-model="to" class="touch" required
              :aria-invalid="error?.field === '/lines/0/to' || undefined"
              :aria-describedby="error?.field === '/lines/0/to' ? 'settlement-error' : undefined">
              <option value="" disabled>选择库位</option>
              <option v-if="allocation && !placeOptions?.some(place => place.id === allocation?.origin)" :value="allocation.origin">
                {{ placeName(display?.places[allocation.origin]) }}
              </option>
              <option v-for="place in placeOptions" :key="place.id" :value="place.id">{{ place.label }} · {{ place.codePath ?? place.code }}</option>
            </select>
          </div>
          <UButton class="touch w-fit" type="submit" :disabled="busy">{{ busy ? '正在登记…' : '登记结算' }}</UButton>
        </fieldset>
      </form>
    </template>
  </Shell>
</template>
