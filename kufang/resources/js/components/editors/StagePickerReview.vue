<script setup lang="ts">
defineProps<{ busy: boolean; message: string; count: number }>()
const emit = defineEmits<{ accept: []; cancel: [] }>()
</script>

<template>
  <UAlert v-if="message" color="warning" :title="message" />
  <p v-else-if="busy" role="status">正在重新检查所选明细…</p>
  <UAlert v-else-if="count" :title="`已检查 ${count} 个所选来源`" description="加入草稿后，请核对数量和适用的目标库位。">
    <template #actions>
      <UButton type="button" class="touch" @click="emit('accept')">将所选来源加入草稿</UButton>
      <UButton type="button" class="touch" color="neutral" variant="outline" @click="emit('cancel')">放弃所选来源</UButton>
    </template>
  </UAlert>
</template>
