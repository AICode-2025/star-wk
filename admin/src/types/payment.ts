import type { PageQuery } from '@/api/http'

export type PaymentProvider = 'wechat' | 'alipay'

export type PaymentScene =
  | 'mp_weixin_jsapi'
  | 'h5_weixin_jsapi'
  | 'h5_weixin_mweb'
  | 'h5_alipay_wap'
  | 'app_wechat'
  | 'app_alipay'

export type PaymentMode = 'sandbox' | 'production'

export type PaymentPlatform = 'mp-weixin' | 'h5' | 'android' | 'ios' | 'harmony'

export interface PaymentConfigTestCheck {
  name: string
  passed: boolean
  detail?: string
}

export interface PaymentConfigTestResult {
  success: boolean
  tested_at: string
  latency_ms?: number
  message?: string
  checks?: PaymentConfigTestCheck[]
}

/**
 * 支付配置（脱敏只读），对齐 contracts/admin.yaml。
 * 密钥/证书/公钥只写不读：响应仅掩码、has_* 标记与摘要，永不返回明文。
 */
export interface PaymentConfig {
  config_id: number
  provider: PaymentProvider
  scene: PaymentScene
  mch_id_masked?: string
  app_id?: string
  api_v3_key_masked?: string
  private_key_masked?: string
  cert_masked?: string
  cert_serial?: string | null
  has_api_v3_key?: boolean
  has_private_key?: boolean
  has_cert?: boolean
  alipay_public_key_masked?: string
  has_alipay_public_key?: boolean
  notify_url?: string
  return_url?: string | null
  enabled_platforms?: PaymentPlatform[]
  mode?: PaymentMode
  is_enabled?: boolean
  last_test_result?: PaymentConfigTestResult | null
  last_test_at?: string | null
  secret_ref?: string | null
  created_at?: string
  updated_at?: string
}

export interface PaymentConfigListQuery extends PageQuery {
  provider?: PaymentProvider | ''
  scene?: PaymentScene | ''
}

export interface PaymentConfigCreateRequest {
  provider: PaymentProvider
  scene: PaymentScene
  /** 微信场景必填；支付宝场景可省略 */
  mch_id?: string
  app_id: string
  /** 仅微信场景必填（只写） */
  api_v3_key?: string
  /** 微信/支付宝均必填（只写） */
  private_key_pem: string
  /** 仅微信场景必填（只写） */
  cert_pem?: string
  /** 仅微信场景必填 */
  cert_serial?: string
  /** 仅支付宝场景必填（只写） */
  alipay_public_key_pem?: string
  notify_url: string
  return_url?: string | null
  enabled_platforms?: PaymentPlatform[]
  mode: PaymentMode
  is_enabled?: boolean
  confirm: boolean
}

export interface PaymentConfigUpdateRequest {
  mch_id?: string
  app_id?: string
  api_v3_key?: string
  private_key_pem?: string
  cert_pem?: string
  alipay_public_key_pem?: string
  cert_serial?: string
  notify_url?: string
  return_url?: string | null
  enabled_platforms?: PaymentPlatform[]
  mode?: PaymentMode
  is_enabled?: boolean
  confirm: boolean
}
