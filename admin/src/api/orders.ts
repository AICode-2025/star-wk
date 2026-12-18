import type {
  Order,
  OrderCloseRequest,
  OrderDetail,
  OrderListQuery,
  RefundApplyRequest,
  RefundCompleteRequest,
  RefundRecord,
} from '@/types'
import { request, type PageResult } from './http'

/** GET /adminapi/orders（权限 order.view） */
export function listOrders(query: OrderListQuery): Promise<PageResult<Order>> {
  return request<PageResult<Order>>('/orders', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      order_no: query.order_no,
      user_id: query.user_id,
      biz_type: query.biz_type,
      status: query.status,
      created_from: query.created_from,
      created_to: query.created_to,
    },
  })
}

/** GET /adminapi/orders/{order_id}（权限 order.view） */
export function getOrderDetail(orderId: number): Promise<OrderDetail> {
  return request<OrderDetail>(`/orders/${orderId}`)
}

/** POST /adminapi/orders/{order_id}/close（权限 order.manage，confirm=true） */
export function closeOrder(orderId: number, payload: OrderCloseRequest): Promise<OrderDetail> {
  return request<OrderDetail>(`/orders/${orderId}/close`, { method: 'POST', body: payload })
}

/** POST /adminapi/orders/{order_id}/refund（权限 refund.approve，confirm=true） */
export function applyOrderRefund(
  orderId: number,
  payload: RefundApplyRequest,
): Promise<RefundRecord> {
  return request<RefundRecord>(`/orders/${orderId}/refund`, {
    method: 'POST',
    body: payload,
  })
}

/** POST /adminapi/refund-records/{refund_id}/complete（权限 refund.approve，confirm=true） */
export function completeRefund(
  refundId: number,
  payload: RefundCompleteRequest,
): Promise<RefundRecord> {
  return request<RefundRecord>(`/refund-records/${refundId}/complete`, {
    method: 'POST',
    body: payload,
  })
}
