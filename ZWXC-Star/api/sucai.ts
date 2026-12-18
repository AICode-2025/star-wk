/** 素材域接口：路径与参数以 xcwk-server/app/api/route/route.php 与 Sucai.php 实际取参为准
 *  列表参数名对照 Sucai.php:36-68（sucai_cat_id / sucai_type_id / keyword / order / page / limit）
 */
import { post } from '../common/request'
import type { SucaiItem } from '../types/models'

export interface SucaiListParams {
	page?: number
	limit?: number
	/** 分类 id，逗号前是自身，后端会带上直接子分类（Sucai.php:354-357） */
	sucai_cat_id?: number
	/** 1图文 2视频 3音频 4文档 5网盘 */
	sucai_type_id?: number
	keyword?: string
	/** 参考源资源页/作者内容页传的是 sucai_content（Sucai.php:44 与 :190 两个名字都认） */
	sucai_content?: string
	/** 白名单字段 + asc/desc，如 "create_time desc"（Sucai.php:369-384，另认 createtime 别名） */
	order?: string
	user_id?: number
}

export interface SucaiListResult {
	data?: SucaiItem[]
	list?: SucaiItem[]
	total?: number
	page?: number
	limit?: number
}

/** 列表：后端 maskSucaiSecretList（Common.php:201-223）按 optionalUid 判定，
 *  不带 token 时已解锁素材的 sucai_video/doc/audio 也会被置空，故带可选鉴权。 */
export function findList(params: SucaiListParams = {}): Promise<SucaiListResult> {
	return post<SucaiListResult>('Sucai/findList', { data: params as unknown as Record<string, unknown>, needAuth: true })
}

/** 详情：额外返回 is_access/access_type/access_tips/unlock_list/is_fav（Sucai.php:118-124）
 *  注意必须带 needAuth：后端 `Sucai.php:85` 用 optionalUid() 从 Authorization 解析当前用户，
 *  不带 token 时 access 恒为 deny，已登录用户也会看到「未解锁」。 */
export interface SucaiDetail extends SucaiItem {
	is_access?: number
	access_type?: string
	access_tips?: string
	unlock_list?: UnlockMethod[]
	sucai?: SucaiItem
}

/** AccessService::methods 的单项结构（解锁方式面板用） */
export interface UnlockMethod {
	/** pay / vip / vip_times / score / video / invite */
	type: string
	title?: string
	desc?: string
	available?: number
	price?: string | number
	score?: string | number
	/** 会员额度：已用/总额 */
	used?: number
	total?: number
	invite_num?: number
}

export function find(sucaiId: number): Promise<SucaiDetail> {
	// needAuth:true 只是「有 token 就带上」，未登录时 request.ts 不会加 Authorization，
	// 与后端 optionalUid() 的「可选鉴权」语义一致。
	return post<SucaiDetail>('Sucai/find', { data: { sucai_id: sucaiId }, needAuth: true })
}

/** 首页精选推荐：type=1 取 is_suggest 位，无数据后端自动退化为最新（Sucai.php:146-168）
 *  后端 `ok($list)` 直接把数组当 data（Sucai.php:175），不套 {data,total}。 */
export function getIndexSuggestSucaiList(params: { limit?: number; type?: number } = {}): Promise<SucaiItem[]> {
	return post<SucaiItem[]>('Sucai/getIndexSuggestSucaiList', { data: params as unknown as Record<string, unknown> })
}

/** 字段计数自增（公开）：field 只允许 view_count/download_count/share_count */
export function fieldCountInc(params: { sucai_id: number; field: string }): Promise<unknown> {
	return post<unknown>('Sucai/fieldCountInc', { data: params as unknown as Record<string, unknown>, toastError: false })
}

/** 我解锁的素材（需登录）：按付费单/积分单/会员额度/激励任务/专题单聚合，支持分类/排序/关键字 */
export function getMySucaiList(params: SucaiListParams & { sucai_status?: number } = {}): Promise<SucaiListResult> {
	return post<SucaiListResult>('Sucai/getMySucaiList', { data: params as unknown as Record<string, unknown>, needAuth: true })
}

/** 作者公开作品（需登录）：与 getMySucaiList 参数同构，差别只在 user_id 是作者而非解锁者 */
export function getAuthorSucaiList(params: SucaiListParams & { user_id: number }): Promise<SucaiListResult> {
	return post<SucaiListResult>('Sucai/getAuthorSucaiList', { data: params as unknown as Record<string, unknown>, needAuth: true })
}

/** 我的作品数（需登录）：后端 `ok($count)` 返回标量，且只统计登录用户，忽略前端 user_id（Sucai.php:385-392） */
export function getAuthorSucaiCount(): Promise<number> {
	return post<number>('Sucai/getAuthorSucaiCount', { needAuth: true })
}

/** 我关注的人发布的素材（需登录） */
export function getSubscribeSucaiList(params: { page?: number; limit?: number } = {}): Promise<SucaiListResult> {
	return post<SucaiListResult>('Sucai/getSubscribeSucaiList', { data: params as unknown as Record<string, unknown>, needAuth: true })
}

/** 发布素材（需登录，Sucai.php:254）：字段以 publishSucai 的 param() 实参为准 */
export interface PublishSucaiParams {
	title: string
	sucai_type_id?: number
	sucai_cat_id?: number
	sucai_images?: string[] | Array<{ url: string; name?: string }>
	sucai_content?: string
	sucai_price?: number
	sucai_score?: number
	sucai_keyword?: string
	sucai_video?: string
	sucai_audio?: string
	sucai_doc?: string
	sucai_pan?: string
	sucai_pan_code?: string
	free_content?: string
	pay_content?: string
}

export function publishSucai(params: PublishSucaiParams): Promise<unknown> {
	return post<unknown>('Sucai/publishSucai', { data: params as unknown as Record<string, unknown>, needAuth: true })
}
