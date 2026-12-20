import type {
  AttributionOrderPage,
  AttributionOrderQuery,
  AttributionSourcePage,
  AttributionSourceQuery,
  AttributionSummary,
  AttributionSummaryQuery,
  ReportExportFile,
  ReportExportQuery,
  ReportOverview,
  ReportOverviewQuery,
  ReportTrendsData,
  ReportTrendsQuery,
} from '@/types'
import { API_BASE_URL, ApiError, notifyUnauthorized, request, type ApiResponse } from './http'

/** GET /adminapi/reports/overview（权限 report.view） */
export function getReportOverview(query: ReportOverviewQuery = {}): Promise<ReportOverview> {
  return request<ReportOverview>('/reports/overview', {
    query: {
      date_from: query.date_from,
      date_to: query.date_to,
    },
  })
}

/** GET /adminapi/reports/trends（权限 report.view；metrics 逗号分隔 1..5 个） */
export function getReportTrends(query: ReportTrendsQuery): Promise<ReportTrendsData> {
  return request<ReportTrendsData>('/reports/trends', {
    query: {
      metrics: query.metrics.join(','),
      granularity: query.granularity,
      date_from: query.date_from,
      date_to: query.date_to,
    },
  })
}

/** GET /adminapi/reports/attribution/summary（权限 report.view） */
export function getAttributionSummary(
  query: AttributionSummaryQuery = {},
): Promise<AttributionSummary> {
  return request<AttributionSummary>('/reports/attribution/summary', {
    query: {
      date_from: query.date_from,
      date_to: query.date_to,
      channel: query.channel,
      source_type: query.source_type,
      source: query.source,
      utm_source: query.utm_source,
      utm_medium: query.utm_medium,
      utm_campaign: query.utm_campaign,
    },
  })
}

/** GET /adminapi/reports/attribution/sources（权限 report.view；分页 + 排序白名单） */
export function getAttributionSources(
  query: AttributionSourceQuery = {},
): Promise<AttributionSourcePage> {
  return request<AttributionSourcePage>('/reports/attribution/sources', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      date_from: query.date_from,
      date_to: query.date_to,
      granularity: query.granularity,
      channel: query.channel,
      source_type: query.source_type,
      source: query.source,
      utm_source: query.utm_source,
      utm_medium: query.utm_medium,
      utm_campaign: query.utm_campaign,
    },
  })
}

/** GET /adminapi/reports/attribution/orders（权限 report.view；默认仅 attributed） */
export function getAttributionOrders(
  query: AttributionOrderQuery = {},
): Promise<AttributionOrderPage> {
  return request<AttributionOrderPage>('/reports/attribution/orders', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      date_from: query.date_from,
      date_to: query.date_to,
      attribution_status: query.attribution_status,
      channel: query.channel,
      source_type: query.source_type,
      source: query.source,
      utm_source: query.utm_source,
      utm_medium: query.utm_medium,
      utm_campaign: query.utm_campaign,
      order_id: query.order_id,
      order_no: query.order_no,
      user_id: query.user_id,
      biz_type: query.biz_type,
      order_status: query.order_status,
    },
  })
}

function filenameFromDisposition(disposition: string | null, fallback: string): string {
  if (!disposition) return fallback
  const match = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disposition)
  if (!match?.[1]) return fallback
  try {
    return decodeURIComponent(match[1])
  } catch {
    // 文件名编码非法时退回原始值，避免导出因文件名解析失败
    return match[1]
  }
}

/**
 * GET /adminapi/reports/export（权限 report.view；CSV 流为显式非 Envelope 例外）
 * 成功返回 CSV Blob；失败仍按统一 Envelope JSON 解析并抛出 ApiError。
 */
export async function exportReportCsv(query: ReportExportQuery): Promise<ReportExportFile> {
  const params = new URLSearchParams()
  params.append('report', query.report)
  if (query.date_from) params.append('date_from', query.date_from)
  if (query.date_to) params.append('date_to', query.date_to)
  if (query.status) params.append('status', query.status)

  const headers = new Headers()
  headers.set('Accept', 'text/csv, application/json')
  let response: Response
  try {
    response = await fetch(`${API_BASE_URL}/reports/export?${params.toString()}`, {
      method: 'GET',
      headers,
      credentials: 'include',
    })
  } catch {
    throw new ApiError(-1, '网络异常，请检查后端服务是否可用')
  }

  if (!response.ok) {
    let payload: Partial<ApiResponse<unknown>> | null = null
    try {
      payload = (await response.json()) as Partial<ApiResponse<unknown>>
    } catch {
      // 错误响应体非 JSON 时保持 null，下方按 HTTP 状态码兜底生成 ApiError
      payload = null
    }
    const error = new ApiError(
      payload?.code ?? response.status,
      payload?.message || `导出失败（HTTP ${response.status}）`,
      payload?.request_id ?? '',
      response.status,
      payload?.data ?? null,
    )
    if (response.status === 401) {
      notifyUnauthorized('/reports/export', error)
    }
    throw error
  }

  const fallback = `${query.report}_${query.date_from ?? ''}_${query.date_to ?? ''}.csv`
  const filename = filenameFromDisposition(response.headers.get('Content-Disposition'), fallback)
  const blob = await response.blob()
  return { blob, filename }
}
