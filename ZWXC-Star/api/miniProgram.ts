/** 小程序配置域（MiniProgram 控制器）：route.php:32 公开 */
import { post } from '../common/request'

/** MiniProgram/getMiniprogramConfig（MiniProgram.php:21）：data 为 [{name,data}]，config 为键值表 */
export interface MiniProgramConfigResult {
	data?: Array<{ name: string; data: string }>
	config?: Record<string, string>
}

export function getMiniprogramConfig(): Promise<MiniProgramConfigResult> {
	return post<MiniProgramConfigResult>('MiniProgram/getMiniprogramConfig')
}

/** MiniProgram/getMiniQrcode（MiniProgram.php:44）：未配置小程序时返回空串 + msg
 * 参考源 starwk/xcwk-server/wxapp/pages/my/index.js:241-246 用它取 poster_qrcode。 */
export function getMiniQrcode(params: { scene?: string; page?: string } = {}): Promise<string> {
	return post<string>('MiniProgram/getMiniQrcode', { data: params as unknown as Record<string, unknown>, toastError: false })
}

/** 素材详情小程序码（MiniProgram.php:53-60）：只需 sucai_id，后端固定 scene=sucai_id=X、
 *  page=templete/detail/detail-simple，返回 data:image/png;base64 字符串，未配置时为空串。 */
export function getDetailMiniQrcode(sucaiId: number): Promise<string> {
	return post<string>('MiniProgram/getDetailMiniQrcode', { data: { sucai_id: sucaiId }, toastError: false })
}
