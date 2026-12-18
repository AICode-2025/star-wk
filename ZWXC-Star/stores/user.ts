/** 全局登录态：token、用户信息、会员摘要、purchase 指引。持久化手写（计划 §三.5） */
import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { getToken, setToken, clearToken, getUserinfo, setUserinfo, clearUserinfo } from '../common/storage'
import { getMe as apiGetMe } from '../api/auth'
import { logout as authLogout } from '../platform/auth'
import { onLoginSuccess } from '../common/attribution'
import type { UserInfo } from '../types/models'
import type { MeData, MembershipSummary, PurchaseGuidance, UserProfile, WechatLoginData } from '../types/auth'

function toLegacyUser(
	profile: UserProfile,
	membership: MembershipSummary | null,
	prev: UserInfo | null
): UserInfo {
	const base: UserInfo = prev ? { ...prev } : {
		user_id: profile.user_id,
		nickname: profile.nickname,
		headimg: profile.avatar
	}
	base.user_id = profile.user_id
	base.nickname = profile.nickname
	base.headimg = profile.avatar
	const extend = base as unknown as Record<string, unknown>
	const isMember: boolean = membership !== null && membership.is_member
	extend['is_vip'] = isMember ? 1 : 0
	if (isMember && membership !== null) {
		if (membership.plan_name !== null && membership.plan_name !== undefined) {
			extend['vip_name'] = membership.plan_name
		}
		if (membership.expire_at !== null && membership.expire_at !== undefined) {
			extend['vip_end_time'] = membership.expire_at
		}
	}
	return base
}

export const useUserStore = defineStore('user', () => {
	const token = ref<string>('')
	const userinfo = ref<UserInfo | null>(null)
	const profile = ref<UserProfile | null>(null)
	const membership = ref<MembershipSummary | null>(null)
	const purchase = ref<PurchaseGuidance | null>(null)

	function hydrate(): void {
		token.value = getToken()
		userinfo.value = getUserinfo<UserInfo>()
	}

	function setLogin(t: string, info: UserInfo | null): void {
		token.value = t
		setToken(t)
		if (info) {
			userinfo.value = info
			setUserinfo(info)
		}
		if (t !== '') onLoginSuccess()
	}

	/** 微信登录成功：保存 token、用户资料与 purchase */
	function setSession(data: WechatLoginData): void {
		token.value = data.token
		setToken(data.token)
		profile.value = data.user
		membership.value = null
		purchase.value = data.purchase
		const legacy = toLegacyUser(data.user, null, userinfo.value)
		userinfo.value = legacy
		setUserinfo(legacy)
		// 登录成功后静默绑定匿名 visit_id（失败不阻塞登录）
		onLoginSuccess()
	}

	/** GET /auth/me 结果落库（资料/会员摘要/purchase） */
	function applyMe(me: MeData): void {
		profile.value = me.user
		membership.value = me.membership
		purchase.value = me.purchase
		const legacy = toLegacyUser(me.user, me.membership, userinfo.value)
		userinfo.value = legacy
		setUserinfo(legacy)
	}

	function setPurchase(guidance: PurchaseGuidance): void {
		purchase.value = guidance
	}

	function updateUser(info: UserInfo): void {
		userinfo.value = info
		setUserinfo(info)
	}

	/** 刷新当前用户/会员摘要/purchase；401 由请求层清 token 并跳登录 */
	async function refreshMe(options: { toastError?: boolean } = {}): Promise<MeData | null> {
		if (token.value === '' && getToken() === '') return null
		try {
			const me = await apiGetMe({ toastError: options.toastError === true })
			applyMe(me)
			return me
		} catch (e) {
			if (getToken() === '') {
				token.value = ''
				userinfo.value = null
				profile.value = null
				membership.value = null
				purchase.value = null
			}
			return null
		}
	}

	/** 退出登录：先通知服务端，再清理本地态 */
	async function logout(): Promise<void> {
		const current = token.value !== '' ? token.value : getToken()
		if (current !== '') {
			try {
				await authLogout()
			} catch (e) {
				// 无状态 JWT：服务端失败不影响本地清理
			}
		}
		token.value = ''
		userinfo.value = null
		profile.value = null
		membership.value = null
		purchase.value = null
		clearToken()
		clearUserinfo()
	}

	const isLogin = computed(() => token.value !== '')
	const isMember = computed(() => membership.value !== null && membership.value.is_member)
	const isVip = computed(() => {
		if (membership.value !== null) return membership.value.is_member
		return !!userinfo.value && Number((userinfo.value as unknown as Record<string, unknown>)['is_vip']) === 1
	})

	return {
		token,
		userinfo,
		profile,
		membership,
		purchase,
		isLogin,
		isMember,
		isVip,
		hydrate,
		setLogin,
		setSession,
		applyMe,
		setPurchase,
		refreshMe,
		updateUser,
		logout
	}
})
