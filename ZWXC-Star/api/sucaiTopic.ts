/** 专题域（SucaiTopic 控制器）：route.php:18 公开 */
import { post } from '../common/request'
import type { SucaiItem, TopicItem } from '../types/models'

export function findTopicList(params: { page?: number; limit?: number; sucai_topic_status?: number } = {}): Promise<{ data?: TopicItem[]; total?: number }> {
	return post<{ data?: TopicItem[]; total?: number }>('SucaiTopic/findList', { data: params as unknown as Record<string, unknown> })
}

export function findTopic(sucaiTopicId: number): Promise<TopicItem & { is_paid?: number; sucai_count?: number }> {
	return post<TopicItem & { is_paid?: number; sucai_count?: number }>('SucaiTopic/find', { data: { sucai_topic_id: sucaiTopicId } })
}

export function findTopicSucaiList(params: { sucai_topic_id: number; page?: number; limit?: number }): Promise<{ data?: SucaiItem[]; total?: number }> {
	return post<{ data?: SucaiItem[]; total?: number }>('SucaiTopic/findTopicSucaiList', {
		data: params as unknown as Record<string, unknown>
	})
}
