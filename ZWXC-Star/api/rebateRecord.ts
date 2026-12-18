/** 分润记录域（RebateRecord 控制器）：route.php:72 需登录 */
import { post } from '../common/request'

export interface RebateItem {
	rebate_record_id: number
	money?: string | number
	rebate_type?: number
	create_time?: number
	user?: { nickname?: string; headimg?: string }
}

/** 分润记录（RebateRecord.php）：rebate_type 过滤 */
export function findRebateRecordList(params: { page?: number; limit?: number; rebate_type?: number } = {}): Promise<{ data?: RebateItem[]; total?: number; money?: string | number }> {
	return post<{ data?: RebateItem[]; total?: number; money?: string | number }>('RebateRecord/findRebateRecordList', {
		data: params as unknown as Record<string, unknown>,
		needAuth: true
	})
}
