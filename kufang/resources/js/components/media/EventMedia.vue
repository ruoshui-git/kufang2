<script setup lang="ts">
import { useCommand } from '../../api'
import { mediaProblem } from '../../media'
import { siteTime } from '../../locale'
import type { EventMediaData } from '../../media'
import type { EventRecord, Session } from '../../wire'
import MediaPreview from './MediaPreview.vue'
import MediaUpload from './MediaUpload.vue'

const props = defineProps<{ data: EventMediaData; session: Session; signed: EventRecord['attachments'] }>()
const { busy, error, submit } = useCommand(() => props.session)
const path = `/events/${props.data.eventId}/media`
const reload = () => window.location.reload()
function signedDetails(id: string) {
  return props.signed.find(file => file.id === id)?.attachedAt
}
async function detach(id: string) {
  if (window.confirm('移除此凭证附件？') && await submit(`${path}/${id}`, {}, 'DELETE')) reload()
}
</script>

<template>
  <section v-if="data.files.length || data.retained.length || data.canEdit" class="stack">
    <h2>凭证附件</h2>
    <p v-if="error" ref="errorSummary" class="error" tabindex="-1" role="alert">{{ mediaProblem(error) }}</p>
    <ul class="stack">
      <li v-for="file in [...data.files, ...data.retained]" :key="file.id" class="panel stack">
        <MediaPreview :file="file" thumbnail :filename-link="Boolean(signedDetails(file.id))" />
        <p v-if="signedDetails(file.id)">签署副本 · {{ siteTime(signedDetails(file.id)!) }} · {{ signed.find(row => row.id === file.id)?.actorId }}</p>
        <UButton v-if="file.canDetach" class="touch w-fit" type="button" variant="outline" color="error" :disabled="busy" @click="detach(file.id)">移除</UButton>
      </li>
    </ul>
    <MediaUpload v-if="data.canEdit" :session="session" :path="path" label="添加补充附件" @saved="reload" />
  </section>
</template>
