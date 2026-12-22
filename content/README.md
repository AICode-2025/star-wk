# 星辰微库 · content（BullFlow Python 服务）

本目录收录改造后的 BullFlow Python 源码（FastAPI），与 `server/`（PHP / ThinkPHP）平级，同仓库、同版本管理。

## 来源与基线

- 上游仓库：<https://github.com/jaikydota/BullFlow>
- 上游基线 commit：`c5ac5833c76c6948b0491a4584fdf1cca5b3fbe9`（`bullflow-local-zero-model.bundle`）
- 改造 commit：`4f5d944d0150dd91cc76bb9579b6be535b1d2c50`（`bullflow-auth-bridge.bundle`，基线 + 登录打通）
- 许可：上游为 **MIT License**，原文见 [LICENSE](./LICENSE)（保留，不可删除）
- 搬运范围：上游 `backend/`、`tlf_backend/`、`paddleocr/`；上游 `frontend/`、`admin_frontend/`、`tlf_frontend/` 为 React/Vue 参考实现，不在本仓库保留。

## 子目录总览与启用结论

| 目录 | 上游路径 | 是什么 | 运行形态 | 本项目是否启用 | 说明 |
|---|---|---|---|---|---|
| `content/backend/` | `backend/` | BullFlow 主后端（RAG / 内容生成 / 国内分发 / 管理 API），上一轮已搬入 | FastAPI + MySQL + Milvus Lite，端口 `8021`（上游 compose） | **启用** | 已做本地零模型与 star-wk JWT 打通改造，见下方清单 |
| `content/tlf_backend/` | `tlf_backend/` | 「推量发」多租户发布网关（独立服务，统一对接灵径 lapi.cc 与 Composio 海外平台） | FastAPI + 独立 MySQL 库 `matrix365_tlf` + Redis，端口 `8041` | **启用（有前提）** | 必须搬：`content/backend` 的 `/api/v1/tlf/*` 接口通过 HTTP 调它；需独立建库、配置 Redis 与 LAPI/Composio 凭据，未配置时相关分发接口返回 `50302` |
| `content/paddleocr/` | `paddleocr/` | PaddleOCR PP-StructureV3 Serving（PDF/图片版面分析 + OCR + 表格/图表转 Markdown） | Docker + PaddleX + **NVIDIA GPU**，端口 `8866` | **不启用（未搬入）** | 需要 GPU 与本地模型权重（自动下载），超出 4C4G 单机基线；改走外部 OCR API，见下文 |

> 注：`content/backend/` 由上一轮交付（独立 bundle `starwk-content-python-backend.bundle`）搬入；`content/tlf_backend/` 为本次补充搬运。若合并时本 README 与上一轮内容冲突，以保留三个子目录说明的版本为准。

## `content/tlf_backend/`（推量发网关）

- **作用**：多租户发布网关。对外提供开发者 SDK（`/api/sdk/v1/*`，Bearer app_key）、后台管理（`/api/admin/v1/*`，本地 JWT）、灵径回调（`/api/webhooks/lapi`）与 Composio 回调（`/api/webhooks/composio`），入口见 `tlf_backend/tlf_app/main.py:1-9` 与 `tlf_backend/tlf_app/api/router.py`。
- **入口与端口**：`uvicorn tlf_app.main:app --port 8041`，`tlf_backend/Dockerfile:30-32` 暴露 `8041`；健康检查 `GET /health`（`tlf_backend/tlf_app/main.py:130-132`）。
- **依赖**：见 `tlf_backend/requirements.txt`（FastAPI / uvicorn / SQLAlchemy async + asyncmy / alembic / redis / httpx / socksio / composio）。
- **独立数据与配置**：独立 MySQL 库 `matrix365_tlf`（`tlf_backend/tlf_app/core/config.py:33`）、Redis（`config.py:36`，用于 webhook 防重放与授权状态缓存）、自有 JWT 密钥（`config.py:19`）、灵径与 Composio 凭据（`config.py:50-72`）。环境变量模板见 `tlf_backend/.env.example`，真实 `.env` 不入库。
- **是否被调用（判断依据）**：
  - `content/backend/app/services/tlf_client.py:1-15,108-111` 作为「默认子租户」通过 `TLF_BASE_URL / TLF_APP_ID / TLF_APP_KEY` HTTP 调用网关；
  - `content/backend/app/core/config.py:250` 默认 `TLF_BASE_URL=http://tlf-backend:8041/api/sdk/v1`；
  - `content/backend/app/api/v1/tlf.py` 的 `/tlf/*` 路由（账号授权、发布、指标、风控）全部转发到 `tlf_client`；
  - `content/backend/app/services/oversea_platforms.py:3` 要求与 `tlf_backend` 的 `services/platform_registry.py` 平台清单同源；
  - 上游 `docker-compose.yml:64-83` 将其作为独立容器 `tlf-backend` 运行在 `8041`。
  - 结论：它是**独立服务**，不是 `backend` 内部模块；但国内/海外多平台分发链路依赖它，缺失会导致 `backend` 的 `/tlf/*` 调不到接口，因此本次搬入并在需要分发功能时启用。
- **迁移**：`tlf_backend/alembic/versions/0001`～`0016`，启动/部署前执行 `alembic upgrade head`。

## `content/paddleocr/`（未搬入，不启用）

- **上游内容**：仅 2 个文件——`docker-compose.paddleocr.yml` 与 `PP-StructureV3.yaml`，没有 Python 源码，镜像需自行基于 PaddleX 构建（`paddleocr:v1`，见 compose 第 3-5 行）。
- **提供的能力**：`PP-StructureV3` 文档解析管线，`POST /layout-parsing` 返回结构化 Markdown；含版面分析（`PP-DocLayout_plus-L`、`PP-DocBlockLayout`）、OCR（`PP-OCRv5_mobile_det/rec`）、表格识别（`SLANeXt_wired` / `SLANet_plus` / `RT-DETR-L_*`）、图表转表（`PP-Chart2Table`）等模型（`PP-StructureV3.yaml:2,16,65,70,102,118,136,141,146,151`），并带印章/公式子管线定义。
- **为什么需要模型/GPU**：compose 声明 `nvidia` GPU 1 卡（第 10-16 行）、显存上限 `4096MB`（第 20 行）、`paddlex --serve ... --device gpu`（第 26 行）；模型目录 `model_dir: null` 由 PaddleX 首次运行自动下载权重到 `/root/.paddlex`（第 21-24 行）。4C4G 无 GPU 单机无法承载。
- **上游如何被调用**：`content/backend/app/services/ocr_service.py:54-92` 调 `{OCR_SERVICE_URL}/layout-parsing`；`content/backend/app/core/config.py:229-232` 默认 `OCR_SERVICE_URL=http://localhost:8866`、`OCR_ENABLED=true`、`OCR_FALLBACK_TO_PYMUPDF=true`；`content/backend/app/utils/file_parser.py` 解析优先级为 OCR → Pandoc → PyMuPDF/内置解析器，OCR 失败自动降级。
- **本项目结论（不搬）**：按任务停止条件，不搬 `paddleocr/` 目录、不部署本地 OCR 模型。
- **替代方案**：OCR 统一走外部 OCR API，通过已有配置 `OCR_SERVICE_URL` 以 HTTP 调用（默认关闭 `OCR_ENABLED=false`）；`content/backend` 对 PDF 降级使用 PyMuPDF（仅能提取文本层，扫描件/图片文字会丢失），DOCX/HTML 等走 Pandoc。第三方外部 OCR 供应商尚未选定和接入，接入时只需在 `content/backend/app/services/ocr_service.py` 适配外部 API 协议，不需要本地 GPU 模型；在配置前，PDF/图片的 OCR 能力视为未启用。若后续确需自建，再按 `PP-StructureV3.yaml` 与 compose 单独部署到带 GPU 的机器，并以 `OCR_SERVICE_URL` 指向它。

## `content/backend/` 做过的改造清单（上一轮交付）

1. **本地零模型**：移除 `torch`、`transformers`、`sentence-transformers`、`FlagEmbedding`、`open-clip-torch`、`wtpsplit` 等本地模型依赖，分块改为正则 / 语义切分，Embedding / Reranker / CLIP 全部走外部 HTTP API（OpenAI 兼容），无配置时降级或返回明确业务错误。
2. **Milvus Lite**：新增 `MILVUS_MODE`（默认 `lite`），使用内嵌 Milvus Lite 本地文件（`data/milvus_lite.db`），无需 etcd / MinIO / 独立进程；Lite 模式保留 `FLAT` 索引与写锁。
3. **MySQL ngram 替代 ES**：移除 Elasticsearch 依赖与调用，关键词全文检索改为 MySQL 8 ngram FULLTEXT（新增迁移 `c9f4a7e2b1d8`），混合检索支持无向量时降级为纯全文。
4. **DeepSeek provider**：LLM 供应商新增 DeepSeek（`DEEPSEEK_BASE_URL` / `DEEPSEEK_API_KEY` / `DEEPSEEK_MODELS`），与豆包、阿里百炼统一走 OpenAI 兼容协议。
5. **以文搜图留接口未实现**：`CLIP_ENABLED` 默认关闭，仅保留外部多模态 Embedding 调用接口与明确报错（`以文搜图未配置`），当前无可用供应商，功能未实现/不可用。
6. **JWT 改为校验 star-wk 签发**：关闭 BullFlow 本地账号登录/注册入口，只校验 star-wk（ThinkPHP）签发的 JWT（共享 `JWT_SECRET_KEY` / `JWT_ALGORITHM` / `JWT_ISSUER`），`sub` 数字用户 ID 映射为 UUIDv5 用于既有数据列与 Milvus 过滤。

## 使用与注意

- 环境变量模板：`content/backend/.env.example`、`content/tlf_backend/.env.example`；真实 `.env`、虚拟环境、运行时数据（`data/`）、日志与 `__pycache__` 均不入库（见根目录 `.gitignore`）。
- 部署前分别执行 `alembic upgrade head`（`backend` 与 `tlf_backend` 各自迁移）；MySQL 需为 8.x。
- `tlf_backend` 使用独立数据库 `matrix365_tlf` 与独立 JWT，不与 `server/` 的 MySQL 表或 C 端 JWT 混用；网关后台权限与 star-wk 管理端 RBAC 暂不互通。
- 详细改造记录见交付物（本地零模型改造说明、登录打通说明）。
