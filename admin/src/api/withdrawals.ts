import type {
  WithdrawApplyDetail,
  WithdrawApproveRequest,
  WithdrawListQuery,
  WithdrawPayRequest,
  WithdrawRejectRequest,
  WithdrawApply,
} from '@/types'
import { request, type PageResult } from './http'

/** GET /adminapi/withdrawals（权限 withdraw.approve） */
export function listWithdrawals(query: WithdrawListQuery): Promise<PageResult<WithdrawApply>> {
  return request<PageResult<WithdrawApply>>('/withdrawals', {
    query: {
      page: query.page,
      page_size: query.page_size,
      sort: query.sort,
      status: query.status,
      user_id: query.user_id,
      withdraw_no: query.withdraw_no,
      created_from: query.created_from,
      created_to: query.created_to,
    },
  })
}

/** GET /adminapi/withdrawals/{withdraw_id}（含打款流水） */
export function getWithdrawDetail(withdrawId: number): Promise<WithdrawApplyDetail> {
  return request<WithdrawApplyDetail>(`/withdrawals/${withdrawId}`)
}

/** POST /adminapi/withdrawals/{withdraw_id}/approve（confirm=true 必填） */
export function approveWithdraw(
  withdrawId: number,
  payload: WithdrawApproveRequest,
): Promise<WithdrawApplyDetail> {
  return request<WithdrawApplyDetail>(`/withdrawals/${withdrawId}/approve`, {
    method: 'POST',
    body: payload,
  })
}

/** POST /adminapi/withdrawals/{withdraw_id}/reject（confirm=true + reason 必填） */
export function rejectWithdraw(
  withdrawId: number,
  payload: WithdrawRejectRequest,
): Promise<WithdrawApplyDetail> {
  return request<WithdrawApplyDetail>(`/withdrawals/${withdrawId}/reject`, {
    method: 'POST',
    body: payload,
  })
}

/** POST /adminapi/withdrawals/{withdraw_id}/pay（confirm=true；仅 mock 渠道） */
export function payWithdraw(
  withdrawId: number,
  payload: WithdrawPayRequest,
): Promise<WithdrawApplyDetail> {
  return request<WithdrawApplyDetail>(`/withdrawals/${withdrawId}/pay`, {
    method: 'POST',
    body: payload,
  })
}