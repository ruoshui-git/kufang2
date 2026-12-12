<script setup lang="ts">
import { kinds, placeName } from '../admin'
import type { StructureScope } from '../warehouse'

export type AdminBranch = StructureScope & { listed: boolean; goLive: boolean; children: AdminBranch[] }
defineProps<{ branch: AdminBranch }>()
const emit = defineEmits<{ select: [id: string]; child: [id: string] }>()
</script>

<template>
  <li class="stack">
    <div class="actions">
      <UButton v-if="branch.listed" class="touch text-start break-anywhere" color="neutral" variant="ghost"
        type="button" @click="emit('select', branch.id)">{{ placeName(branch) }}</UButton>
      <span v-else class="break-anywhere">{{ placeName(branch) }}</span>
      <small class="muted">{{ kinds[branch.kind] }}<template v-if="!branch.active"> · 已停用</template></small>
      <a class="text-link touch" :href="branch.stockHref">查看库存</a>
      <a v-if="branch.goLive" class="text-link touch" :href="`/admin/places/rooms/${branch.id}/go-live`">启用库房</a>
      <UButton v-if="branch.editable" class="touch" color="neutral" variant="outline" size="sm"
        type="button" :aria-label="`添加下级 · ${branch.label}`" @click="emit('child', branch.id)">添加下级</UButton>
    </div>
    <ul v-if="branch.children.length" class="place-children stack">
      <AdminPlaceBranch v-for="child in branch.children" :key="child.id" :branch="child" @select="emit('select', $event)" @child="emit('child', $event)" />
    </ul>
  </li>
</template>
