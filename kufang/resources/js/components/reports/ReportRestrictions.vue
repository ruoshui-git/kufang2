<script setup lang="ts">
import { siteTime } from '../../locale'
import type { Restriction } from '../../reportBrowse'

defineProps<{ restrictions: Restriction[] }>()
</script>

<template>
  <ul class="restrictions" aria-label="生效筛选条件">
    <li v-for="{ key, label, value } in restrictions" :key="key">
      <span>{{ label }}</span>
      <time v-if="key === 'asOf'" :datetime="value">{{ siteTime(value) }}（纽约时间）</time>
      <span v-else>{{ value }}</span>
    </li>
  </ul>
</template>

<style scoped>
.restrictions { display: flex; flex-wrap: wrap; gap: .5rem; padding: 0; list-style: none; }
.restrictions li { display: flex; flex-wrap: wrap; gap: .5rem; border: 1px solid var(--ui-border); border-radius: .4rem; padding: .3rem .6rem; overflow-wrap: anywhere; }
.restrictions li > :first-child { font-weight: 600; }
</style>
