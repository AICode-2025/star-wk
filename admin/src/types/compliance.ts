/**
 * 小程序审核合规类型，字段口径对齐 contracts/admin.yaml
 * 相关路径：/compliance/rules、/compliance/rules/{rule_id}、/compliance/scans、/compliance/scans/{scan_id}、
 *          /compliance/overrides、/compliance/rescans、/compliance/items
 * 相关权限：compliance.view / compliance.manage / compliance.override
 */

import type { PageQuery } from '@/api/http'
import type { AccountStatus } from './common'
import type { JobStatus } from './resource'

export type ComplianceChannel = 'mp'

export type ComplianceSeverity = 'hard' | 'warn'

export type ComplianceRuleType =
  | 'keyword'
  | 'regex'
  | 'category'
  | 'external_link'
  | 'qrcode'
  | 'induced_share'
  | 'medical_finance'
  | 'other'

export type ComplianceTargetType = 'resource' | 'article'

export type ComplianceScanResult = 'pass' | 'warn' | 'block'

export type ComplianceScanTriggerType = 'publish' | 'batch_publish' | 'manual' | 'rescan_rule'

export type ComplianceStatus = 'not_scanned' | 'pass' | 'warn' | 'block' | 'overridden'

export type ComplianceEngine = 'local'

export type ComplianceAppliesTo = 'all' | 'resource' | 'article'

export type ComplianceMatchField = 'all' | 'title' | 'summary' | 'content' | 'extra' | 'url' | 'tags'

export interface ComplianceRule {
  rule_id: number
  code: string
  name: string
  rule_type: ComplianceRuleType
  severity: ComplianceSeverity
  applies_to: ComplianceAppliesTo
  match_field: ComplianceMatchField
  pattern?: string | null
  params?: Record<string, unknown> | null
  channel: ComplianceChannel
  engine: ComplianceEngine
  status: AccountStatus
  version: number
  description?: string | null
  created_by?: number | null
  updated_by?: number | null
  created_at: string
  updated_at: string
}

export interface ComplianceRuleListQuery extends PageQuery {
  keyword?: string
  rule_type?: ComplianceRuleType | ''
  severity?: ComplianceSeverity | ''
  status?: AccountStatus | ''
  channel?: ComplianceChannel | ''
}

export interface ComplianceRuleCreateRequest {
  code: string
  name: string
  rule_type: ComplianceRuleType
  severity: ComplianceSeverity
  applies_to?: ComplianceAppliesTo
  match_field?: ComplianceMatchField
  pattern?: string | null
  params?: Record<string, unknown> | null
  channel?: ComplianceChannel
  engine?: ComplianceEngine
  status?: AccountStatus
  description?: string
}

export interface ComplianceRuleUpdateRequest {
  name?: string
  rule_type?: ComplianceRuleType
  severity?: ComplianceSeverity
  applies_to?: ComplianceAppliesTo
  match_field?: ComplianceMatchField
  pattern?: string | null
  params?: Record<string, unknown> | null
  channel?: ComplianceChannel
  status?: AccountStatus
  description?: string
}

export interface ComplianceHit {
  hit_id: number
  scan_id: number
  target_type: ComplianceTargetType
  target_id: number
  rule_id?: number | null
  rule_code: string
  rule_type: ComplianceRuleType
  severity: ComplianceSeverity
  field_name: string
  matched_snippet?: string
  created_at: string
}

export interface ComplianceScan {
  scan_id: number
  target_type: ComplianceTargetType
  target_id: number
  channel: ComplianceChannel
  trigger_type: ComplianceScanTriggerType
  engine: ComplianceEngine
  rule_version: number
  result: ComplianceScanResult
  hard_hit_count: number
  warn_hit_count: number
  operator_id: number
  scanned_at: string
}

export interface ComplianceScanDetail extends ComplianceScan {
  hits: ComplianceHit[]
}

export interface ComplianceScanListQuery extends PageQuery {
  target_type?: ComplianceTargetType | ''
  target_id?: number
  result?: ComplianceScanResult | ''
  trigger_type?: ComplianceScanTriggerType | ''
  channel?: ComplianceChannel | ''
}

export interface ComplianceScanCreateRequest {
  target_type: ComplianceTargetType
  target_id: number
  channel?: ComplianceChannel
}

export interface ContentComplianceSummary {
  channel: ComplianceChannel
  status: ComplianceStatus
  reason?: string | null
  latest_scan_id?: number | null
  rule_version?: number | null
  hit_count?: number
  overridden_by?: number | null
  override_reason?: string | null
  overridden_at?: string | null
}

export interface ContentComplianceState extends ContentComplianceSummary {
  target_type: ComplianceTargetType
  target_id: number
  created_at: string
  updated_at: string
}

export interface ComplianceStateListQuery extends PageQuery {
  target_type?: ComplianceTargetType | ''
  status?: ComplianceStatus | ''
  channel?: ComplianceChannel | ''
  keyword?: string
}

export interface ComplianceBlockedChannel {
  channel: 'mp-weixin'
  error_code: 42213 | 42214
  scan_id: number
  result: ComplianceScanResult
  reason: string
  hits: ComplianceHit[]
}

export interface ComplianceBlockData {
  scan_id: number
  result: ComplianceScanResult
  error_code: 42213 | 42214
  reason?: string | null
  hits: ComplianceHit[]
}

export interface ComplianceOverrideRequest {
  target_type: ComplianceTargetType
  target_id: number
  channel?: ComplianceChannel
  reason: string
  latest_scan_id?: number | null
  confirm: boolean
}

export interface ComplianceRescanRequest {
  target_types?: ComplianceTargetType[]
  channel?: ComplianceChannel
  confirm: boolean
}

export interface ComplianceRescanData {
  job_id: number
  job_type: 'compliance_rescan'
  status: JobStatus
  channel?: ComplianceChannel
  target_types?: ComplianceTargetType[]
}
