<script setup lang="ts">
import type { PlaceOption } from '../wire'

export type Branch = PlaceOption & { children: Branch[] }

defineProps<{ branch: Branch; selected: string; fieldName: string; disabled: boolean }>()
const emit = defineEmits<{ pick: [id: string] }>()
</script>

<template>
  <li>
    <details v-if="branch.children.length" open>
      <summary class="touch cursor-pointer py-3">{{ branch.label }} · {{ branch.codePath ?? branch.code }}</summary>
      <label v-if="branch.selectable" class="place-choice touch">
        <input type="radio" :name="fieldName" :value="branch.id" :checked="branch.id === selected"
          :disabled="disabled" @change="emit('pick', branch.id)" />
        选择 {{ branch.label }} · {{ branch.codePath ?? branch.code }}
      </label>
      <ul class="place-children">
        <PlaceBranch v-for="child in branch.children" :key="child.id" :branch="child"
          :selected="selected" :field-name="fieldName" :disabled="disabled" @pick="emit('pick', $event)" />
      </ul>
    </details>
    <label v-else-if="branch.selectable" class="place-choice touch">
      <input type="radio" :name="fieldName" :value="branch.id" :checked="branch.id === selected"
        :disabled="disabled" @change="emit('pick', branch.id)" />
      {{ branch.label }} · {{ branch.codePath ?? branch.code }}
    </label>
    <span v-else>{{ branch.label }} · {{ branch.codePath ?? branch.code }}</span>
  </li>
</template>
