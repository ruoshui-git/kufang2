<script setup lang="ts">
import CheckoutEditor from './CheckoutEditor.vue'
import CountEditor from './CountEditor.vue'
import SettlementEditor from './SettlementEditor.vue'
import type { StageHandoff } from './browse/stageSelection'
import type { Display } from '../wire'
import type { LoanCountOptions, LoanCountWorkflow } from '../loanCount'

defineProps<{ workflow: LoanCountWorkflow; options: LoanCountOptions; display?: Display; stage?: StageHandoff | null }>()
</script>

<template>
  <CheckoutEditor v-if="workflow.kind === 'checkout'" :workflow="workflow" :options="options" :display="display" :stage="stage">
    <template #actions><slot name="actions" /></template>
  </CheckoutEditor>
  <SettlementEditor v-else-if="workflow.kind === 'settlement'" :workflow="workflow" :options="options" :stage="stage">
    <template #actions><slot name="actions" /></template>
  </SettlementEditor>
  <CountEditor v-else-if="workflow.kind === 'count'" :workflow="workflow" :options="options" :display="display">
    <template #actions><slot name="actions" /></template>
  </CountEditor>
</template>
