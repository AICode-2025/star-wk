import type { RedirectRule } from '../../shared/types'

export default defineEventHandler((event) => {
  const runtime = useRuntimeConfig()
  const raw = (runtime as unknown as { redirects?: unknown }).redirects
  const redirects: RedirectRule[] = Array.isArray(raw) ? raw as RedirectRule[] : []
  setResponseHeader(event, 'content-type', 'application/json; charset=utf-8')
  return JSON.stringify(redirects, null, 2) + '\n'
})
