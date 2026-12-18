/** 文件上传域（Upload 控制器）：route.php:81 需登录
 *  multipart 不能走 common/request.ts 的 post（JSON），统一复用其上传通道 request.ts:85。 */
import { upload as requestUpload } from '../common/request'

/** 上传单个文件（图片 / 视频 / 音频 / 文档），返回后端文件 url 字符串。
 *  formData 可传 upload_config_id（Base.php:30 上传配置 id），默认空对象。 */
export function upload(filePath: string, formData: Record<string, string> = {}): Promise<string> {
	return requestUpload(filePath, formData)
}
