/**
 * 小程序审核合规接口层
 * 契约：contracts/admin.yaml（待实现，全部走 request()，不使用 Mock）
 */
import { request, type PageResult } from './http'
import type {
  ComplianceOverrideRequest,
  ComplianceRescanData,
  ComplianceRescanRequest,
  ComplianceRule,
  ComplianceRuleCreateRequest,
  ComplianceRuleListQuery,
  ComplianceRuleUpdateRequest,
  ComplianceScanCreateRequest,
  ComplianceScanDetail,
  ComplianceScanListQuery,
  ComplianceScan,
  ComplianceStateListQuery,
  ContentComplianceState,
} from '@/types'

/** GET /compliance/rules — 合规规则列表 */
export function listComplianceRules(query: ComplianceRuleListQuery = {}): Promise<PageResult<ComplianceRule>> {
  return request<PageResult<ComplianceRule>>('/compliance/rules', {
    query: {
      page: query.page,
      page_size: query.page_size,
      keyword: query.keyword,
      rule_type: query.rule_type,
      severity: query.severity,
      status: query.status,
      channel: query.channel,
    },
  })
}

/** GET /compliance/rules/{rule_id} — 合规规则详情 */
export function getComplianceRule(ruleId: number): Promise<ComplianceRule> {
  return request<ComplianceRule>(`/compliance/rules/${ruleId}`)
}

/** POST /compliance/rules — 创建合规规则 */
export function createComplianceRule(payload: ComplianceRuleCreateRequest): Promise<ComplianceRule> {
  return request<ComplianceRule>('/compliance/rules', { method: 'POST', body: payload })
}

/** PATCH /compliance/rules/{rule_id} — 更新合规规则（version+1） */
export function updateComplianceRule(
  ruleId: number,
  payload: ComplianceRuleUpdateRequest,
): Promise<ComplianceRule> {
  return request<ComplianceRule>(`/compliance/rules/${ruleId}`, { method: 'PATCH', body: payload })
}

/** DELETE /compliance/rules/{rule_id} — 删除（软删除置 disabled） */
export function deleteComplianceRule(ruleId: number): Promise<void> {
  return request<void>(`/compliance/rules/${ruleId}`, { method: 'DELETE' })
}

/** POST /compliance/scans — 手动扫描内容合规 */
export function createComplianceScan(payload: ComplianceScanCreateRequest): Promise<ComplianceScanDetail> {
  return request<ComplianceScanDetail>('/compliance/scans', { method: 'POST', body: payload })
}

/** GET /compliance/scans — 合规扫描记录列表 */
export function listComplianceScans(
  query: ComplianceScanListQuery = {},
): Promise<PageResult<ComplianceScan>> {
  return request<PageResult<ComplianceScan>>('/compliance/scans', {
    query: {
      page: query.page,
      page_size: query.page_size,
      target_type: query.target_type,
      target_id: query.target_id,
      result: query.result,
      trigger_type: query.trigger_type,
      channel: query.channel,
    },
  })
}

/** GET /compliance/scans/{scan_id} — 合规扫描详情（含命中明细） */
export function getComplianceScan(scanId: number): Promise<ComplianceScanDetail> {
  return request<ComplianceScanDetail>(`/compliance/scans/${scanId}`)
}

/** POST /compliance/overrides — 合规灰区放行（超管带理由 + confirm=true） */
export function createComplianceOverride(
  payload: ComplianceOverrideRequest,
): Promise<ContentComplianceState> {
  return request<ContentComplianceState>('/compliance/overrides', { method: 'POST', body: payload })
}

/** POST /compliance/rescans — 触发合规重扫任务（confirm=true） */
export function createComplianceRescan(payload: ComplianceRescanRequest): Promise<ComplianceRescanData> {
  return request<ComplianceRescanData>('/compliance/rescans', { method: 'POST', body: payload })
}

/** GET /compliance/items — 内容/渠道合规状态列表 */
export function listComplianceItems(
  query: ComplianceStateListQuery = {},
): Promise<PageResult<ContentComplianceState>> {
  return request<PageResult<ContentComplianceState>>('/compliance/items', {
    query: {
      page: query.page,
      page_size: query.page_size,
      target_type: query.target_type,
      status: query.status,
      channel: query.channel,
      keyword: query.keyword,
    },
  })
}
