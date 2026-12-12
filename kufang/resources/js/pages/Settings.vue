<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { ref, watch } from 'vue'
import Shell from '../OperatorShell.vue'
import { errorMessage, useCommand } from '../api'
import DisplayPreferences from '../components/DisplayPreferences.vue'
import ReportPeriodFields from '../components/reports/ReportPeriodFields.vue'
import { moreLinks } from '../operatorRoutes'
import { installInstructions, installState, requestInstall } from '../pwa'
import type { ReportQuery } from '../reportBrowse'
import { resolvePeriod, type DateRange, type PeriodChoice } from '../reportPeriods'
import type { DisplayPreference, Session } from '../wire'

const props = defineProps<{
  session: Session
  displayPreferences: DisplayPreference
  defaultDateRange: DateRange | null
  siteDay: string
}>()
const choice = ref<PeriodChoice | null>(props.defaultDateRange)
const dates = ref<ReportQuery>(props.defaultDateRange ? resolvePeriod(props.defaultDateRange, props.siteDay) : {})
const valid = ref(true)
const saved = ref(false)
const { busy, error, submit } = useCommand(() => props.session)
const fields = {
  '/defaultDateRange/days': '最近天数',
  '/defaultDateRange/from': '起始日期',
  '/defaultDateRange/through': '结束日期',
}

watch(choice, () => { saved.value = false })

async function save() {
  const range = choice.value
  if (!valid.value || range?.kind === 'quarter' || range?.kind === 'manual') return
  const result = await submit<{ defaultDateRange: DateRange | null }>('/operator/preferences/date-range', {
    defaultDateRange: range,
  }, 'PUT')
  if (result) saved.value = true
}
</script>

<template>
  <Head title="设置" />
  <Shell :session="session">
    <h1>设置</h1>
    <DisplayPreferences :session="session" :initial="displayPreferences" />
    <form class="panel stack" aria-labelledby="default-date-heading" @submit.prevent="save">
      <h2 id="default-date-heading">默认日期范围</h2>
      <p>适用于首页的货物流动、货物流动列表、借用、盘点记录和活动。</p>
      <fieldset class="min-w-0" :disabled="busy">
        <ReportPeriodFields v-model="dates" v-model:choice="choice" v-model:valid="valid" :today="siteDay" settings />
      </fieldset>
      <UAlert v-if="error" color="error" role="alert" :description="errorMessage(error, fields)" />
      <p v-if="saved" role="status">默认日期范围已保存。</p>
      <UButton type="submit" class="touch w-fit" :disabled="busy || !valid">保存默认日期范围</UButton>
    </form>
    <section class="panel stack" aria-labelledby="install-heading">
      <h2 id="install-heading">安装应用</h2>
      <p v-if="installState === 'installed'" role="status">已安装</p>
      <UButton v-else-if="installState === 'prompt'" type="button" class="touch w-fit"
        icon="i-lucide-download" @click="requestInstall">安装应用</UButton>
      <p v-else>{{ installInstructions() }}</p>
    </section>
    <a :href="moreLinks.notifications.href" class="text-link touch w-fit">{{ moreLinks.notifications.label }}</a>
  </Shell>
</template>
