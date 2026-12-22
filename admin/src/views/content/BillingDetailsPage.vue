<script setup lang="ts">
import { computed, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { ArrowLeft } from '@element-plus/icons-vue'
import ListErrorBar from '@/components/ListErrorBar.vue'
import { useContentBillingStore, type BillingBizTypeFilter } from '@/stores/content'
import type { CreditTransaction } from '@/api/content-flow'
import { formatContentDateTime, formatContentPrice } from './contentFormat'

interface BizTab {
  key: BillingBizTypeFilter
  label: string
}

const BIZ_TYPE_TABS: BizTab[] = [
  { key: '', label: '全部' },
  { key: 'chat', label: '对话' },
  { key: 'article', label: '文章' },
  { key: 'image', label: '图片' },
  { key: 'video', label: '视频' },
  { key: 'distribution', label: '分发' },
  { key: 'grant_addon', label: '增量包' },
  { key: 'grant_subscription', label: '订阅赠送' },
  { key: 'admin_adjust', label: '管理调整' },
]

const BIZ_LABEL: Record<string, string> = {
  chat: '对话',
  article: '文章',
  image: '图片',
  video: '视频',
  distribution: '分发',
  grant_addon: '增量包',
  grant_subscription: '订阅赠送',
  admin_adjust: '管理调整',
}

const BIZ_CLASS: Record<string, string> = {
  chat: 'biz-chat',
  article: 'biz-article',
  image: 'biz-image',
  video: 'biz-video',
  distribution: 'biz-distribution',
  grant_addon: 'biz-addon',
  grant_subscription: 'biz-subscription',
  admin_adjust: 'biz-adjust',
}

const store = useContentBillingStore()
const router = useRouter()

const emptyText = computed(() => {
  if (store.error && store.items.length === 0) return '加载失败，请点击重试'
  if (store.loading && store.items.length === 0) return '加载中…'
  return `暂无${store.bizType ? '该类型' : ''}的扣费记录`
})

function bizLabel(bizType: string): string {
  return BIZ_LABEL[bizType] ?? bizType
}

function bizClass(bizType: string): string {
  return BIZ_CLASS[bizType] ?? 'biz-adjust'
}

function handleBizTypeChange(value: string | number | boolean | undefined): void {
  void store.setBizType(String(value ?? '') as BillingBizTypeFilter)
}

function handlePageChange(page: number): void {
  void store.setPage(page)
}

function rowTime(row: CreditTransaction): string {
  return formatContentDateTime(row.created_at)
}

onMounted(() => {
  void store.load()
})
</script>

<template>
  <section class="page">
    <header class="page-head">
      <div class="page-title">
        <h1>用量明细</h1>
        <p class="sub">所有积分扣减与发放的明细记录</p>
      </div>
      <div class="page-actions">
        <el-button :icon="ArrowLeft" @click="router.push('/content-creation/workspace/subscription')">
          返回订阅
        </el-button>
      </div>
    </header>

    <div class="filter-bar">
      <el-radio-group :model-value="store.bizType" @change="handleBizTypeChange">
        <el-radio-button v-for="tab in BIZ_TYPE_TABS" :key="tab.key || 'all'" :value="tab.key">
          {{ tab.label }}
        </el-radio-button>
      </el-radio-group>
    </div>

    <div class="card">
      <ListErrorBar
        v-if="store.error"
        :message="store.error"
        :loading="store.loading"
        @retry="store.load()"
      />
      <el-table
        v-loading="store.loading"
        :data="store.items"
        row-key="id"
        :empty-text="emptyText"
        style="width: 100%"
      >
        <el-table-column label="时间" min-width="150">
          <template #default="{ row }">
            <span class="cell-muted">{{ rowTime(row) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="类型" width="106">
          <template #default="{ row }">
            <span class="biz-badge" :class="bizClass(row.biz_type)">{{ bizLabel(row.biz_type) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="模型" min-width="140">
          <template #default="{ row }">
            <span class="cell-mono">{{ row.model_id ?? '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="描述" min-width="200" show-overflow-tooltip>
          <template #default="{ row }">
            <span class="cell-remark">{{ row.remark ?? '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="单价" width="96" align="right">
          <template #default="{ row }">
            <span class="cell-mono">{{ formatContentPrice(row.unit_price) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="计量" width="100" align="right">
          <template #default="{ row }">
            <span class="cell-mono">{{ row.units?.toLocaleString() ?? '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="变动" width="110" align="right">
          <template #default="{ row }">
            <span :class="['amount', row.direction === 'debit' ? 'is-debit' : 'is-credit']">
              {{ row.direction === 'debit' ? '-' : '+' }}{{ row.amount.toLocaleString() }}
            </span>
          </template>
        </el-table-column>
        <el-table-column label="套餐余额" width="110" align="right">
          <template #default="{ row }">
            <span class="cell-mono">{{ row.balance_after_sub.toLocaleString() }}</span>
          </template>
        </el-table-column>
        <el-table-column label="永久余额" width="110" align="right">
          <template #default="{ row }">
            <span class="cell-mono">{{ row.balance_after_addon.toLocaleString() }}</span>
          </template>
        </el-table-column>
      </el-table>

      <div v-if="store.pages > 1" class="pager">
        <span>第 {{ store.page }} / {{ store.pages }} 页 · 共 {{ store.total }} 条</span>
        <el-pagination
          :current-page="store.page"
          :page-size="store.pageSize"
          :total="store.total"
          layout="prev, pager, next"
          background
          small
          @current-change="handlePageChange"
        />
      </div>
    </div>
  </section>
</template>

<style scoped>
.filter-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-3);
}

.cell-muted {
  color: var(--muted);
  font-size: var(--font-size-xs);
}

.cell-mono {
  color: var(--muted);
  font-family: var(--mono);
  font-size: var(--font-size-xs);
}

.cell-remark {
  color: var(--text);
  font-size: var(--font-size-xs);
}

.biz-badge {
  display: inline-flex;
  align-items: center;
  padding: 1px 8px;
  color: var(--text-2);
  font-size: var(--font-size-2xs);
  font-weight: var(--font-weight-semibold);
  background: var(--line-2);
  border-radius: var(--radius-pill);
}

.biz-chat {
  color: var(--primary-deep);
  background: var(--primary-soft);
}

.biz-article {
  color: var(--primary-deep);
  background: var(--blue-soft);
}

.biz-image {
  color: var(--green-deep);
  background: var(--green-soft);
}

.biz-video {
  color: var(--red);
  background: var(--red-soft);
}

.biz-distribution {
  color: var(--amber-deep);
  background: var(--amber-soft);
}

.biz-addon,
.biz-subscription {
  color: var(--gold);
  background: var(--violet-soft);
}

.amount {
  font-weight: var(--font-weight-semibold);
  font-variant-numeric: tabular-nums;
}

.is-debit {
  color: var(--red);
}

.is-credit {
  color: var(--green);
}
</style>
