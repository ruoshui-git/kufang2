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
  <CheckoutEditor v-if="workflow.kind === 'checkout'" :workflow="workflow" :options="options" :display="display" :stage="stage" />
  <SettlementEditor v-else-if="workflow.kind === 'settlement'" :workflow="workflow" :options="options" :stage="stage" />
  <CountEditor v-else-if="workflow.kind === 'count'" :workflow="workflow" :options="options" :display="display" />
</template>
