# ADR D-025 · C 端四 tab 信息架构与周报入口

> **分支口径（D-029）**：历史上曾按阶段使用集成分支口径，已于 D-029 废弃；现行 `main` 为唯一长驻主干与发布分支，开发从 `main` 开短期分支，发布以 tag（`vX.Y.Z`）标记。以下历史记录保留决策事实，不改写。

> **日期**：2026-12-18（修订：2026-12-18 定案 B）
> **基线**：以 `git rev-parse origin/main` 为准（历史记录，原基线 SHA 与工作分支已清理）
> **关联契约**：`contracts/admin.yaml` `1.0.0-stage3`、`openapi.yaml` `1.7.0-stage3`
> **状态**：已批准（用户 2026-12-18 拍板；路径定案 B：资讯 tab 使用 `pages/article/index`，不改页面，专题页保留但不再作为 tab）

---

## 1. 背景与现状证据

- 决策台账 D-003 仍写「现行四项：首页 / 打卡 / 专题 / 我的」，并规定改动 tabBar 需用户确认（`docs/02-进度&过程管理文档/决策台账.md` D-003 行）。
- 但阶段 2 之后的提交（`feat(zwxc-star): C 端底部导航改为 首页/素材/资讯/我的`）已实际落地四 tab：
  - 历史集成基线的 `ZWXC-Star/pages.json:66-71` tabBar list 曾为：首页（`pages/index/index`）/ 素材（`pages/sucai/index`）/ 资讯（`pages/topic/index`）/ 我的（`pages/mine/index`）；`ZWXC-Star/components/app-tabbar/app-tabbar.uvue:50-77` 自绘 `navList` 同顺序，资讯项文案 `txt_news_text`、路径 `/pages/topic/index`（`:66-67`）。
  - 资讯实现已新增 `ZWXC-Star/pages/article/index.uvue` 并保留 `ZWXC-Star/pages/topic/*` 专题页；**用户 2026-12-18 定案 B：C 端资讯 tab 使用 `pages/article/index`，不改页面；原专题页 `pages/topic/index` 保留但不再作为 tab。**
- `openapi.yaml` 当前无专题端点，旧 1.1.0 `/SucaiTopic/*` 已按 1.2.0-stage1a 移除；D-021 已将资讯确立为独立主线。

用户 2026-12-18 拍板：周报 = 每周一篇 article + 一个聚合页；入口在资讯 tab 顶部固定位、不占 tab；聚合页先按周报期号列出；是否自动收集当周文章给最省方案（见 D-024）。

---

## 2. 方案对比

| 方案 | tab 结构 | 利 | 弊/代价 | 结论 |
|---|---|---|---|---|
| A. 维持 D-003 旧四项 | 首页 / 打卡 / 专题 / 我的 | 与旧文档字面一致 | 与代码现状不符（已改为 首页/素材/资讯/我的）；无素材 tab；与「素材+资讯+知识付费」三主线冲突 | 否 |
| B. 四 tab：首页 / 素材 / 资讯 / 我的（**选定**） | 底部四 tab 顺序与 `pages.json:66-71`、`app-tabbar.uvue:50-77` 一致；**资讯 tab 指向 `pages/article/index`（不改页面）**，原专题页 `pages/topic/index` 保留但不再作为 tab；周报入口固定在资讯 tab 顶部，不新增 tab | 三主线各有入口；资讯 tab 承载日更资讯 + 周报聚合页固定入口；不增加底部导航拥挤度；专题页保留可独立访问/分享，不丢存量内容 | 需更新 D-003 记录；历史集成基线的 `pages.json:69`/`app-tabbar.uvue:66-67` 曾指向 `pages/topic/index`，资讯实现已切换为 `pages/article/index`；资讯页后续只需按新契约适配，不重做页面 | **选定** |
| C. 五 tab 增加「周报」 | 首页 / 素材 / 资讯 / 周报 / 我的 | 周报独立入口 | 用户明确「入口在资讯 tab 顶部固定位、不占 tab」；五 tab 拥挤、周报更新频率低（每周） | 否 |
| D. 周报替换某个 tab | 例如 首页 / 素材 / 周报 / 我的 | 少一个 tab | 用户明确不占 tab；会丢失资讯主入口 | 否 |

---

## 3. 决策细节

1. **四 tab 固定**：首页 / 素材 / 资讯 / 我的（顺序以 `ZWXC-Star/pages.json:66-71`、`ZWXC-Star/components/app-tabbar/app-tabbar.uvue:50-77` 为准）；本条取代 D-003 中「首页 / 打卡 / 专题 / 我的」的旧四项表述，D-003「改动 tabBar 需用户确认」等其余口径继续有效。
2. **资讯 tab 路径使用 `pages/article/index`**（用户 2026-12-18 定案 B，不改页面）；**原专题页 `pages/topic/index` 保留但不再作为 tab**（保留路由/存量内容与分享访问，不占底部导航）；历史集成基线 `pages.json:69`/`app-tabbar.uvue:66-67` 的 `pages/topic/index` 已随资讯实现切换。
3. **周报入口**：固定在资讯 tab 顶部固定位（不占 tab、不新增底部导航项），点击进入周报聚合页。
4. **聚合页**：先按周报期号列出 `article.type=weekly AND status=published`（`GET /weeklies`，默认 `issue_no:desc`）；周报详情走 `GET /weeklies/{article_id}`（`openapi.yaml:1591-1664`）。
5. **不自动收集当周文章**（最省方案，详见 D-024 §5）：周报由运营在后台用 Markdown 轻编辑；零新表、零定时任务、零额外关联维护；后续如需自动汇总另走 ADR 与契约升版。
6. **C 端接口**：新增 `GET /articles`、`GET /articles/{article_id}`、`GET /weeklies`、`GET /weeklies/{article_id}`（`openapi.yaml:1513-1664`），4 个端点 `x-status` 已收口为 `implemented`（C 端 34 ops / 0 planned）；不复用旧专题接口（当前契约无专题 path，旧 `/SucaiTopic/*` 已移除）；`content_html` 按 `ArticleDetail.content_html` 的 XSS 白名单净化（脚本/事件属性/`javascript:` 等移除或转义）。
7. **页面实现边界**：本轮只定信息架构与契约，不改 `ZWXC-Star/`；后续实现按前端硬规则在 `pages/` 新增/适配资讯与周报页面，平台差异只放 `platform/` 与 `common/`。

---

## 4. 取舍与代价

- **正面**：与基线已落地的四 tab 顺序一致，消除 D-003 与代码的冲突；资讯主线有独立 tab（`pages/article/index`）与周报固定入口，不增加底部导航项；专题页保留但不再占 tab；聚合页按周报期号列出实现最简。
- **代价/风险**：
  1. 历史集成基线的 `pages.json:69`/`app-tabbar.uvue:66-67` 曾指向 `pages/topic/index`，资讯实现已切换为 `pages/article/index`；如配置中仍有旧路径，按 `pages/article/index` 对齐。
  2. 周报入口固定在资讯 tab 顶部，需 C 端页面布局改动（不占 tab，但占用顶部固定位）；本轮不改页面（用户定案 B）。
  3. 专题页 `pages/topic/index` 保留为非 tab 页面，需保持其路由/分享可用，避免存量链接失效。
  4. 不自动收集当周文章，周报内容依赖运营每周手工编辑。

---

## 5. 回退与验证

- **回退**：`git revert` 本分支提交即可；本轮不改 `ZWXC-Star/` 代码，无运行时影响；D-003 旧表述恢复。
- **验证**：`contracts/admin.yaml`、`openapi.yaml`PyYAML 解析通过、`$ref` 无悬空、operationId 无重复；计数与 `contracts/README.md` 一致（admin 118 ops：114 implemented / 4 planned；openapi 34 ops：34 implemented / 0 planned）；未运行三端编译（本轮未改 C 端代码）。
