import type { RedirectRule } from '../../shared/types'

export default defineEventHandler((event) => {
  const runtime = useRuntimeConfig()
  const raw = (runtime as unknown as { redirects?: unknown }).redirects
  const redirects: RedirectRule[] = Array.isArray(raw) ? raw as RedirectRule[] : []
  const lines = redirects
    .filter((rule) => rule && typeof rule.from === 'string' && rule.from.startsWith('/') && typeof rule.to === 'string' && rule.to !== '')
    .map((rule) => `${rule.from} ${rule.to} ${Number(rule.status) || 301}`)
  setResponseHeader(event, 'content-type', 'text/plain; charset=utf-8')
  return lines.join('\n') + (lines.length > 0 ? '\n' : '')
})
