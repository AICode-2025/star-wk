/** 会员套餐域（Vip 控制器）：路径与参数以 xcwk-server/app/api/route/route.php:20,62 与 Vip.php 实际取参为准 */
import { post } from '../common/request'
import type { NextVipResult, VipItem } from '../types/models'

/** 套餐列表（Vip.php:19-31）：{ data: VipItem[] } */
export function getVipList(): Promise<{ data?: VipItem[] }> {
	return post<{ data?: VipItem[] }>('Vip/getVipList')
}

/** 当前等级 + 下一等级（Vip.php:54-71）：{ nextVip, currentVip, code } */
export function getNextVip(vipId: number): Promise<NextVipResult> {
	return post<NextVipResult>('Vip/getNextVip', { data: { vip_id: vipId } })
}

export function findVip(vipId: number): Promise<VipItem> {
	return post<VipItem>('Vip/find', { data: { vip_id: vipId } })
}

/** 卡密兑换（需登录，Vip.php:74）：参数名 vip_card_no */
export function exchangeByCard(vipCardNo: string): Promise<unknown> {
	return post<unknown>('Vip/exchangeByCard', { data: { vip_card_no: vipCardNo }, needAuth: true })
}

/** 卡密信息预览（公开，Vip.php:130-154）：**扁平结构**，不是嵌套 vip
 * 返回 { code, card_no, used, vip_id, vip_name, vip_level, days, validity_day } */
export interface VipCardInfo {
	code?: number
	card_no?: string
	used?: number
	vip_id?: number
	vip_name?: string
	vip_level?: number
	days?: number
	validity_day?: number
}

export function getVipCardInfo(vipCardNo: string): Promise<VipCardInfo> {
	return post<VipCardInfo>('Vip/getVipCardInfo', { data: { vip_card_no: vipCardNo } })
}
