import type {
  PublishTask,
  PublishTaskListQuery,
  PublishTaskRetryRequest,
} from '@/types'
import { request, type PageResult } from './http'

export function listPublishTasks(query: PublishTaskListQuery): Promise<PageResult<PublishTask>> {
  return request<PageResult<PublishTask>>('/publish-tasks', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      resource_id: query.resource_id,
      channel: query.channel,
      platform: query.platform,
      status: query.status,
    },
  })
}

export function retryPublishTask(taskId: number, payload: PublishTaskRetryRequest = {}): Promise<PublishTask> {
  return request<PublishTask>(`/publish-tasks/${taskId}/retry`, {
    method: 'POST',
    body: payload,
  })
}
