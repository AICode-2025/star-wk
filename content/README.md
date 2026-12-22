# 星辰微库 · content（BullFlow 后端）

本目录收录改造后的 BullFlow **后端**源码，运行在独立 Python 运行时（FastAPI），与 `server/`（PHP / ThinkPHP）平级，同仓库、同版本管理。

## 来源与基线

- 上游仓库：<https://github.com/jaikydota/BullFlow>
- 上游基线 commit：`c5ac5833c76c6948b0491a4584fdf1cca5b3fbe9`
- 本次改造 commit：`4f5d944d0150dd91cc76bb9579b6be535b1d2c50`
- 许可：上游为 **MIT License**，原文见 [LICENSE](./LICENSE)（保留，不可删除）
- 目录：`content/backend/` 为上游 `backend/` 的完整后端源码（`app/`、`alembic/`、`tests/`、`requirements.txt`、`alembic.ini`、`Dockerfile` 等，按上游实际结构）

## 前端说明

前端 41 页将重写进 `admin/`，React 源码只作参考，不在本仓库保留（上游 `frontend/`、`admin_frontend/` 未搬入）。

## 本目录做过的改造清单

1. **本地零模型**：移除 `torch`、`transformers`、`sentence-transformers`、`FlagEmbedding`、`open-clip-torch`、`wtpsplit` 等本地模型依赖，分块改为正则 / 语义切分，Embedding / Reranker / CLIP 全部走外部 HTTP API（OpenAI 兼容），无配置时降级或返回明确业务错误。
2. **Milvus Lite**：新增 `MILVUS_MODE`（默认 `lite`），使用内嵌 Milvus Lite 本地文件（`data/milvus_lite.db`），无需 etcd / MinIO / 独立进程；Lite 模式保留 `FLAT` 索引与写锁。
3. **MySQL ngram 替代 ES**：移除 Elasticsearch 依赖与调用，关键词全文检索改为 MySQL 8 ngram FULLTEXT（新增迁移 `c9f4a7e2b1d8`），混合检索支持无向量时降级为纯全文。
4. **DeepSeek provider**：LLM 供应商新增 DeepSeek（`DEEPSEEK_BASE_URL` / `DEEPSEEK_API_KEY` / `DEEPSEEK_MODELS`），与豆包、阿里百炼统一走 OpenAI 兼容协议。
5. **以文搜图留接口未实现**：`CLIP_ENABLED` 默认关闭，仅保留外部多模态 Embedding 调用接口与明确报错（`以文搜图未配置`），当前无可用供应商，功能未实现/不可用。
6. **JWT 改为校验 star-wk 签发**：关闭 BullFlow 本地账号登录/注册入口，只校验 star-wk（ThinkPHP）签发的 JWT（共享 `JWT_SECRET_KEY` / `JWT_ALGORITHM` / `JWT_ISSUER`），`sub` 数字用户 ID 映射为 UUIDv5 用于既有数据列与 Milvus 过滤。

## 使用与注意

- 环境变量模板见 `backend/.env.example`；真实 `.env`、虚拟环境、运行时数据、日志与缓存均不入库（见根目录 `.gitignore`）。
- 部署前需执行 `alembic upgrade head`；MySQL 需为 8.x。
- 详细改造记录见交付物（本地零模型改造说明、登录打通说明）。
