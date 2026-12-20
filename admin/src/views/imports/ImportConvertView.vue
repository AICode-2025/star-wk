<script setup lang="ts">
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import UiEmpty from '@/components/UiEmpty.vue'
import { useUserStore } from '@/stores'
import FileImportPanel from './FileImportPanel.vue'
import BijiImportPanel from './BijiImportPanel.vue'

type SourceKey = 'file' | 'biji'

const route = useRoute()
const router = useRouter()
const userStore = useUserStore()

const canFile = computed(() => userStore.hasPermission(['resource.import', 'resource.edit']))
const canBiji = computed(() => userStore.hasPermission('integration.manage'))

const tabs = computed(() => [
  ...(canFile.value ? [{ key: 'file' as const, label: '文件导入' }] : []),
  ...(canBiji.value ? [{ key: 'biji' as const, label: '得到大脑' }] : []),
])

const activeSource = computed<SourceKey>(() => {
  const raw = typeof route.query.source === 'string' ? route.query.source : ''
  if (raw === 'biji' && canBiji.value) return 'biji'
  if (raw === 'file' && canFile.value) return 'file'
  return tabs.value[0]?.key ?? 'file'
})

function switchSource(source: SourceKey): void {
  if (activeSource.value === source) return
  void router.replace({ path: '/import-convert', query: { ...route.query, source } })
}
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>导入与转换</h1>
        <p class="sub">按来源统一管理资源导入任务：文件导入（CSV/ZIP）与得到大脑只读导入</p>
      </div>
      <div class="tab-nav">
        <button
          v-for="tab in tabs"
          :key="tab.key"
          class="tab-link"
          :class="{ active: activeSource === tab.key }"
          type="button"
          @click="switchSource(tab.key)"
        >
          {{ tab.label }}
        </button>
      </div>
    </header>

    <div v-if="tabs.length === 0" class="card">
      <UiEmpty description="当前账号无导入权限" />
    </div>
    <FileImportPanel v-else-if="activeSource === 'file'" />
    <BijiImportPanel v-else />
  </section>
</template>

<style scoped>
/* 窄屏下页面容器不得被内部宽表撑开，横向滚动只发生在表格容器内 */
.page {
  min-width: 0;
  max-width: 100%;
}

@media (max-width: 600px) {
  .page-head {
    align-items: flex-start;
  }

  .tab-nav {
    flex-wrap: wrap;
  }
}
</style>
