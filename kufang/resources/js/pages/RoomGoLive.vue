<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { ref } from 'vue'
import Shell from '../OperatorShell.vue'
import { errorMessage, useCommand } from '../api'
import { useEditorAsync } from '../editorAsync'
import { siteTime } from '../locale'
import type { GoLiveStatus } from '../movement'
import type { Session } from '../wire'

const props = defineProps<{ session: Session; data: GoLiveStatus }>()
const room = ref({ ...props.data.room })
const confirmed = ref(false)
const { error, submit } = useCommand(() => props.session)
const { locked, run } = useEditorAsync()

async function activate() {
  if (!confirmed.value || !props.data.canGoLive || !props.data.hasOpening || room.value.phase !== 'commissioning') return
  await run(async () => {
    const result = await submit<Pick<GoLiveStatus['room'], 'revision' | 'phase' | 'liveAt'>>(
      `/rooms/${room.value.id}/go-live`, { expectedRevision: room.value.revision },
    )
    if (result) {
      Object.assign(room.value, result)
      confirmed.value = false
    }
  })
}
</script>

<template>
  <Head title="启用库房" />
  <Shell :session="session">
    <a class="text-link touch" href="/warehouse">返回库房</a>
    <h1>启用库房</h1>
    <section class="panel stack">
      <h2 class="break-anywhere">{{ room.label }} · {{ room.codePath }}</h2>
      <div v-if="room.phase === 'live'" role="status">
        <p>库房已启用。<template v-if="room.liveAt"> 启用时间：{{ siteTime(room.liveAt) }}</template></p>
        <a class="text-link touch" href="/operations">进入作业</a>
      </div>
      <template v-else>
        <p v-if="!data.hasOpening">此库房还没有经过审核的期初库存。请先完成期初库存审核，再启用库房。空库房也可审核零条期初库存。</p>
        <p v-if="!data.canGoLive">当前账号无法启用此库房，或库房已停用。</p>
        <form v-if="data.hasOpening && data.canGoLive" class="stack" @submit.prevent="activate">
          <p>启用后即可办理日常库存作业，且无法退回筹备阶段或替换期初库存。</p>
          <label class="place-choice touch">
            <input v-model="confirmed" type="checkbox" :disabled="locked" /> 我确认永久启用此库房
          </label>
          <UButton class="touch w-fit" type="submit" :disabled="locked || !confirmed || error?.code === 'STALE_VERSION'">确认启用库房</UButton>
        </form>
        <p v-if="error" ref="errorSummary" tabindex="-1" role="alert" class="error">{{ errorMessage(error) }}</p>
        <a v-if="error?.code === 'STALE_VERSION'" class="text-link touch" :href="`/admin/places/rooms/${room.id}/go-live`">刷新库房状态</a>
      </template>
    </section>
    <a class="text-link touch" href="/operations">返回作业</a>
  </Shell>
</template>
