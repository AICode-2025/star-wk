# 星辰微库 · 管理后台（`admin/`）

Vue 3 + Vite + TypeScript（strict）+ Pinia + Vue Router + Element Plus 的管理后台 SPA，只调用 `/adminapi`。视觉基线为 D-023 确认的「墨绿 + 香槟金、浅色侧栏、白色圆角卡片」；设计令牌与页面约定见 `docs/05-开发文档/管理后台UI改版方案.md`。

## 1. 环境与命令

| 项 | 值 |
|---|---|
| Node.js | 22.x |
| npm | 10.x |
| 关键依赖 | vue ^3.5、vue-router ^4.5、pinia ^2.3、element-plus ^2.9、vite ^6.0、typescript ~5.7、vue-tsc ^2.2 |

```bash
cd admin
npm install          # 走 .npmrc 的 npmmirror registry
npm run dev          # http://127.0.0.1:5173，/adminapi 代理到 127.0.0.1:8899
npm run type-check   # vue-tsc --noEmit
npm run build        # vue-tsc --noEmit && vite build，产物 admin/dist/（不入库）
npm run preview      # http://127.0.0.1:4173
```

若环境无法写默认 npm 缓存，可显式指定缓存：`npm install --cache /tmp/xcwk-npm-cache`。

## 2. 目录结构

```text
admin/
├─ .env.example              # 环境变量示例（无密钥）
├─ .npmrc                    # npmmirror registry
├─ index.html
├─ package.json / package-lock.json
├─ tsconfig.json
├─ vite.config.ts            # @ 别名、dev server:5173、/adminapi 代理
└─ src/
   ├─ main.ts / App.vue
   ├─ api/                   # 统一请求层 http.ts 与各域 API 模块
   ├─ types/                 # 按 contracts/admin.yaml 手写类型
   ├─ stores/                # Pinia：user/app/tabs 等
   ├─ router/                # 路由、守卫与 modules.ts 菜单定义
   ├─ layouts/               # MainLayout 等外壳
   ├─ components/            # 通用组件（StatCard、ChartCard、MenuSearch、UiEmpty 等）
   ├─ constants/ / utils/
   ├─ views/                 # 各业务页面（登录、素材、资讯、会员、交易、发布、合规、报表、系统等）
   └─ styles/                # tokens.css / base.css / page.css
```

## 3. 菜单与模块

一级菜单为 9 项（四字口径）：工作台 / 素材中心 / 资讯中心 / 会员中心 / 交易结算 / 发布渠道 / 合规巡检 / 数据报表 / 系统设置；菜单由 `src/router/modules.ts` 定义，按 `contracts/admin.yaml` 的权限码（`meta.permission`）过滤，无权限菜单隐藏、接口返回 403。仅映射已注册的真实页面，未实现能力不挂可点击路由。

## 4. 请求与会话约定

- 统一响应类型：`ApiResponse<T> = { code: number; message: string; data: T; request_id: string }`，`code === 0` 为成功；分页 `PageQuery = { page?, page_size? }`，响应 `PageResult<T> = { list, total, page, page_size }`。
- `src/api/http.ts`：基址由 `VITE_API_BASE` 提供（默认 `http://127.0.0.1:8899`，自动拼接 `/adminapi`）；默认 `credentials: 'include'`；写操作自动附带 `X-CSRF-Token`；401 清空用户 store 并跳转 `/login?redirect=...`。
- 默认走真实 API；仅在 `VITE_USE_MOCK=true` 时由 `src/api/mock.ts` 提供无后端预览。
- 敏感操作（改价、退款、提现、支付配置、批量下架等）二次确认并写审计；支付配置仅超管可编辑。

## 5. 设计令牌（D-023）

- `src/styles/tokens.css`：全部设计令牌 + Element Plus 主题变量映射（含 `--primary`、`--gold`、圆角、阴影、布局尺寸等）。
- `src/styles/base.css`：全局重置；`src/styles/page.css`：公共页面类（只允许新增，不允许改名或删除既有类名）。
- 约束：禁止引入 Tailwind / SCSS / 自动导入插件 / 第三方 Vue 组件库；图表仅允许 `echarts`（按需引入）；新页面颜色、圆角、间距、阴影一律引用令牌。

## 6. 环境变量（`.env.example`）

| 键名 | 说明 | 默认 |
|---|---|---|
| `VITE_API_BASE` | 管理接口基址（自动拼接 `/adminapi`） | `http://127.0.0.1:8899` |
| `VITE_API_BASE_URL` | 兼容变量（`VITE_API_BASE` 未设置时回退） | — |
| `VITE_APP_TITLE` | 站点标题 | `星辰微库` |
| `VITE_USE_MOCK` | 仅无后端预览时设为 `true` | 未设置（走真实 API） |

不含任何密码、密钥或证书；真实 `.env` 已被根目录 `.gitignore` 忽略。本地跨端口携带 Cookie 需后端 `CORS_ALLOW_ORIGIN` 包含 `http://127.0.0.1:5173`，或将 `VITE_API_BASE` 设为 `/adminapi` 走 Vite 代理。

## 7. 契约与文档

- 契约真源：`contracts/admin.yaml`（版本以文件头 `info.version` 为准）；先改契约再改 `src/types/` 与 `src/api/`，字段不得自猜。
- 规范：`docs/05-开发文档/开发规范与接口约定.md`；菜单与权限口径见 `docs/02-进度&过程管理文档/决策台账.md`。
- 交付前执行 `npm install && npm run type-check && npm run build`；构建产物不进 git。
