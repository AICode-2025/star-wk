/**
 * 外链域名白名单校验与链接识别（纯前端规则校验，契约口径：
 * 精确域名或 `*.` 通配子域名；仅 http/https；禁止 IP / userinfo）。
 */

const DOMAIN_LABEL_RE = /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/

function isIpv4(host: string): boolean {
  const parts = host.split('.')
  if (parts.length !== 4) return false
  return parts.every((part) => /^\d{1,3}$/.test(part) && Number(part) <= 255)
}

function isIpv6(host: string): boolean {
  const bare = host.startsWith('[') && host.endsWith(']') ? host.slice(1, -1) : host
  return bare.includes(':')
}

export function isIpHost(host: string): boolean {
  return isIpv4(host) || isIpv6(host)
}

function isValidHostname(host: string): boolean {
  if (!host || host.length > 253) return false
  if (host.startsWith('.') || host.endsWith('.') || host.includes('..')) return false
  const labels = host.split('.')
  if (labels.length < 2) return false
  return labels.every((label) => DOMAIN_LABEL_RE.test(label))
}

export type LinkRuleCheck =
  | { ok: true; rule: string; normalizedFromUrl: boolean }
  | { ok: false; message: string }

/**
 * 校验并规范化一条白名单规则。
 * - 输入 `http(s)://host` 时提取 host 并拒绝 userinfo / 非 http(s)；
 * - 仅允许精确域名或 `*.` 前缀通配；禁止 IP。
 */
export function normalizeDomainRule(raw: string): LinkRuleCheck {
  const input = raw.trim().toLowerCase()
  if (!input) return { ok: false, message: '域名不能为空' }
  if (input.length > 255) return { ok: false, message: '单条规则长度不能超过 255 字符' }
  if (input.includes('@')) return { ok: false, message: '域名规则禁止包含 userinfo（@）' }

  let candidate = input
  let normalizedFromUrl = false
  if (input.includes('://')) {
    let parsed: URL
    try {
      parsed = new URL(input)
    } catch {
      return { ok: false, message: '链接格式非法，无法识别域名' }
    }
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
      return { ok: false, message: '仅支持 http/https 链接' }
    }
    if (parsed.username || parsed.password) {
      return { ok: false, message: '链接禁止包含用户名或密码（userinfo）' }
    }
    candidate = parsed.hostname.toLowerCase()
    normalizedFromUrl = true
  } else if (/[/?#:]/.test(input)) {
    return { ok: false, message: '请只填写域名（如 pan.baidu.com），不要带端口、路径或参数' }
  }

  let host = candidate
  if (host.startsWith('*.')) {
    host = host.slice(2)
    if (!host || host.startsWith('*.')) {
      return { ok: false, message: '通配规则仅支持 `*.example.com` 形式' }
    }
  } else if (host.includes('*')) {
    return { ok: false, message: '通配规则仅支持最左侧 `*.` 前缀' }
  }

  if (isIpHost(host)) {
    return { ok: false, message: '白名单禁止使用 IP 地址' }
  }
  if (!isValidHostname(host)) {
    return { ok: false, message: '域名格式非法（示例：pan.baidu.com 或 *.example.com）' }
  }

  const rule = candidate.startsWith('*.') ? `*.${host}` : host
  return { ok: true, rule, normalizedFromUrl }
}

export function isValidDomainRule(rule: string): boolean {
  const result = normalizeDomainRule(rule)
  return result.ok && result.rule === rule.trim().toLowerCase()
}

/** 返回命中的白名单规则；未命中返回 null（白名单为空即 fail-closed） */
export function matchWhitelist(host: string, rules: string[]): string | null {
  const normalizedHost = host.trim().toLowerCase()
  if (!normalizedHost) return null
  for (const rawRule of rules) {
    const rule = rawRule.trim().toLowerCase()
    if (!rule) continue
    if (rule.startsWith('*.')) {
      const suffix = rule.slice(2)
      if (suffix && normalizedHost.endsWith(`.${suffix}`) && normalizedHost !== suffix) {
        return rule
      }
    } else if (normalizedHost === rule) {
      return rule
    }
  }
  return null
}

export interface LinkRecognitionResult {
  valid: boolean
  url?: string
  protocol?: string
  host?: string
  matched_rule?: string | null
  in_whitelist?: boolean
  reason: string
}

/** 外链识别与白名单命中校验（不请求网络，本地解析 URL 并比对白名单） */
export function recognizeLink(rawUrl: string, whitelist: string[]): LinkRecognitionResult {
  const text = rawUrl.trim()
  if (!text) return { valid: false, reason: '请输入外链地址' }
  let parsed: URL
  try {
    parsed = new URL(text)
  } catch {
    return { valid: false, reason: 'URL 非法：需为完整绝对地址（含 http:// 或 https://）' }
  }
  if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
    return { valid: false, reason: '仅支持 http/https 外链' }
  }
  if (parsed.username || parsed.password) {
    return {
      valid: false,
      protocol: parsed.protocol.replace(':', ''),
      host: parsed.hostname,
      reason: 'URL 禁止包含 userinfo（用户名/密码）',
    }
  }
  const host = parsed.hostname.toLowerCase()
  if (!host) return { valid: false, reason: '无法识别 URL 域名' }
  if (isIpHost(host)) {
    return {
      valid: false,
      protocol: parsed.protocol.replace(':', ''),
      host,
      matched_rule: null,
      in_whitelist: false,
      reason: 'host 为 IP 地址，白名单禁止 IP，必不命中',
    }
  }
  const matched = matchWhitelist(host, whitelist)
  if (whitelist.length === 0) {
    return {
      valid: false,
      protocol: parsed.protocol.replace(':', ''),
      host,
      matched_rule: null,
      in_whitelist: false,
      reason: '白名单为空（fail-closed）：全部外链保存/发布将被拒绝（422/42203）',
    }
  }
  if (!matched) {
    return {
      valid: false,
      protocol: parsed.protocol.replace(':', ''),
      host,
      matched_rule: null,
      in_whitelist: false,
      reason: `域名 ${host} 未命中白名单（保存/发布将返回 422/42203）`,
    }
  }
  return {
    valid: true,
    url: text,
    protocol: parsed.protocol.replace(':', ''),
    host,
    matched_rule: matched,
    in_whitelist: true,
    reason: `命中规则 ${matched}，可保存/发布（仍需 link_only 与 extra.link_url）`,
  }
}
