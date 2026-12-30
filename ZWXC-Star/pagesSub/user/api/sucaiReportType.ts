/** 举报类型域（SucaiReportType 控制器）：route.php:22 公开 */
import { post } from '../../../common/request'

export interface ReportTypeItem {
	sucai_report_type_id: number
	name?: string
	sucai_report_type_name?: string
}

/** 举报类型列表（SucaiReportType.php findAll）：后端 `ok($list)` 直接返回数组，
 *  即 body.data 就是 ReportTypeItem[]（不是 {data:[]} 再套一层）。 */
export function findAllReportType(): Promise<ReportTypeItem[]> {
	return post<ReportTypeItem[]>('SucaiReportType/findAll')
}
