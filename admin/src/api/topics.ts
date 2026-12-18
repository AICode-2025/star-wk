/**
 * 专题合集接口层
 * 契约：contracts/admin.yaml（/topics 系列 5 path / 7 op，待实现）
 * 权限：topic.view / topic.edit / topic.publish
 */
import { request, type PageResult } from './http'
import type {
  Topic,
  TopicCreateRequest,
  TopicItemsReplaceRequest,
  TopicListItem,
  TopicListQuery,
  TopicUpdateRequest,
} from '@/types'

/** GET /topics — 专题合集列表（默认 sort:desc,topic_id:desc） */
export function listTopics(query: TopicListQuery = {}): Promise<PageResult<TopicListItem>> {
  return request<PageResult<TopicListItem>>('/topics', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      keyword: query.keyword,
      kind: query.kind,
      status: query.status,
      mp_visible: query.mp_visible,
    },
  })
}

/** POST /topics — 创建专题/合集草稿（初始 status=draft） */
export function createTopic(payload: TopicCreateRequest): Promise<Topic> {
  return request<Topic>('/topics', { method: 'POST', body: payload })
}

/** GET /topics/{topic_id} — 专题合集详情（含关联内容 items） */
export function getTopic(topicId: number): Promise<Topic> {
  return request<Topic>(`/topics/${topicId}`)
}

/** PATCH /topics/{topic_id} — 局部更新专题/合集基本信息 */
export function updateTopic(topicId: number, payload: TopicUpdateRequest): Promise<Topic> {
  return request<Topic>(`/topics/${topicId}`, { method: 'PATCH', body: payload })
}

/** PUT /topics/{topic_id}/items — 全量替换关联内容（幂等，0..200 条，空数组清空） */
export function replaceTopicItems(
  topicId: number,
  payload: TopicItemsReplaceRequest,
): Promise<Topic> {
  return request<Topic>(`/topics/${topicId}/items`, { method: 'PUT', body: payload })
}

/**
 * POST /topics/{topic_id}/publish — 发布专题/合集（draft/offline/published → published）
 * 契约（contracts/admin.yaml:7898-7933）未定义 requestBody / confirm / expected_version；
 * 二次确认由页面 ElMessageBox 完成，不向服务端发送契约外字段。
 */
export function publishTopic(topicId: number): Promise<Topic> {
  return request<Topic>(`/topics/${topicId}/publish`, { method: 'POST' })
}

/**
 * POST /topics/{topic_id}/offline — 下线专题/合集（仅 published → offline，否则 409/40902）
 * 契约（contracts/admin.yaml:7934-7966）未定义 requestBody / confirm / expected_version；
 * 二次确认由页面 ElMessageBox 完成，不向服务端发送契约外字段。
 */
export function offlineTopic(topicId: number): Promise<Topic> {
  return request<Topic>(`/topics/${topicId}/offline`, { method: 'POST' })
}
