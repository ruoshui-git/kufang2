<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed } from 'vue'
import Shell from '../OperatorShell.vue'
import { destinations } from '../operatorRoutes'
import type { Session } from '../wire'

const props = defineProps<{ title: string; session: Session; parent?: { label: string; href: string } }>()
const breadcrumbs = computed(() => [
  { label: '库房', to: destinations.home.href, external: true },
  ...(props.title === '管理' ? [] : [{ label: '管理', to: '/admin', external: true }]),
  ...(props.parent ? [{ label: props.parent.label, to: props.parent.href, external: true }] : []),
  { label: props.title },
])
</script>

<template>
  <Head :title="title" />
  <Shell :session="session">
    <UBreadcrumb :items="breadcrumbs" aria-label="当前位置" />
    <header class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
      <h1 class="break-anywhere">{{ title }}</h1>
      <div v-if="$slots.actions" class="ml-auto flex flex-wrap items-center justify-end gap-2">
        <slot name="actions" />
      </div>
    </header>
    <slot />
  </Shell>
</template>
