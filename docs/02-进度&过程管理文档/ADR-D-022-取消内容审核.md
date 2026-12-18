# ADR D-022 · 取消内容编辑/审核员角色，发布前不审核

> **分支口径（D-029）**：历史上曾按阶段使用集成分支口径，已于 D-029 废弃；现行 `main` 为唯一长驻主干与发布分支，开发从 `main` 开短期分支，发布以 tag（`vX.Y.Z`）标记。以下历史记录保留决策事实，不改写。

> **日期**：2026-12-17
> **基线**：以 `git rev-parse origin/main` 为准（历史记录，原基线 SHA 与工作分支已清理）
> **契约版本**：`contracts/admin.yaml` `0.6.0-stage3`（保持版本号不变，按 D-020 冻结 stage 3，stage 4 再升版）
> **状态**：已批准

---

## 1. 背景

D-016 原定 RBAC 三角色（超管 / 内容编辑 / 审核员）+ 资源状态机 `draft → pending_review → published → offline`。
历史基线已落：
- `contracts/admin.yaml` `0.6.0-stage3`：含 `POST /resources/{resource_id}/submit-review`+ `POST /resources/{resource_id}/review` 两个已实现接口（`x-status: implemented`）、`ResourceReviewRequest`Schema、`pending_review` 状态枚举、权限码 `resource.review`/ `resource.submit_review`
- `server/app/adminapi/` 已实现 SubmitReview/Review 控制器
- `server/database/seeds/AdminSeedData.php` 已种子三角色（超管/内容编辑/审核员）
- `admin/src/views/resources/ResourceFormView.vue` 有"提交审核"按钮
- `admin/src/views/review/ReviewView.vue` 审核列表页已落地

用户在 2026-12-17 明确拍板：**不设内容编辑/审核员账号；发布前不审核，发布动作直接生效**。

这是对 D-016 权限与 1A 流程段落的收窄，不是对技术栈、资源模型、契约真源、支付、存储等其他 D-016/D-018/D-020/D-021 条款的推翻。

## 2. 方案

| 方案 | 结论 |
|---|---|
| A. **本轮只改 docs/ + contracts/**（删除 review 接口/Schema/枚举/权限码），server/admin 已有实现代码**保留**不动 | **选定**（用户明确指令：只改 docs/ 与 contracts/） |
| B. 同批清理 server/admin 实现代码 | 用户明确禁止本轮修改 server/、admin/ |
| C. 保留审核代码但关闭入口 | 与用户拍板"不设审核员账号"不符 |

## 3. 决策细节

### 3.1 契约 `contracts/admin.yaml`（0.6.0-stage3，**保持版本号不变**）

| 项 | 行号（历史基线） | 处置 |
|---|---|---|
| `POST /resources/{resource_id}/submit-review` 整个 operation | L826–L862（`POST /resources/{resource_id}/review` 之前） | **整段删除** |
| `POST /resources/{resource_id}/review` 整个 operation | L864–L910（`POST /resources/{resource_id}/publish` 之前） | **整段删除** |
| `ResourceReviewRequest` Schema | L6693–L6712（紧接 `ResourceUpdateRequest` 之后） | **整段删除** |
| `ResourceResponse.status.enum` 中 `pending_review` | L6363 | **删除该枚举值** |
| `ResourceResponse.status.description` | L6369–L6371 | 更新为 `draft → published → offline`（含 `published → draft` 草稿回退）；发布仅允许 `draft/published/offline`；保留侵权 `takedown_pending → takedown` |
| info.description 状态机说明段 | L105–L108 | **整段重写**为新状态机（无审核步骤，`draft → published` 直接流转） |
| `POST /resources/{resource_id}/publish` description | L918 | 发布前置状态从 `draft/pending_review/published/offline` 改为 `draft/published/offline` |
| 默认权限码 enum | L5596、L5634、L5635 | 删除 `resource.review`（L5596）、删除 `resource.submit_review`（L5634）、删除 `resource.review`（L5635） |
| 角色描述 L5591 | "内容编辑/审核员" | 更新为"运营"角色合并；审核员权限 `resource.review` 移除 |
| 提现相关的 `pending_review` | L10004、L10167–L10169 | **保留不动**——这是用户提现申请的审核状态，属于用户申请流程，不是内容审核 |

### 3.2 RBAC 角色简化

- 原 RBAC 角色：超管 / 内容编辑 / 审核员
- 新 RBAC 角色：**超管 / 运营**（运营统一替代内容编辑 + 审核员的资源录入、定价、发布、下架等权限；超管保留支付配置、退款审批、提现审批、系统设置等敏感操作）
- **本轮**：只在 docs/ 和 contracts/ 中声明新角色；server/admin 已有代码中的"内容编辑/审核员"角色暂保留（实现层 Phase 2 清理）。
- server 种子 `AdminSeedData.php` 当前种子三角色 —— **本轮不改**；Phase 2 同步清理。

### 3.3 实现层残留（本轮不动，Phase 2 同步清理）

| 资产 | 现状 | Phase 2 处置 |
|---|---|---|
| `server/app/adminapi/controller/ResourceSubmitReviewController.php`/ `ResourceReviewController.php` | 已实现 | 删除 |
| `server/app/adminapi/route.php` | 已注册 submit-review/review 路由 | 删除 |
| `server/database/seeds/AdminSeedData.php` | 种子三角色 + `resource.submit_review`/`resource.review` 权限码 | 改为两角色，移除两权限码 |
| `server/app/middleware/AdminPermission.php` | 含 `resource.review` 权限校验 | 移除 |
| `admin/src/views/resources/ResourceFormView.vue` | "提交审核"按钮 | 删除 |
| `admin/src/views/review/ReviewView.vue` | 审核列表页 | 删除整个目录 |
| `admin/src/api/resources.ts` | submitResourceReview / reviewResource 方法 | 删除 |
| `admin/src/stores/usePerm.ts` | 权限码含 `resource.submit_review`/`resource.review` | 移除 |
| `admin/src/router/` | 审核相关路由 | 删除 |

### 3.4 审计与合规

- **审计日志保留**：所有发布、下架、改价、定价、分类变更等操作继续写 `audit_log`；只是审核通过/驳回这类条目不再产生。
- 提现、分销、作者申请的"审核"属用户申请流程，**不在本次取消范围**（contracts/admin.yaml 中 `POST /withdrawals/{withdraw_id}/approve|reject|pay` 等接口**保留不动**）。

### 3.5 数据兼容

新项目尚未上线，生产库为空库 + 种子；本决策不涉及历史数据迁移。若 Phase 2 实现阶段预发库有种子残留（`pending_review` 状态的 mock 数据），迁移脚本一次性处理。

## 4. 契约版本说明

D-020 已冻结 `0.4.0-stage2` 和 `0.5.0-stage3` 为阶段 2/3 的冻结基线（冻结原则："基线不动，下阶段升版"）。本次 D-022 是**阶段 3 冻结基线内的"减功能"修订**，不是阶段 4 新增。按：
- 破坏性变更（删除接口、删除枚举值、删除 Schema、删除权限码）本应升主版本；
- 但 D-020 明确"阶段 2/3 契约冻结基线不动"，且本轮明确不进入阶段 4，先保持 `0.6.0-stage3` 不变，等阶段 4 冻结时（假设 `0.7.0-stage4`）自然带出，避免"契约先升版、实现跟不上"的倒挂。
- **契约注释中需在 info.description 里标注"D-022 移除内容审核接口/Schema/枚举/权限码，阶段 4 升版"**，方便追溯。

## 5. 决策台账登记

D-022 已补入 `docs/02-进度&过程管理文档/决策台账.md`，状态为"现行有效"；D-016 条目中 RBAC 三角色段落仍保留，冲突处以 D-022 为准。

## 6. 后果

### 6.1 正面

- 角色简化为两角色，权限码减少 2 个；契约骨架更贴近实现方向。
- 资源状态机从 7 态收敛到 6 态（移除 `pending_review`），减少状态机分支与前端状态渲染复杂度。

### 6.2 代价与风险

- **契约与实现暂时不一致**：本轮契约删掉 submit-review/review 接口，但 server/admin 已实现对应控制器/按钮/页面。这将导致：
  - admin 前端 `npm run build`**不会报错**（前端调的是 `/adminapi/resources/{id}/submit-review`，后端仍有路由，但契约文档与后端接口不一致）；
  - 后端 `php think route:list` 仍能列出两个接口，但契约文档不收录。
  - **Phase 2 必须同批清理**：契约已删 → 后端路由/控制器/种子删 → 前端按钮/页面/API 方法删。这三个动作必须合在一次 PR 里，禁止拆分。
- **静态测试/验收用例**：`docs/06-.../第一阶段验收标准.md` A-14 用例描述、`admin` 可能有的联调 mock、`server` 的集成测试需在 Phase 2 同步更新。本轮不改。

### 6.3 回退方式

- 回退 D-022 = 用 `git revert` 回退本决策对应的提交；
- 契约恢复 submit-review/review 接口、ResourceReviewRequest Schema、pending_review 枚举、resource.review/submit_review 权限码；
- D-016/D-018/D-020 原有三角色与审核相关条款恢复有效；
- 实现层（server/admin）**未被改动**，回退零成本。

## 7. 实施顺序建议（强制同批边界）

```
✅ Phase 1（本分支，已完成）: 契约收口 + 全仓文档同步
  ├── contracts/admin.yaml 删除审核接口/Schema/枚举/权限码
  ├── AGENTS.md、规划、需求、架构、ERD、数据字典、验收标准、执行清单、台账
  └── 版本号保持 0.6.0-stage3，注释标注"D-022 移除内容审核"

❌ Phase 2（实现阶段，必须同批合并）:
  ├── server: 删控制器/路由/中间件校验、改种子为两角色 + 移除两权限码
  ├── admin: 删 ReviewView.vue 目录、删 ResourceFormView 的提交审核按钮、删 api 方法、删 store 权限码
  ├── npm run build + php think route:list（无 review/submit-review 路由）+ db:seed 幂等
  └── 三端编译 + 回归：create draft → publish 直接生效 → offline → draft 回退

Phase 3（回归）:
  审计：发布/下架/改价均有 audit_log；无审核记录；提现 pending_review 不变
```

**Phase 2 必须同批**：禁止"契约先合、实现后删"或"实现先删、契约未同步"，否则造成契约与实际行为倒挂或前端按钮调空接口。

## 8. 待决项关闭

| 编号 | 关闭依据 |
|---|---|
| P0-18（审核枚举 approved/rejected 待定） | D-022：审核接口整体删除，枚举不再需要 |
| P1A-02（权限码清单待定） | D-022：权限码不再含 `resource.review`/ `resource.submit_review` |
| P1A-08（角色命名待统一） | D-022：统一为"超管 / 运营" |
| P1A-26（发布前置状态/是否强制审核通过） | D-022：审核步骤取消，发布仅允许 `draft/published/offline → published` |
| CF-06（角色命名冲突） | D-022 同步关闭 |
| P1A-14（权限码 16 vs 18，新增 resource.view / entitlement.manage） | 待 P1A-14 原拍板继续；D-022 只追加"再移除 resource.review / resource.submit_review"后的最终权限码总数 |
| D-018 冻结的默认权限码清单（18 + 2 + 2 = 22 码） | D-022 修订为 20 + 2 + 2 = 24 码（移除 resource.review / resource.submit_review） |
