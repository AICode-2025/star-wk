/** 会员额度域（VipUnlock 控制器）：route.php:61 需登录 */
import { post } from '../common/request'

/** 会员额度累计（VipUnlock.php:63 getTotalUnlock）：后端直接返回标量数字，用 Number() 取 */
export function getTotalUnlock(): Promise<number> {
	return post<number>('VipUnlock/getTotalUnlock', { needAuth: true })
}

/** 今日已用会员额度（VipUnlock.php:71 getTodayUnlock）：后端直接返回标量数字 */
export function getTodayUnlock(): Promise<number> {
	return post<number>('VipUnlock/getTodayUnlock', { needAuth: true })
}

export function addVipUnlock(sucaiId: number): Promise<unknown> {
	return post<unknown>('VipUnlock/add', { data: { sucai_id: sucaiId }, needAuth: true })
}

/** 是否已用会员额度解锁过（VipUnlock.php:80-88）：后端 `ok(1/0)` 返回标量 */
export function getVipUnlock(sucaiId: number): Promise<number> {
	return post<number>('VipUnlock/getVipUnlock', { data: { sucai_id: sucaiId }, needAuth: true })
}
