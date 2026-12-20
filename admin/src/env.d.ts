/// <reference types="vite/client" />

/** 构建期由 vite.config.ts 从 admin/package.json 注入 */
declare const __APP_VERSION__: string
/** 构建期由 vite.config.ts 从 contracts/admin.yaml 的 info.version 注入 */
declare const __ADMIN_CONTRACT_VERSION__: string

interface ImportMetaEnv {
  /** 管理接口基址，默认 http://127.0.0.1:8899（请求层自动拼接 /adminapi） */
  readonly VITE_API_BASE?: string
  /** 兼容旧变量名 */
  readonly VITE_API_BASE_URL?: string
  readonly VITE_APP_TITLE?: string
}

interface ImportMeta {
  readonly env: ImportMetaEnv
}
