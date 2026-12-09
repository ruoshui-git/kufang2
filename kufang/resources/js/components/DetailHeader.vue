<script setup lang="ts">
import type { DropdownMenuItem } from '@nuxt/ui'

type Action = { label: string; to: string; icon?: string }
defineProps<{ title: string; back?: Action; primary?: Action; actions?: DropdownMenuItem[] }>()
</script>

<template>
  <header class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2" data-detail-header>
    <div class="flex min-w-0 items-center gap-2">
      <UButton v-if="back" :to="back.to" external color="neutral" variant="ghost" icon="i-lucide-chevron-left" class="touch"
        :aria-label="back.label.startsWith('返回') ? back.label : `返回${back.label}`"
        data-detail-back><span class="hidden sm:inline">返回</span></UButton>
      <h1 class="break-anywhere">{{ title }}</h1>
    </div>
    <div v-if="primary || actions?.length" class="flex flex-wrap items-center gap-2">
      <UButton v-if="primary" :to="primary.to" external :icon="primary.icon" class="touch" data-detail-primary>{{ primary.label }}</UButton>
      <UDropdownMenu v-if="actions?.length" :items="actions" :content="{ align: 'end', collisionPadding: 12 }"
        :ui="{ item: 'min-h-8 max-sm:min-h-(--touch-size)' }">
        <UButton type="button" color="neutral" variant="outline" icon="i-lucide-ellipsis" class="touch justify-center" aria-label="更多操作" data-detail-menu />
      </UDropdownMenu>
    </div>
  </header>
</template>
