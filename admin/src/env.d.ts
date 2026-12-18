/// <reference types="vite/client" />

interface ImportMetaEnv {
  /** 管理接口基址，默认 http://127.0.0.1:8899（请求层自动拼接 /adminapi） */
  readonly VITE_API_BASE?: string
  /** 兼容旧变量名 */
  readonly VITE_API_BASE_URL?: string
  readonly VITE_APP_TITLE?: string
  /** 仅在无后端预览时设为 'true'；默认走真实 API */
  readonly VITE_USE_MOCK?: string
}

interface ImportMeta {
  readonly env: ImportMetaEnv
}
