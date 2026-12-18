<script setup lang="ts">
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useUserStore } from '@/stores'

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const tabs = computed(() =>
  [
    { path: '/members/entitlements', label: '权益管理', permission: 'entitlement.manage' },
    { path: '/members/plans', label: 'VIP 套餐', permission: 'membership_plan.manage' },
    { path: '/members/settings', label: '会员设置', permission: 'setting.manage' },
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
        <h1>会员</h1>
        <p class="sub">
          权益管理、VIP 套餐与会员设置；菜单按权限码 entitlement.manage / membership_plan.manage / setting.manage 控制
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
