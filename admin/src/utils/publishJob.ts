import type {
  Job,
  PublishChannelResult,
  PublishContentType,
  PublishJobAction,
  PublishJobDetail,
  PublishJobItem,
} from '@/types'
import { PUBLISH_CHANNEL_OPTIONS } from '@/constants/enums'

/** 生成符合契约长度（8–64）的 Idempotency-Key */
export function generateIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  const left = Date.now().toString(36)
  const right = Math.random().toString(36).slice(2, 12)
  return `pj-${left}-${right}`.slice(0, 64)
}

function isContentType(value: unknown): value is PublishContentType {
  return value === 'resource' || value === 'article' || value === 'weekly'
}

/** 从 job.params 或逐条结果推断任务内容类型 */
export function resolveJobContentType(
  job?: Job | null,
  items?: PublishJobItem[],
): PublishContentType | '' {
  const raw = job?.params?.content_type
  if (isContentType(raw)) return raw
  const first = items?.[0]?.content_type
  return first && isContentType(first) ? first : ''
}

/** 从 job.params 读取任务动作 */
export function resolveJobAction(job?: Job | null): PublishJobAction | '' {
  const raw = job?.params?.action
  return raw === 'publish' || raw === 'offline' ? raw : ''
}

/** 从 job.params 读取渠道列表（展示用） */
export function resolveJobChannels(job?: Job | null): string[] {
  const raw = job?.params?.channels
  if (!Array.isArray(raw)) return []
  return raw.filter((item): item is string => typeof item === 'string')
}

/** 从 job.params 读取目标 ID 列表（展示用） */
export function resolveJobIds(job?: Job | null): number[] {
  const raw = job?.params?.ids
  if (!Array.isArray(raw)) return []
  return raw.filter((item): item is number => typeof item === 'number')
}

/** 逐渠道结果中的失败/拦截原因（用于列表内直接展示，不必展开） */
export function channelIssueTexts(results?: PublishChannelResult[] | null): string[] {
  if (!results?.length) return []
  return results
    .filter(
      (result) =>
        Boolean(result.error_code) || result.result === 'blocked' || result.result === 'failed',
    )
    .map((result) => {
      const label =
        PUBLISH_CHANNEL_OPTIONS.find((item) => item.value === result.channel)?.label ??
        result.channel
      const code = result.error_code ? `${result.error_code} ` : ''
      return `${label}：${code}${result.reason || '未成功'}`
    })
}

/** 失败项是否包含 warn 灰区拦截（42214），重试时需要理由 */
export function itemNeedsComplianceOverride(item: PublishJobItem): boolean {
  if (item.error_code === 42214) return true
  if (item.channel_results?.some((result) => result.error_code === 42214)) return true
  if (item.blocked_channels?.some((blocked) => blocked.error_code === 42214)) return true
  return false
}

/** 详情中是否存在需要合规放行理由的失败项 */
export function detailNeedsComplianceOverride(detail?: PublishJobDetail | null): boolean {
  if (!detail) return false
  return detail.items.some((item) => item.status === 'failed' && itemNeedsComplianceOverride(item))
}

/** 失败项中是否已有达到重试上限（3 次）的条目 */
export function detailHasMaxRetryFailed(detail?: PublishJobDetail | null): boolean {
  if (!detail) return false
  return detail.items.some((item) => item.status === 'failed' && item.retry_count >= 3)
}
