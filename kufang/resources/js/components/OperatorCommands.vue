<script setup lang="ts">
defineProps<{ accountId?: string }>()
</script>

<template>
  <details class="panel stack">
    <summary class="touch cursor-pointer py-3 font-semibold">运维命令</summary>
    <dl class="stack">
      <dt>创建账号</dt>
      <dd><code class="break-anywhere">./kufang/run account-create --login LOGIN --reason REASON</code></dd>
      <dt>初始化首位管理员（空实例）</dt>
      <dd><code class="break-anywhere">./kufang/run account-create --login LOGIN --reason REASON --first-admin</code></dd>
      <dt>启用账号</dt>
      <dd><code class="break-anywhere">./kufang/run account-enable --account {{ accountId ?? 'ACCOUNT_ID' }} --reason REASON</code></dd>
      <dt>停用账号</dt>
      <dd><code class="break-anywhere">./kufang/run account-disable --account {{ accountId ?? 'ACCOUNT_ID' }} --reason REASON</code></dd>
      <dt>重置密码</dt>
      <dd><code class="break-anywhere">./kufang/run password-reset --account {{ accountId ?? 'ACCOUNT_ID' }} --reason REASON</code></dd>
    </dl>
    <p class="muted">创建账号时，从标准输入提供一行新密码。</p>
  </details>
</template>
