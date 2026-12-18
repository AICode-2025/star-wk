/** 用户域接口：路径以 route.php 实际存在项为准（qrcodeLogin/getUserInfo(登录态)/refreshUserInfo） */
import { post } from '../common/request'
import type { UserInfo } from '../types/models'

interface QrcodeLoginParams {
	code: string
	nickname?: string
	headimg?: string
	sex?: number
	district?: string
	pid?: number
}

interface UserPayload {
	userinfo?: UserInfo
	data?: UserInfo
	token?: string
	is_vip?: boolean
}

function normalizeUser(res: UserPayload): { info: UserInfo | null; token: string } {
	const info = res.userinfo || res.data || null
	return { info, token: res.token || '' }
}

/** 微信小程序 code 登录（公开接口，route.php:10） */
export function qrcodeLogin(params: QrcodeLoginParams): Promise<{ info: UserInfo | null; token: string }> {
	return post<UserPayload>('User/qrcodeLogin', { data: params as unknown as Record<string, unknown> }).then(normalizeUser)
}

/** 短信登录（route.php:12 / User.php:198）：参数用 mobile/code/pid，不用 phone */
export function smsLogin(params: { mobile: string; code: string; pid?: number }): Promise<{ info: UserInfo | null; token: string }> {
	return post<UserPayload>('User/smsLogin', { data: params as unknown as Record<string, unknown> }).then(normalizeUser)
}

/** 刷新用户信息（需登录，route.php:41） */
export function refreshUserInfo(): Promise<{ info: UserInfo | null; token: string }> {
	return post<UserPayload>('User/refreshUserInfo', { needAuth: true }).then(normalizeUser)
}

/** 取当前用户 / 静默登录（公开，route.php:11 → User.php:164-195）
 *  传 code：走 code 登录并返回新 token；不传 code：用可选 token 取当前用户，
 *  无有效 token 时后端抛「登录已过期」（411），调用方需自行兜底。 */
export function getUserInfo(params: { code?: string } = {}): Promise<{ info: UserInfo | null; token: string }> {
	return post<UserPayload>('User/getUserInfo', { data: params as unknown as Record<string, unknown>, toastError: false }).then(normalizeUser)
}

/** 微信手机号快捷绑定（需登录，User.php:502-543）：code 来自 getPhoneNumber 回调，
 *  后端校验后回写 user.mobilephone 并返回三份同值字段。 */
export function getUserMobile(code: string): Promise<{ phoneNumber?: string; mobilephone?: string; purePhoneNumber?: string }> {
	return post<{ phoneNumber?: string; mobilephone?: string; purePhoneNumber?: string }>('User/getUserMobile', {
		data: { code },
		needAuth: true
	})
}

/** 用户名是否已存在（需登录，User.php:548-564）：data.status=200 表示可用，is_exist=1 表示已存在 */
export function isUsernameExist(username: string): Promise<{ status?: number; msg?: string; is_exist?: number }> {
	return post<{ status?: number; msg?: string; is_exist?: number }>('User/isUsernameExist', {
		data: { username },
		needAuth: true
	})
}

/** 开发期模拟登录（公开，User.php:465-497）：需后端 `my.pay_mock=true`，否则抛「模拟登录未开启」 */
export function mockLogin(userId?: number): Promise<{ info: UserInfo | null; token: string }> {
	return post<UserPayload>('User/mockLogin', { data: { user_id: userId || 0 }, toastError: false }).then(normalizeUser)
}

/** 查他人主页信息（公开，route.php:10 → User.php:443 `find()`）：参数 user_id。
 *  后端只返回 user_id/nickname/headimg/user_sign/user_background/is_author/is_spread/vip_id/expiretime/create_time，
 *  且额外附一份 `userinfo` 自引用。参考源 pages/resource/userpage 就是用这个接口拿 friend。 */
export function findUser(userId: number): Promise<UserInfo> {
	return post<UserInfo>('User/find', { data: { user_id: userId }, toastError: false })
}

/** 积分升级会员（需登录，route.php:43 → User.php:516）：参数名 vip_id */
export function upgradeUser(vipId: number): Promise<unknown> {
	return post<unknown>('User/upgradeUser', { data: { vip_id: vipId }, needAuth: true })
}

/** 发送短信验证码（公开，route.php:12 → User.php:197）：参数 mobile。
 *  注意 User.php:235 sendSmsByService 在通道未配置时抛「短信服务未配置」。 */
export function sendSmsCode(mobile: string): Promise<{ expire_in?: number }> {
	return post<{ expire_in?: number }>('User/sendSmsCode', { data: { mobile } })
}

/** 扫码绑定：把当前微信 openid 绑到账号密码登录的 web 账号（公开，route.php:10 → User.php:62）。
 *  参考源 pages/common/bind 用 scene=username&password 调本接口，成功后写 token + userinfo。 */
export function qrcodeBind(params: { username: string; password: string; code?: string; nickname?: string; headimg?: string; sex?: number; district?: string; pid?: number }): Promise<{ info: UserInfo | null; token: string }> {
	return post<UserPayload>('User/qrcodeBind', { data: params as unknown as Record<string, unknown> }).then(normalizeUser)
}

/** 扫码绑定状态上报（公开，route.php:11 → User.php:138） */
export function updateQrcodeBindStatus(params: { username: string; status: number }): Promise<unknown> {
	return post<unknown>('User/updateQrcodeBindStatus', { data: params as unknown as Record<string, unknown> })
}

/** 扫码登录状态上报（公开，route.php:11 → User.php:123） */
export function updateQrcodeLoginStatus(params: { token: string; status: number }): Promise<unknown> {
	return post<unknown>('User/updateQrcodeLoginStatus', { data: params as unknown as Record<string, unknown> })
}

/** 保存个人资料（需登录，route.php:42 → User.php:215）：nickname / headimg / user_sign / user_background / sex */
export function saveProfile(params: Partial<Pick<UserInfo, 'nickname' | 'headimg' | 'user_sign' | 'user_background'>> & { sex?: number }): Promise<unknown> {
	return post<unknown>('User/saveProfile', { data: params as unknown as Record<string, unknown>, needAuth: true })
}

/** 推广用户（User.php:637 findSpreadUserList）：user_type 1=直推 2=下级 */
export interface SpreadUserItem {
	user_id: number
	nickname?: string
	headimg?: string
	create_time?: number
}

/** 推广用户列表（需登录，route.php:47） */
export function findSpreadUserList(params: { page?: number; limit?: number; user_type?: number } = {}): Promise<{ data?: SpreadUserItem[]; total?: number }> {
	return post<{ data?: SpreadUserItem[]; total?: number }>('User/findSpreadUserList', {
		data: params as unknown as Record<string, unknown>,
		needAuth: true
	})
}
