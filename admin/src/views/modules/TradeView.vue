<script setup lang="ts">
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useUserStore } from '@/stores'

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const tabs = computed(() =>
  [
    { path: '/trade/orders', label: '订单管理', permission: ['order.view', 'order.manage'] },
    { path: '/trade/reconcile', label: '对账差异', permission: 'reconcile.manage' },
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
        <h1>交易</h1>
        <p class="sub">
          订单、人工退款与每日对账差异；菜单按权限码 order.view / order.manage / refund.approve / reconcile.manage 控制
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
