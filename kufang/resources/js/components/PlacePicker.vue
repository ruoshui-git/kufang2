<script setup lang="ts">
import { computed, ref } from 'vue'
import PlaceBranch, { type Branch } from './PlaceBranch.vue'
import type { PlaceOption } from '../wire'

const props = defineProps<{ fieldName: string; places: PlaceOption[]; disabled: boolean; invalid: boolean; label?: string; fallback?: string }>()
const selected = defineModel<string>({ required: true })
const open = ref(false)

const branches = computed(() => {
  const nodes = new Map(props.places.map(place => [place.id, { ...place, children: [] } as Branch]))
  const roots: Branch[] = []
  for (const node of nodes.values()) {
    const parent = node.parentId === null ? undefined : nodes.get(node.parentId)
    if (parent) parent.children.push(node)
    else roots.push(node)
  }
  return roots
})
const chosen = computed(() => props.places.find(place => place.id === selected.value))
const valueLabel = computed(() => chosen.value?.label ?? props.fallback ?? '')
const fieldLabel = computed(() => props.label ?? '入库库位')
</script>

<template>
  <div class="field">
    <span class="font-semibold">{{ fieldLabel }}</span>
    <UButton class="touch w-full justify-start break-anywhere" type="button" variant="outline" color="neutral"
      :disabled="disabled" :aria-expanded="open" :aria-controls="fieldName" :aria-invalid="invalid || undefined"
      :aria-describedby="invalid ? 'draft-error' : undefined" @click="open = !open">
      {{ valueLabel || `选择${fieldLabel}` }}
    </UButton>
    <small v-if="chosen?.codePath" class="muted break-anywhere">{{ chosen.codePath }}</small>
    <div v-show="open" :id="fieldName" class="place-picker">
      <p v-if="!branches.length">没有可选的入库库位。</p>
      <ul v-else :aria-label="`可选${fieldLabel}`">
        <PlaceBranch v-for="branch in branches" :key="branch.id" :branch="branch"
          :selected="selected" :field-name="fieldName" :disabled="disabled" @pick="selected = $event" />
      </ul>
    </div>
  </div>
</template>
