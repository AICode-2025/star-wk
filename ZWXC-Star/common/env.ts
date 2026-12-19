/** 环境配置：dev/prod 由编译期常量切换
 *  发布前必须确认为 'prod'；本地联调改 'dev'
 *
 *  【分发配置源】换域名 / 换应用编码只改下方 DIST 一处，其余字段全部由它派生；
 *  其它文件不得再写死站点自有域名。
 */
/** 当前状态：发布态 'prod'（基址 https://wk.zwxc.cc/api）。
 *  本地联调可切回 'dev'（基址 http://127.0.0.1:8899/api，需后端 php think run -H 127.0.0.1 -p 8899）；
 *  改回后提交/发布前务必再切回 'prod'。 */
const ENV: 'dev' | 'prod' = 'prod'

export const APP_CODE = {
	kb: 'kb', // 知识付费
	psy: 'psy' // 心理测评
} as const

export type AppCode = keyof typeof APP_CODE

/** 分发配置源：域名 / API 前缀 / 应用编码的唯一入口 */
const DIST = {
	/** 生产站点主域（不含协议与路径） */
	host: 'wk.zwxc.cc',
	/** 生产站点协议 */
	scheme: 'https',
	/** API 路径前缀（后端多应用入口） */
	apiPrefix: '/api',
	/** dev 后端 origin（本地联调，仅 dev 使用） */
	devOrigin: 'http://127.0.0.1:8899',
	/** 应用编码，取值须为 APP_CODE 的键 */
	appCode: 'kb',
	/** 请求超时（毫秒），dev/prod 共用 */
	timeout: 15000
} as const

/** 站点根地址（不含尾斜杠），如 https://wk.zwxc.cc */
const SITE_ROOT: string = DIST.scheme + '://' + DIST.host
/** 生产 API 基址（不含尾斜杠），如 https://wk.zwxc.cc/api */
const SITE_API: string = SITE_ROOT + DIST.apiPrefix

interface EnvConf {
	/** API 基址，不含尾斜杠；调用拼接为 apiUrl + '/' + path */
	apiUrl: string
	/** 站点根地址，不含尾斜杠；相对资源补全用 */
	siteRoot: string
	appCode: AppCode
	timeout: number
	/** 短信登录是否开放：后端短信通道（juhe/jisu/ali 任一）配置并验证通过后置 true */
	smsEnabled: boolean
	/** H5 微信网页授权是否开放：需公众号网页授权域名可公网访问后置 true */
	h5OauthEnabled: boolean
}

const CONF: Record<'dev' | 'prod', EnvConf> = {
	dev: {
		apiUrl: DIST.devOrigin + DIST.apiPrefix,
		siteRoot: DIST.devOrigin,
		appCode: DIST.appCode,
		timeout: DIST.timeout,
		smsEnabled: false,
		// 本地无公网可访问的网页授权域名，默认关闭；内网穿透后手动置 true 联调
		h5OauthEnabled: false
	},
	prod: {
		apiUrl: SITE_API,
		siteRoot: SITE_ROOT,
		appCode: DIST.appCode,
		timeout: DIST.timeout,
		// 上线前必须确认后端短信通道已配置并实测收到验证码，否则保持 false
		smsEnabled: false,
		// 公众号网页授权登录（/static/oauth-callback.html 必须可公网访问）
		h5OauthEnabled: true
	}
}

export const env: EnvConf = CONF[ENV]
/* 用 string 中间变量绕过字面量收窄导致的 TS2367（`'prod' === 'dev'` 被判为无重叠比较）；
 * 运行时值不变，env.ts 仍指向 prod，保持生产态。 */
const _envMode: string = ENV
export const isDev = _envMode === 'dev'
