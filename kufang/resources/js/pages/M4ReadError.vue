<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../OperatorShell.vue'
import type { Session } from '../wire'

const { session, error } = defineProps<{ session: Session; error: string; data: null }>()
const messages: Record<string, string> = {
  NOT_FOUND: '该内容不存在或您无权查看。',
  FORBIDDEN: '您无权打开此页面。',
  INVALID_FIELD: '筛选条件无效，请返回首页后重新选择。',
  INVALID_TIME: '所选时间无效，请返回首页后重新选择。',
  RETRYABLE: '服务暂时无法加载此页面，请稍后重试。',
}
</script>

<template>
  <Head title="无法打开页面" />
  <Shell :session="session">
    <h1>无法打开页面</h1>
    <p role="alert">{{ messages[error] ?? '无法加载此页面，请稍后重试。' }}</p>
    <a class="text-link touch" href="/dashboard">返回首页</a>
  </Shell>
</template>
