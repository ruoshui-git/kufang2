<script setup lang="ts">
import AdminShell from '../components/AdminShell.vue'
import { adminSections } from '../admin'
import type { Session } from '../wire'

defineProps<{ session: Session; data: { sections: (keyof typeof adminSections)[] } }>()
</script>

<template>
  <AdminShell title="管理" :session="session">
    <ul v-if="data.sections.length" class="fields">
      <li v-for="section in data.sections" :key="section" class="panel">
        <a class="text-link touch font-semibold" :href="adminSections[section].href">{{ adminSections[section].label }}</a>
      </li>
    </ul>
    <p v-else>当前账号没有可用的管理功能。</p>
  </AdminShell>
</template>
