<script setup lang="ts">
import { extendLocale } from '@nuxt/ui/composables/defineLocale'
import { en, zh_cn } from '@nuxt/ui/locale'

const locale = extendLocale(en, zh_cn)
</script>

<template>
  <UApp :locale="locale" :toaster="null">
    <slot />
  </UApp>
</template>
