/** 素材举报域（SucaiReport 控制器）：route.php:67 需登录；举报类型在 sucaiReportType.ts */
import { post } from '../../../common/request'

/** 举报素材（SucaiReport.php add）：参数 sucai_id / sucai_report_type_id / reason */
export function addSucaiReport(params: { sucai_id: number; sucai_report_type_id: number; reason?: string }): Promise<unknown> {
	return post<unknown>('SucaiReport/add', { data: params as unknown as Record<string, unknown>, needAuth: true })
}
