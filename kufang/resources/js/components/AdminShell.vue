<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import Shell from '../OperatorShell.vue'
import type { Session } from '../wire'

defineProps<{ title: string; session: Session; parent?: { label: string; href: string } }>()
</script>

<template>
  <Head :title="title" />
  <Shell :session="session">
    <nav v-if="title !== '管理'" aria-label="当前位置" class="actions">
      <a class="text-link touch" href="/admin">管理</a>
      <a v-if="parent" class="text-link touch" :href="parent.href">{{ parent.label }}</a>
    </nav>
    <h1 class="break-anywhere">{{ title }}</h1>
    <slot />
  </Shell>
</template>
