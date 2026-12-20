# server/tests 说明

## 契约与路由对账（`contract_route_audit.py`）

用于在删除契约 `x-status` 元数据前后，判断「契约里有、实现里没有」和「实现里有、契约里没有」。
仅依赖 Python 3 标准库（自带路径解析，不需要 PyYAML、PHP、MySQL 或联网装包），只读仓库文件，不修改业务代码。

### 怎么跑

在仓库根目录执行：

```bash
# 默认输出 JSON（机器可读，可直接重定向给 jq / 验收脚本）
python3 server/tests/contract_route_audit.py > contract-route-audit.json

# 人类可读摘要
python3 server/tests/contract_route_audit.py --format text

# 可选覆盖输入路径（默认使用仓库内位置）
python3 server/tests/contract_route_audit.py \
  --admin-contract contracts/admin.yaml \
  --c-contract openapi.yaml \
  --routes server/route/app.php
```

退出码：`0` = 无缺口（三类结果与控制器缺失均为空）；`1` = 存在缺口；`2` = 输入文件缺失或解析失败。

### 怎么读结果

JSON 顶层字段：

| 字段 | 含义 |
|---|---|
| `summary` | 总览计数：`contract_operations`、`route_operations`、`matched`、`contract_only`、`route_only`、`controller_missing`、`gaps_total` |
| `per_source` | 管理端（`admin`）与 C 端（`cend`）各自的契约版本、路径前缀、path/op 数、`x_status_counts`、`matched`、`contract_only` |
| `contract_only` | **契约有、路由无**，含 `source`、`method`、完整路径、`operation_id`、`x_status`（删除后为 `null`） |
| `route_only` | **路由有、契约无**，含 `method`、路径、`handler`、控制器检查结果 |
| `matched` | **两侧都有**（按 HTTP 方法 + 归一化路径匹配），含契约 `operation_id`、对应路由 `handler` 与控制器检查结果 |
| `controller_missing` | 路由存在但控制器文件/方法不存在的条目（辅助检查，会导致退出码非 0） |
| `duplicate_routes` / `duplicate_contract` | 同一「方法 + 路径」重复声明的情况 |

`x_status` 只作为附加信息输出，**不参与分类**；删除契约中的 `x-status` 后，三类结果与退出码保持不变。

### 归一化规则

- **路径参数**：契约 `{id}`、路由 `<id>` 与 `:id` 均归一为同一形状后匹配；输出展示统一为 `{name}`。参数名不同（如 `{id}` 与 `{order_id}`）视为同一路径形状。
- **前缀**：契约前缀取各自 `servers[0].url` 的路径部分（管理端 `/adminapi`、C 端 `/api`）；路由前缀取 `Route::group('...')` 声明的分组前缀。
- **方法**：统一大写；`Route::rule(path, handler, 'PATCH')` 取第三个参数作为方法（支持 `|`/`,` 多方法与 `any`）。
- **尾部斜杠**：去掉（根路径除外），两侧一致比较。

### 验证边界

- 只对账「HTTP 方法 + 路径是否存在」，不校验参数、请求/响应 schema、权限码、鉴权/中间件、契约版本语义。
- 路由解析覆盖当前 `server/route/app.php` 的写法：`Route::get/post/put/patch/delete/options/head/any/rule('字面量路径', 'Controller@method', ...)` 与 `Route::group('前缀', function () { ... })`；不支持闭包 handler、数组 handler、resource 路由或动态拼接路径。
- 控制器方法检查为静态正则：只看 handler 对应控制器文件内是否声明同名方法，不解析 trait/父类继承与运行时绑定；当前主干无缺失，如后续使用 trait 继承需人工复核。
- 当前主干 `route_only` 含 3 条未写入契约的内部路由（`/health`、`/api/ping`、`/adminapi/ping`；原 `/api/demo/validate`、`/api/demo/boom` 已按 G-3 下线），因此退出码当前为 `1`；如验收流程要求全绿，需要先在契约中收录或另行确认这类路由的归属。
