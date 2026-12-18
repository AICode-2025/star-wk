/** 微信订阅消息域（SubscribeMsg 控制器）：route.php:83 需登录
 *  真正的「发送」在后端 SubscribeMessageService，由业务触发点调用，前端只取模板 ID + 上报授权结果。 */
import { post } from '../common/request'

export type SubscribeMsgTpl = 'help' | 'subscribe' | 'score' | 'verify'

/** SubscribeMsg.php:34-59：ids 为模板 ID，fields 为模板字段键序，configured 为已配置的模板类型 */
export interface SubscribeMsgTemplateIds {
	ids?: Record<string, string>
	fields?: Record<string, string[]>
	configured?: string[]
}

export function getSubscribeMsgTemplateIds(): Promise<SubscribeMsgTemplateIds> {
	return post<SubscribeMsgTemplateIds>('SubscribeMsg/getTemplateIds', { needAuth: true })
}

/** 上报 wx.requestSubscribeMessage 的授权结果（SubscribeMsg.php:61-80）：后端只写日志不落库 */
export function reportSubscribeMsg(tpl: SubscribeMsgTpl, status: number): Promise<{ tpl?: string; status?: number }> {
	return post<{ tpl?: string; status?: number }>('SubscribeMsg/report', {
		data: { tpl, status },
		needAuth: true,
		toastError: false
	})
}
