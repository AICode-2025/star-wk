<script setup lang="ts">
import type { ComplianceHit } from '@/types'
import {
  COMPLIANCE_RULE_TYPE_OPTIONS,
  COMPLIANCE_SEVERITY_OPTIONS,
  COMPLIANCE_SEVERITY_TAG,
  optionLabel,
} from '@/constants/enums'
import { formatDateTime } from '@/utils/format'

defineProps<{
  hits: ComplianceHit[]
  emptyText?: string
}>()
</script>

<template>
  <el-table :data="hits" row-key="hit_id" size="small" :empty-text="emptyText ?? '无命中明细'">
    <el-table-column label="命中 ID" width="80">
      <template #default="{ row }">
        <span class="mono">{{ row.hit_id }}</span>
      </template>
    </el-table-column>
    <el-table-column label="规则编码" min-width="130">
      <template #default="{ row }">
        <span class="mono">{{ row.rule_code }}</span>
      </template>
    </el-table-column>
    <el-table-column label="类型" width="110">
      <template #default="{ row }">{{ optionLabel(COMPLIANCE_RULE_TYPE_OPTIONS, row.rule_type) }}</template>
    </el-table-column>
    <el-table-column label="级别" width="120">
      <template #default="{ row }">
        <el-tag :type="COMPLIANCE_SEVERITY_TAG[row.severity as 'hard' | 'warn']" size="small" effect="light">
          {{ optionLabel(COMPLIANCE_SEVERITY_OPTIONS, row.severity) }}
        </el-tag>
      </template>
    </el-table-column>
    <el-table-column label="命中字段" width="110">
      <template #default="{ row }">
        <span class="mono">{{ row.field_name }}</span>
      </template>
    </el-table-column>
    <el-table-column label="命中片段（截断/脱敏）" min-width="200">
      <template #default="{ row }">
        <span v-if="row.matched_snippet">{{ row.matched_snippet }}</span>
        <span v-else class="muted">—</span>
      </template>
    </el-table-column>
    <el-table-column label="命中时间" width="150">
      <template #default="{ row }">
        <span class="mono muted">{{ formatDateTime(row.created_at) }}</span>
      </template>
    </el-table-column>
  </el-table>
</template>
