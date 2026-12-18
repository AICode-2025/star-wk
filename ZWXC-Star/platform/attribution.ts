/** 归因采集平台层：生成/持久化 visit_id，按端读取落地参数并构造上报载荷。
 *  端差异（URL/referrer、小程序 scene、App 启动参数）全部收口在此，页面不写 #ifdef。
 *  只采集归因字段，不采集手机号、昵称、openid、UA、页面路径等个人信息。
 */
import { attributionChannel } from './env'
import type { AttributionVisitReportRequest } from '../types/attribution'

const K_VISIT_ID = 'attribution_visit_id'
const K_CARRIED_VISIT_ID = 'attribution_carried_visit_id'

const VISIT_ID_RE = /^[A-Za-z0-9_-]{16,32}$/
const SCENE_RE = /^[A-Za-z0-9_-]{1,64}$/
const HOST_RE = /^[A-Za-z0-9.-]{1,128}$/

export function isValidVisitId(value: string): boolean {
	return VISIT_ID_RE.test(value)
}

function randomHex32(): string {
	let out = ''
	while (out.length < 32) {
		out += Math.floor(Math.random() * 0x100000000).toString(16).padStart(8, '0')
	}
	return out.slice(0, 32)
}

/** 首次进入生成 32 位小写十六进制 visit_id（兼容小程序 scene 32 字符上限）并持久化 */
export function ensureVisitId(): string {
	let stored = ''
	try {
		stored = String(uni.getStorageSync(K_VISIT_ID) || '')
	} catch (e) {
		stored = ''
	}
	if (isValidVisitId(stored)) return stored
	const created = randomHex32()
	try {
		uni.setStorageSync(K_VISIT_ID, created)
	} catch (e) {
		// 存储不可用时仍返回本次有效 visit_id，不上抛
	}
	return created
}

/** 读取已持久化的 visit_id（不生成、不伪造；不存在或非法返回空串） */
export function getStoredVisitId(): string {
	let stored = ''
	try {
		stored = String(uni.getStorageSync(K_VISIT_ID) || '')
	} catch (e) {
		stored = ''
	}
	return isValidVisitId(stored) ? stored : ''
}

/** 读取跨端传入并留存的来源 visit_id（不存在或非法返回空串） */
export function getStoredCarriedVisitId(): string {
	let stored = ''
	try {
		stored = String(uni.getStorageSync(K_CARRIED_VISIT_ID) || '')
	} catch (e) {
		stored = ''
	}
	return isValidVisitId(stored) ? stored : ''
}

function rememberCarriedVisitId(value: string): void {
	if (!isValidVisitId(value)) return
	try {
		uni.setStorageSync(K_CARRIED_VISIT_ID, value)
	} catch (e) {
		// 静默
	}
}

interface EntryQuery {
	utm_source: string
	utm_medium: string
	utm_campaign: string
	scene: string
	carried_visit_id: string
	referrer_host: string
}

function emptyQuery(): EntryQuery {
	return {
		utm_source: '',
		utm_medium: '',
		utm_campaign: '',
		scene: '',
		carried_visit_id: '',
		referrer_host: ''
	}
}

function safeDecode(value: string): string {
	try {
		return decodeURIComponent(value.replace(/\+/g, ' '))
	} catch (e) {
		return value
	}
}

function parseQueryString(qs: string, out: Record<string, string>): void {
	const clean = qs.charAt(0) === '?' ? qs.substring(1) : qs
	if (clean === '') return
	const parts = clean.split('&')
	for (let i = 0; i < parts.length; i++) {
		const pair = parts[i]
		if (pair === '') continue
		const idx = pair.indexOf('=')
		const rawKey = idx >= 0 ? pair.substring(0, idx) : pair
		const rawVal = idx >= 0 ? pair.substring(idx + 1) : ''
		const key = safeDecode(rawKey).toLowerCase()
		if (out[key] === undefined || out[key] === '') out[key] = safeDecode(rawVal)
	}
}

function toQueryMap(input: unknown): Record<string, string> {
	const out: Record<string, string> = {}
	if (input === null || input === undefined) return out
	if (typeof input === 'string') {
		parseQueryString(input, out)
		return out
	}
	if (typeof input === 'object') {
		const obj = input as Record<string, unknown>
		for (const key in obj) {
			const value = obj[key]
			if (value === null || value === undefined) continue
			out[key.toLowerCase()] = String(value)
		}
	}
	return out
}

function clip(value: string, maxLength: number): string {
	const trimmed = value.trim()
	return trimmed.length > maxLength ? trimmed.substring(0, maxLength) : trimmed
}

function normalizeHost(value: string): string {
	const trimmed = value.trim().toLowerCase().replace(/\.$/, '')
	if (trimmed === '' || trimmed.length > 128) return ''
	return HOST_RE.test(trimmed) ? trimmed : ''
}

function hostFromReferrer(referrer: string): string {
	const trimmed = referrer.trim()
	if (trimmed === '') return ''
	const match = trimmed.match(/^[a-zA-Z][a-zA-Z0-9+.-]*:\/\/([^/?#]+)/)
	if (!match || match[1] === undefined) return ''
	const authority = match[1]
	const hostPort = authority.split('@').pop() || ''
	return normalizeHost(hostPort.split(':')[0])
}

function applyQuery(map: Record<string, string>, ctx: EntryQuery): void {
	const utmSource = clip(map['utm_source'] || '', 64)
	const utmMedium = clip(map['utm_medium'] || '', 64)
	const utmCampaign = clip(map['utm_campaign'] || '', 128)
	if (utmSource !== '') ctx.utm_source = utmSource
	if (utmMedium !== '') ctx.utm_medium = utmMedium
	if (utmCampaign !== '') ctx.utm_campaign = utmCampaign

	const visitId = (map['visit_id'] || '').trim()
	if (isValidVisitId(visitId)) ctx.carried_visit_id = visitId
}

function parseMpScene(rawScene: string, ctx: EntryQuery): void {
	if (rawScene === '') return
	const decoded = safeDecode(rawScene).trim()
	if (decoded === '') return
	// scene 为纯 visit_id 格式时解析为 carried_visit_id，否则作为 scene 来源 token
	if (isValidVisitId(decoded)) {
		ctx.carried_visit_id = decoded
		return
	}
	if (SCENE_RE.test(decoded)) ctx.scene = decoded
}

function readLaunchOptions(): unknown {
	try {
		const u = uni as unknown as Record<string, unknown>
		const fn = u['getLaunchOptionsSync']
		if (typeof fn === 'function') {
			return (fn as () => unknown)()
		}
	} catch (e) {
		return null
	}
	return null
}

function applyLaunchOptions(options: unknown, ctx: EntryQuery): void {
	if (options === null || options === undefined || typeof options !== 'object') return
	const opts = options as Record<string, unknown>
	const query = toQueryMap(opts['query'])
	applyQuery(query, ctx)
	// 小程序 options.scene 为数字启动场景码，来源 scene token 只取 query.scene（二维码 scene）
	if (query['scene'] !== undefined && query['scene'] !== '') {
		parseMpScene(query['scene'], ctx)
	}
}

function collectEntryQuery(launchOptions?: unknown): EntryQuery {
	const ctx = emptyQuery()
	// #ifdef H5
	try {
		const win = window as unknown as { location: { search: string; hash: string } }
		const search = win.location.search || ''
		const map: Record<string, string> = {}
		parseQueryString(search, map)
		const hash = win.location.hash || ''
		const hashQueryIdx = hash.indexOf('?')
		if (hashQueryIdx >= 0) parseQueryString(hash.substring(hashQueryIdx), map)
		applyQuery(map, ctx)
		const doc = (window as unknown as { document: { referrer: string } }).document
		if (doc && typeof doc.referrer === 'string') {
			ctx.referrer_host = hostFromReferrer(doc.referrer)
		}
	} catch (e) {
		// 静默，回退 direct
	}
	// #endif
	// #ifdef MP-WEIXIN
	const mpOptions = launchOptions !== undefined && launchOptions !== null ? launchOptions : readLaunchOptions()
	applyLaunchOptions(mpOptions, ctx)
	// #endif
	// #ifdef APP-IOS || APP-ANDROID || APP-HARMONY
	const appOptions = launchOptions !== undefined && launchOptions !== null ? launchOptions : readLaunchOptions()
	applyLaunchOptions(appOptions, ctx)
	// #endif
	return ctx
}

/** 构造 POST /attribution/visits 请求体：首次进入生成并持久化 visit_id，跨页面/跨启动复用 */
export function buildVisitReport(launchOptions?: unknown): AttributionVisitReportRequest {
	const visitId = ensureVisitId()
	const ctx = collectEntryQuery(launchOptions)
	if (ctx.carried_visit_id !== '' && ctx.carried_visit_id !== visitId) {
		rememberCarriedVisitId(ctx.carried_visit_id)
	}
	const payload: AttributionVisitReportRequest = {
		visit_id: visitId,
		channel: attributionChannel()
	}
	if (ctx.utm_source !== '') payload.utm_source = ctx.utm_source
	if (ctx.utm_medium !== '') payload.utm_medium = ctx.utm_medium
	if (ctx.utm_campaign !== '') payload.utm_campaign = ctx.utm_campaign
	if (ctx.referrer_host !== '') payload.referrer_host = ctx.referrer_host
	if (ctx.scene !== '') payload.scene = ctx.scene
	const carried = ctx.carried_visit_id !== '' ? ctx.carried_visit_id : getStoredCarriedVisitId()
	if (carried !== '' && carried !== visitId) payload.carried_visit_id = carried
	return payload
}
