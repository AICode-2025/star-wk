/** 业务模型：字段以 xcwk-server 控制器 mapSucai/mapCat/mapTopic 的实际输出为准 */

export interface UserBrief {
	user_id: number
	nickname: string
	headimg?: string
	user_sign?: string
	is_author?: number
}

export interface UserInfo extends UserBrief {
	user_background?: string
	integral?: number
	money?: number
	is_spread?: number
	vip_id?: number
	vip_name?: string
	pid?: number
	mobile?: string
	createtime?: number
	/** 会员到期（部分接口返回） */
	vip_end_time?: string
	/** 已用/总额的会员额度，我的页进度卡用 */
	free_times?: number
	used_times?: number
}

/** 素材图：后端 imageArr() 统一成 [{url,name}]（Common.php:213-228） */
export interface SucaiImage {
	url: string
	name?: string
}

/** 素材主模型：对应 cd_sucai 全量列 + mapSucai/attachSucaiExtra 补充字段
 *  schema：xcwk-server/database/schema.sql:171-219
 *  映射：xcwk-server/app/api/controller/Common.php:153-269
 */
export interface SucaiItem {
	sucai_id: number
	user_id: number
	tenant_id?: number
	sucai_cat_id?: number
	/** 1图文 2视频 3音频 4文档 5网盘 */
	sucai_type_id?: number
	title: string
	sucai_content?: string
	/** 列表接口返回 JSON 字符串，详情接口返回数组（Common.php:166） */
	sucai_images?: string | SucaiImage[]
	sucai_video?: string
	sucai_audio?: string
	sucai_doc?: string
	sucai_pan?: string
	sucai_pan_code?: string
	free_content?: string
	pay_content?: string
	trial_doc?: string
	trial_doc_page?: number
	audio_free_second?: number
	video_free_second?: number
	audio_download?: number
	video_download?: number
	sucai_price?: string | number
	sucai_virtual_price?: string | number
	sucai_score?: string | number
	bonus_score?: number
	is_open_video?: number
	is_open_invite?: number
	invite_num?: number
	is_vip_unlock_open?: number
	vip_id?: string
	view_count?: number
	download_count?: number
	share_count?: number
	is_top?: number
	is_suggest?: number
	sucai_status?: number
	sucai_keyword?: string
	social_group_id?: number
	create_time?: number
	update_time?: number
	/** mapSucai 补的封面（首图 url） */
	sucai_cover?: string
	/** attachSucaiExtra 补的作者对象 */
	user?: UserBrief
	author?: UserBrief
	sucai_cat_name?: string
	sucai_type_name?: string
	/** 详情接口补的解锁/关注态 */
	is_fav?: number
	is_unlock?: number
	is_subscribe?: number
	is_vip_sucai?: number
	/** 详情接口补的其余作者素材 */
	user_sucai_list?: SucaiItem[]
	/** 文档标题（详情页文档条渲染用，参考源 sucai_doc_title） */
	sucai_doc_title?: string
	/** 是否从 excel 转出的文档预览（1 时缩略图为 1-1.jpg，参考源 simple-list.js） */
	is_from_excel?: number
	/** 是否单封面（1 时详情页单图按 heightFix 渲染） */
	is_single_cover?: number
	/** 社群信息（参考源 socialgroup：group_name/keyword/qrcode） */
	socialgroup?: SocialGroup | null
	/** 参考源用 createtime 写入时间，后端为 create_time 的别名 */
	createtime?: number
	/** 会员折扣价（参考源按 pay_rate 现算 vip_price） */
	vip_price?: string | number
	/** 列表卡片跳转目标（专题关联内容混排资源/资讯时由页面适配层给出；缺省仍走素材详情） */
	detail_url?: string
}

/** 社群：字段以 SocialGroup.php:58-69 的 mapGroup 为准；
 *  social_group_name / group_name / group_keyword / cover 是参考源旧别名，保留兼容素材行内嵌结构。 */
export interface SocialGroup {
	social_group_id?: number
	name?: string
	qrcode?: string
	keyword?: string
	desc?: string
	url?: string
	status?: number
	social_group_name?: string
	group_name?: string
	group_keyword?: string
	cover?: string
}

/** 素材类型：字段以 SucaiType.php:54-61 的 mapType 为准 */
export interface SucaiTypeItem {
	sucai_type_id: number
	sucai_type_name?: string
	sort?: number
	name?: string
}

/** 入驻申请行（SpreadApply / AuthorApply 共用，后端直接返回行本身或 null） */
export interface ApplyRow {
	status?: number
	realname?: string
	mobilephone?: string
	wechat?: string
	is_spread?: number
	is_author?: number
}

/** 会员套餐：mapVip 输出（Common.php:120-131）——真实字段是 name/level/days/price/vip_intro/vip_icon */
export interface VipItem {
	vip_id: number
	vip_name?: string
	vip_level?: number
	validity_day?: number
	vip_days?: number
	vip_price?: string | number
	vip_intro?: string
	vip_icon?: string
	price?: string | number
	name?: string
	level?: number
	days?: number
	/** 会员权益里的每天免费查看条数，取 vip 表字段（部分库为 free_times） */
	free_times?: number
	vip_free_times?: number
	/** 积分升级门槛（cd_vip.upgrade_condi，schema.sql:68） */
	upgrade_condi?: number
	/** 直推分润比例（decimal 5,4；页面展示用 *100 取整） */
	first_distr_rate?: string | number
	/** 二级分润比例 */
	second_distr_rate?: string | number
	/** 付费折扣（0.8=8折；页面展示用 *10 保留 1 位） */
	pay_rate?: string | number
	bonus_score?: number
	sort?: number
	status?: number
}

/** Vip/getNextVip 返回（Vip.php:65-70） */
export interface NextVipResult {
	code?: number
	nextVip?: VipItem | null
	currentVip?: VipItem | null
	vip?: VipItem | null
}

/** 专题：mapTopic 输出（Common.php:271） */
export interface TopicItem {
	sucai_topic_id: number
	title?: string
	cover?: string
	desc?: string
	sucai_topic_title?: string
	sucai_topic_cover?: string
	sucai_topic_desc?: string
	sucai_topic_price?: string | number
	sucai_topic_score?: string | number
	sucai_topic_status?: number
	sucai_num?: number
	create_time?: number
}

export interface LoginResult {
	user?: UserInfo
	token?: string
}

/** 支付场景（平台适配层 §五） */
export type PayScene = 'jsapi' | 'h5' | 'app'
export type PayChannel = 'wxpay'

/** 支付参数：字段与后端 wechatPay* 返回一致（顶层摊平，见接口契约清单 :77）
 *  - 小程序 / 微信内 H5：timeStamp / nonceStr / package / signType / paySign
 *  - App：appid / partnerid / prepayid / package=Sign=WXPay / noncestr / timestamp / sign
 *  - H5 浏览器（MWEB）：mweb_url
 */
export interface PayParams {
	orderNo: string
	scene?: PayScene
	channel?: PayChannel
	timeStamp?: string
	nonceStr?: string
	package?: string
	signType?: string
	paySign?: string
	appid?: string
	partnerid?: string
	prepayid?: string
	noncestr?: string
	timestamp?: string
	sign?: string
	/** App 端可直接使用的 JSON 串（后端已拼好时优先用） */
	orderInfo?: string
	/** H5 MWEB 支付跳转地址 */
	mwebUrl?: string
	/** 开发期模拟支付（pay_mock=true 时后端置位） */
	mock?: boolean
	/** 模拟支付对应的订单类型：sucai | vip（后端 mockPay / mockPayVip 各管一类） */
	mockKind?: string
}

/** 下单接口原始返回（字段摊平；不同接口各自带 order_no / vip_order_no / is_unlock） */
export interface PayOrderData {
	order_no?: string
	/** 新 /orders 创建响应携带的订单 ID；旧支付接口可能缺省 */
	order_id?: number
	vip_order_no?: string
	price?: string | number
	timeStamp?: string
	timestamp?: string
	nonceStr?: string
	noncestr?: string
	package?: string
	signType?: string
	paySign?: string
	sign?: string
	appid?: string
	partnerid?: string
	prepayid?: string
	orderInfo?: string
	mweb_url?: string
	mock?: boolean
	is_unlock?: number
	is_paid?: number
}

export interface PayResult {
	success: boolean
	orderNo: string
	msg?: string
}

/** 打卡/积分记录（ScoreRecord/findList，返回 cd_score_record 原始行；type 见 schema.sql:301） */
export interface ScoreRecordItem {
	score_record_id: number
	user_id?: number
	score?: number
	/** 1签到 2支付 3推荐 4开会员 5积分解锁 6升级 7创作者发布 */
	type?: number
	remark?: string
	sucai_id?: number
	order_no?: string
	invite_user_id?: number
	create_time?: number
}

/** 提现记录（WithdrawApply/findList） */
export interface WithdrawItem {
	withdraw_apply_id: number
	money?: string | number
	status?: number
	create_time?: number
}
