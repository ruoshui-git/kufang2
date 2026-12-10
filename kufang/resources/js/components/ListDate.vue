<script setup lang="ts">
import { computed } from 'vue'
import { listDate, siteCivil, siteCutoffTime } from '../locale'

const props = defineProps<{ value: string; showTime?: boolean; cutoff?: boolean }>()
const tooltip = computed(() => props.value.length === 10 ? props.value : siteCivil(props.value).replace('T', ' '))
</script>

<template>
  <UTooltip :text="tooltip"><time :datetime="value">{{ cutoff ? siteCutoffTime(value) : listDate(value, showTime) }}</time></UTooltip>
</template>
