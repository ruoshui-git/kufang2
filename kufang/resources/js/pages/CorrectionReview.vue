<script setup lang="ts">
import DraftReview from './DraftReview.vue'
import type { DraftInitial, EventRecord, Session } from '../wire'

const { data, session } = defineProps<{ data: EventRecord; session: Session }>()
const initial: DraftInitial = {
  id: crypto.randomUUID(),
  kind: 'correction',
  input: {
    originalId: data.posted.eventId,
    correction: { mode: data.eligibleActions[0] ?? 'provenance', reason: '', effectiveAt: null },
  },
}
</script>

<template>
  <DraftReview :initial="initial" :session="session" :original-record="data" />
</template>
