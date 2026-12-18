import { ApiError } from '@/api/http'
import type {
  ArticleListItem,
  ComplianceBlockData,
  ContentComplianceSummary,
} from '@/types'

/** 从发布接口 422/42213、422/42214 响应中提取 data.compliance（ComplianceBlockData） */
export function extractComplianceBlock(error: unknown): ComplianceBlockData | null {
  if (!(error instanceof ApiError)) return null
  if (error.code !== 42213 && error.code !== 42214) return null
  const data = error.data
  if (!data || typeof data !== 'object' || Array.isArray(data)) return null
  const compliance = (data as Record<string, unknown>).compliance
  if (!compliance || typeof compliance !== 'object' || Array.isArray(compliance)) return null
  return compliance as ComplianceBlockData
}

/** 发布被拦错误码中文说明（42213 硬拦截 / 42214 灰区待超管放行） */
export function complianceErrorLabel(code: number | undefined): string {
  if (code === 42213) return '42213 小程序审核合规硬拦截'
  if (code === 42214) return '42214 小程序审核合规灰区需超管放行'
  return code ? `${code} 合规拦截` : '合规拦截'
}

/** 资讯/周报发布后的 mp_compliance 提示（不整体回滚，仅小程序不可见） */
export function articleComplianceNotice(
  article: Pick<ArticleListItem, 'mp_compliance'>,
): { type: 'warning' | 'error' | 'info'; text: string } | null {
  const summary: ContentComplianceSummary | undefined = article.mp_compliance
  if (!summary) return null
  const reason = summary.reason ? `：${summary.reason}` : ''
  if (summary.status === 'block') {
    return {
      type: 'error',
      text: `已发布到 APP/H5/WEB，但小程序渠道合规硬拦截（block${reason}），小程序不可见；hard 不可放行，请修改内容后重新发布。`,
    }
  }
  if (summary.status === 'warn') {
    return {
      type: 'warning',
      text: `已发布到 APP/H5/WEB，但小程序渠道合规灰区警告（warn${reason}），小程序不可见；需超管在合规状态页带理由放行。`,
    }
  }
  if (summary.status === 'overridden') {
    return {
      type: 'info',
      text: `小程序渠道合规已由超管放行（overridden）${summary.override_reason ? `：${summary.override_reason}` : ''}。`,
    }
  }
  return null
}
