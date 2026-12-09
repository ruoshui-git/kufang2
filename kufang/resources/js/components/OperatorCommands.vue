<script setup lang="ts">
withDefaults(defineProps<{ accountId?: string; operatorCommandPrefix?: string }>(), { operatorCommandPrefix: "./kufang/run" })
</script>

<template>
  <UCollapsible class="grid gap-2">
    <UButton color="neutral" variant="outline" trailing-icon="i-lucide-chevron-down" class="group touch w-fit"
      :ui="{ trailingIcon: 'group-aria-expanded:rotate-180' }">运维命令</UButton>
    <template #content>
      <UCard :ui="{ body: 'grid gap-3' }">
        <dl class="stack">
          <dt>创建账号</dt>
          <dd><code class="break-anywhere">{{ operatorCommandPrefix }} account-create --login LOGIN --reason REASON</code></dd>
          <dt>初始化首位管理员（空实例）</dt>
          <dd><code class="break-anywhere">{{ operatorCommandPrefix }} account-create --login LOGIN --reason REASON --first-admin</code></dd>
          <dt>启用账号</dt>
          <dd><code class="break-anywhere">{{ operatorCommandPrefix }} account-enable --account {{ accountId ?? 'ACCOUNT_ID' }} --reason REASON</code></dd>
          <dt>停用账号</dt>
          <dd><code class="break-anywhere">{{ operatorCommandPrefix }} account-disable --account {{ accountId ?? 'ACCOUNT_ID' }} --reason REASON</code></dd>
          <dt>重置密码</dt>
          <dd><code class="break-anywhere">{{ operatorCommandPrefix }} password-reset --account {{ accountId ?? 'ACCOUNT_ID' }} --reason REASON</code></dd>
        </dl>
        <p class="muted">创建账号时，从标准输入提供一行新密码。</p>
      </UCard>
    </template>
  </UCollapsible>
</template>
