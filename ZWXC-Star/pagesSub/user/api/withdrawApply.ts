/** 提现域（WithdrawApply 控制器）：route.php:73 需登录 */
import { post } from '../../../common/request'
import type { WithdrawItem } from '../../../types/models'

export function findWithdrawList(params: { page?: number; limit?: number } = {}): Promise<{ data?: WithdrawItem[]; total?: number }> {
	return post<{ data?: WithdrawItem[]; total?: number }>('WithdrawApply/findList', {
		data: params as unknown as Record<string, unknown>,
		needAuth: true
	})
}

/** 提现（WithdrawApply.php）：apply_money / pay_type / wx_realname / alipay_account / ali_realname */
export function withdraw(params: {
	apply_money: number
	pay_type?: number
	wx_realname?: string
	alipay_account?: string
	ali_realname?: string
}): Promise<unknown> {
	return post<unknown>('WithdrawApply/withdraw', { data: params as unknown as Record<string, unknown>, needAuth: true })
}

/** 已提现金额（WithdrawApply.php:116-123）：后端 `ok(round(...))` 直接返回标量数字 */
export function getAlreadyWithdraw(): Promise<number> {
	return post<number>('WithdrawApply/getAlreadyWithdraw', { needAuth: true })
}
