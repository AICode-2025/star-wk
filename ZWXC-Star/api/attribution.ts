/** 流量来源归因接口（openapi.yaml）：
 *  - reportAttributionVisit：匿名上报，不附 JWT、失败不 toast；
 *  - bindAttributionVisit：登录后绑定匿名 visit_id，失败不 toast、不触发跳登录。
 */
import { postApi } from '../common/request'
import type {
	AttributionBindData,
	AttributionBindRequest,
	AttributionVisitReportData,
	AttributionVisitReportRequest
} from '../types/attribution'

/** POST /attribution/visits：公开匿名访问上报 */
export function reportAttributionVisit(payload: AttributionVisitReportRequest): Promise<AttributionVisitReportData> {
	return postApi<AttributionVisitReportData>('attribution/visits', {
		body: payload as unknown as Record<string, unknown>,
		toastError: false,
		skipAuthRedirect: true,
		anonymous: true
	})
}

/** POST /attribution/bind：登录用户绑定当前端 visit_id（及可选 carried_visit_id） */
export function bindAttributionVisit(payload: AttributionBindRequest): Promise<AttributionBindData> {
	return postApi<AttributionBindData>('attribution/bind', {
		body: payload as unknown as Record<string, unknown>,
		toastError: false,
		skipAuthRedirect: true
	})
}
