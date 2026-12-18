import type { AccountStatus, DataScope, PermissionCode } from './common'

export interface Role {
  role_id: number
  name: string
  description?: string
  permissions: PermissionCode[]
  data_scope: DataScope
  status: AccountStatus
  /** 草案新增，后端待回填，前端按可选处理 */
  category_ids?: number[]
  is_builtin?: boolean
  created_at?: string
  updated_at?: string
}

export interface CurrentAdmin {
  admin_id: number
  username: string
  display_name?: string | null
  status: AccountStatus
  role_ids: number[]
  roles: Role[]
  permissions: PermissionCode[]
  data_scope: DataScope
  /** 草案新增，后端待回填 */
  category_ids?: number[]
}

export interface LoginRequest {
  username: string
  password: string
}

export interface LoginData {
  admin: CurrentAdmin
  csrf_token: string
}

/** 管理员（AdminUser，不含密码/哈希；来源：AdminUser schema） */
export interface AdminUser {
  admin_id: number
  username: string
  display_name?: string | null
  status: AccountStatus
  role_ids: number[]
  last_login_at?: string | null
  created_at: string
  updated_at: string
}

export interface AdminListQuery {
  page?: number
  page_size?: number
  sort?: string
  keyword?: string
  status?: AccountStatus | ''
}

export interface AdminCreateRequest {
  username: string
  password: string
  display_name?: string
  role_ids: number[]
  status?: AccountStatus
}

export interface AdminUpdateRequest {
  display_name?: string
  password?: string
  role_ids?: number[]
  status?: AccountStatus
}
