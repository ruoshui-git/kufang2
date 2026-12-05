<script setup lang="ts">
import { computed, ref } from 'vue'
import AdminShell from '../components/AdminShell.vue'
import OperatorCommands from '../components/OperatorCommands.vue'
import { adminSections, placeName } from '../admin'
import { errorMessage, useCommand } from '../api'
import type { Account, Grant, PlaceScope, Session } from '../wire'

const props = defineProps<{
  session: Session
  data: { account: Account; grants: Grant[]; capabilities: { global: string[]; scoped: string[] } }
  placeOptions: PlaceScope[]
  operatorCommandPrefix?: string
}>()
const { busy, error, submit } = useCommand(() => props.session)
let nextKey = 0
const grants = ref(props.data.grants.map(grant => ({ ...grant, key: nextKey++ })))
const saved = ref(false)
const names: Record<string, string> = {
  read: '查看', receipt: '入库', issue: '发放', dispose: '报废', transfer: '调拨', lend: '借出', settle: '借用结算',
  damage: '登记损坏', repair: '维修', count: '盘点', adjust: '调整', correct: '更正', recover_custody: '追回物品',
  backdate: '补录', commission: '启用库房', retire_place: '停用库位', approve: '审批', report: '报表', attach: '附件',
  manage_places: '管理库位', open_stock: '期初登记', catalog_read: '查看目录', catalog_write: '编辑目录',
  manage_grants: '管理权限', manage_people: '管理人员和活动',
}
const body = computed(() => grants.value.map(({ name, placeId, mode }) => ({ name, placeId, mode })))
const initial = ref(JSON.stringify(body.value))
const changed = computed(() => JSON.stringify(body.value) !== initial.value)

function changeName(grant: Grant) {
  if (props.data.capabilities.global.includes(grant.name)) grant.placeId = null
  if (grant.name !== 'adjust' && grant.name !== 'dispose' && grant.mode === 'approval') grant.mode = 'direct'
}
async function save() {
  saved.value = false
  const result = await submit<{ grants: Grant[] }>('/admin/grants', { accountId: props.data.account.id, grants: body.value }, 'PUT')
  if (!result) return
  if (props.data.account.id === props.session.accountId) {
    window.location.assign('/admin')
    return
  }
  grants.value = result.grants.map(grant => ({ ...grant, key: nextKey++ }))
  initial.value = JSON.stringify(body.value)
  saved.value = true
}
</script>

<template>
  <AdminShell :title="data.account.login" :session="session" :parent="adminSections.access">
    <p>账号状态：{{ data.account.enabled ? '已启用' : '已停用' }}</p>
    <OperatorCommands :account-id="data.account.id" :operator-command-prefix="operatorCommandPrefix" />
    <form class="panel stack" aria-labelledby="grants-title" @submit.prevent="save">
      <h2 id="grants-title">权限</h2>
      <p class="muted">操作按最近的库位权限判定。调整和报废可以要求第二人审批。</p>
      <fieldset v-for="(grant, index) in grants" :key="grant.key" class="panel fields" :disabled="busy">
        <legend>权限 {{ index + 1 }}</legend>
        <div class="field">
          <label :for="`grant-name-${grant.key}`">操作</label>
          <select :id="`grant-name-${grant.key}`" v-model="grant.name" class="touch" @change="changeName(grant)">
            <option v-for="name in [...data.capabilities.global, ...data.capabilities.scoped]" :key="name" :value="name">{{ names[name] ?? name }}</option>
          </select>
        </div>
        <div class="field">
          <label :for="`grant-place-${grant.key}`">库位范围</label>
          <select :id="`grant-place-${grant.key}`" v-model="grant.placeId" class="touch" :disabled="data.capabilities.global.includes(grant.name)">
            <option :value="null">全局</option>
            <option v-if="grant.placeId && !placeOptions.some(place => place.id === grant.placeId)" :value="grant.placeId">当前范围不可见</option>
            <option v-for="place in placeOptions" :key="place.id" :value="place.id">{{ placeName(place) }}</option>
          </select>
        </div>
        <div class="field">
          <label :for="`grant-mode-${grant.key}`">权限方式</label>
          <select :id="`grant-mode-${grant.key}`" v-model="grant.mode" class="touch">
            <option value="direct">直接允许</option>
            <option value="deny">拒绝</option>
            <option v-if="grant.name === 'adjust' || grant.name === 'dispose'" value="approval">须审批</option>
          </select>
        </div>
        <UButton type="button" class="touch self-end w-fit" color="neutral" variant="outline" @click="grants.splice(index, 1)">移除此权限</UButton>
      </fieldset>
      <p v-if="error" ref="errorSummary" tabindex="-1" class="error" role="alert">{{ errorMessage(error) }}</p>
      <p v-if="saved && !changed" role="status">权限已保存。</p>
      <div class="actions">
        <UButton type="button" class="touch" color="neutral" variant="outline" :disabled="busy"
          @click="grants.push({ key: nextKey++, name: 'read', placeId: null, mode: 'direct' })">添加权限</UButton>
        <UButton type="submit" class="touch" :disabled="busy || !changed">保存权限</UButton>
      </div>
    </form>
  </AdminShell>
</template>
