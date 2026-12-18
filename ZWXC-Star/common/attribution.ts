/** 归因上报编排：启动异步上报访问、登录成功后绑定 visit_id。
 *  全部失败静默：不 toast、不阻塞页面、不重试轰炸（每次启动/每次登录最多一次）。
 */
import { getToken } from './storage'
import { reportAttributionVisit, bindAttributionVisit } from '../api/attribution'
import { buildVisitReport, getStoredVisitId, getStoredCarriedVisitId } from '../platform/attribution'
import type { AttributionBindRequest, AttributionVisitReportRequest } from '../types/attribution'

let reportPayload: AttributionVisitReportRequest | null = null
let reportTask: Promise<boolean> | null = null
let boundKey = ''

function ensurePayload(launchOptions?: unknown): AttributionVisitReportRequest {
	if (reportPayload === null) {
		reportPayload = buildVisitReport(launchOptions)
	}
	return reportPayload
}

function ensureReported(): Promise<boolean> {
	if (reportTask === null) {
		const payload = ensurePayload()
		reportTask = reportAttributionVisit(payload).then(() => true).catch(() => false)
	}
	return reportTask
}

function bindIfNeeded(): void {
	const visitId = getStoredVisitId()
	const token = getToken()
	if (visitId === '' || token === '') return
	const key = visitId + '|' + token
	if (boundKey === key) return
	boundKey = key
	const payload: AttributionBindRequest = { visit_id: visitId }
	const carried = getStoredCarriedVisitId()
	if (carried !== '' && carried !== visitId) payload.carried_visit_id = carried
	ensureReported().then(() => {
		bindAttributionVisit(payload).catch(() => {
			// 绑定失败（网络/404/409 等）静默，不影响登录与业务
		})
	})
}

/** App onLaunch 调用：同步生成/持久化 visit_id，异步上报访问（不阻塞启动） */
export function startAttribution(launchOptions?: unknown): void {
	ensurePayload(launchOptions)
	setTimeout(() => {
		ensureReported().then((ok) => {
			if (ok && getToken() !== '') bindIfNeeded()
		})
	}, 0)
}

/** 登录成功（含首次注册）调用：绑定当前端 visit_id，不阻塞登录流程 */
export function onLoginSuccess(): void {
	ensurePayload()
	setTimeout(() => {
		bindIfNeeded()
	}, 0)
}
