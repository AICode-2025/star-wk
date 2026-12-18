import type {
  PaymentConfig,
  PaymentConfigCreateRequest,
  PaymentConfigListQuery,
  PaymentConfigTestResult,
  PaymentConfigUpdateRequest,
} from '@/types'
import { request, type PageResult } from './http'

/** GET /adminapi/payment-configs（仅超管 setting.payment，脱敏） */
export function listPaymentConfigs(
  query: PaymentConfigListQuery,
): Promise<PageResult<PaymentConfig>> {
  return request<PageResult<PaymentConfig>>('/payment-configs', {
    query: {
      page: query.page,
      page_size: query.page_size,
      provider: query.provider,
      scene: query.scene,
    },
  })
}

/** POST /adminapi/payment-configs（confirm=true，凭据只写不读） */
export function createPaymentConfig(
  payload: PaymentConfigCreateRequest,
): Promise<PaymentConfig> {
  return request<PaymentConfig>('/payment-configs', { method: 'POST', body: payload })
}

/** GET /adminapi/payment-configs/{config_id} */
export function getPaymentConfig(configId: number): Promise<PaymentConfig> {
  return request<PaymentConfig>(`/payment-configs/${configId}`)
}

/** PATCH /adminapi/payment-configs/{config_id}（confirm=true，凭据省略保持原值） */
export function updatePaymentConfig(
  configId: number,
  payload: PaymentConfigUpdateRequest,
): Promise<PaymentConfig> {
  return request<PaymentConfig>(`/payment-configs/${configId}`, {
    method: 'PATCH',
    body: payload,
  })
}

/** POST /adminapi/payment-configs/{config_id}/test（连通性测试） */
export function testPaymentConfig(configId: number): Promise<PaymentConfigTestResult> {
  return request<PaymentConfigTestResult>(`/payment-configs/${configId}/test`, {
    method: 'POST',
  })
}
