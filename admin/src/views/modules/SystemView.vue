<script setup lang="ts">
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useUserStore } from '@/stores'

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const tabs = computed(() =>
  [
    { path: '/system/admins', label: '管理员', permission: 'admin.manage' },
    { path: '/system/roles', label: '角色权限', permission: 'role.manage' },
    { path: '/system/audit-logs', label: '审计日志', permission: 'audit.view' },
  ].filter((item) => userStore.hasPermission(item.permission)),
)

function goTab(path: string): void {
  if (route.path !== path) void router.push(path)
}
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>系统</h1>
        <p class="sub">
          管理员、角色权限与审计日志；菜单按权限码 admin.manage / role.manage / audit.view 控制
        </p>
      </div>
      <div class="tab-nav">
        <button
          v-for="item in tabs"
          :key="item.path"
          class="tab-link"
          :class="{ active: route.path === item.path }"
          type="button"
          @click="goTab(item.path)"
        >
          {{ item.label }}
        </button>
      </div>
    </header>
    <router-view />
  </section>
</template>
