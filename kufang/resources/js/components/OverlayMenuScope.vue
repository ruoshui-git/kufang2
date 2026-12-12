<script setup lang="ts">
import { portalTargetInjectionKey } from '@nuxt/ui/composables/usePortal'
import { computed, provide, useTemplateRef } from 'vue'

const target = useTemplateRef('target')
// Keep floating controls within the enclosing dialog's stacking and focus scope.
provide(portalTargetInjectionKey, computed(() => target.value ?? false))
</script>

<template>
  <div ref="target" class="contents"><slot /></div>
</template>
