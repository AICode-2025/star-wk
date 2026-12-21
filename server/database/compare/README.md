# 仓库期望结构 vs 线上实际结构 比对工具

本目录提供一套**只读**的结构比对工具，用于在本地生成仓库迁移的最终期望结构，再由同学在生产 VPS 上用 `mysql` 客户端导出线上结构，最后在本地做 diff。工具**不连接任何数据库、不执行任何 DDL/DML**；`live_schema.sql` 只有 `SELECT information_schema` 查询。

- 纯 Python 3 标准库，不需要 PHP（生产 VPS 的 PHP 8.1 跑不了仓库自带的 `check_ddl_drift.php`，本工具无此依赖）。
- 目标 MySQL：8.x（线上为 8.0.46）；`information_schema` 查询只读。
- 不写死库名：`live_schema.sql` 中使用占位符 `${DB_NAME}`，执行时由命令替换。
- 所有临时文件建议放在 `.tmp/schema-compare/`（已在 `.gitignore` 中）。

目录文件：

| 文件 | 用途 |
|---|---|
| `expected_schema.py` | 解析 `server/database/migrations/*.sql`，按文件名字典序累积出最终期望结构，输出列级 TSV + 索引 TSV，并校验 71 张表与 `docs/04-架构&技术设计文档/数据字典.md` 一致 |
| `live_schema.sql` | 从 `information_schema.COLUMNS` / `STATISTICS` 导出与期望完全同格式的列级 TSV + 索引 TSV |
| `diff_schema.py` | 读两份列级 TSV + 两份索引 TSV，输出五组差异与结论 |

## 三步用法

以下命令都在仓库根目录执行。

### 第 1 步：仓库侧生成期望结构

```bash
mkdir -p .tmp/schema-compare
python3 server/database/compare/expected_schema.py \
  --migrations server/database/migrations \
  --columns-out .tmp/schema-compare/expected_columns.tsv \
  --indexes-out .tmp/schema-compare/expected_indexes.tsv
```

自检输出应类似（`columns`/`indexes` 为实际统计值）：

```text
data_dictionary_tables=71
table_set_match=OK
tables=71
columns=<N>
indexes=<M>
index_rows=<K>
unparsed=0
```

说明：

- 脚本按文件名字典序累积处理 `CREATE TABLE IF NOT EXISTS`、`ALTER TABLE ... ADD/MODIFY/DROP`、`ADD INDEX`、`ADD UNIQUE KEY`、生成列（`GENERATED ALWAYS AS ... STORED`）、列级 `CHARACTER SET/COLLATE`、以及 `SET @sql := IF(...)` 中的动态 DDL；动态分支按幂等语义处理（`ADD COLUMN/ADD KEY` 已存在则跳过、`MODIFY` 覆盖、`DROP INDEX` 存在才删），因此 `0015` 后 `0017` 对 `vip_plan` 周期列的再次修正确实生效为最终定义。
- 若遇到解析器不支持的写法，不会静默丢弃：会在 `stderr` 打印 `[UNPARSED] <迁移文件>: <语句摘要>`，并在 stdout 打印 `unparsed=<N>`；该语句被跳过，其他已解析结构继续输出。当前 36 个迁移的解析结果为 `unparsed=0`。
- `expected_schema.py` 会断言解析出的表集合与 `docs/04-架构&技术设计文档/数据字典.md` 的 71 个小节完全一致，不一致时退出码非 0。
- 解析器把 `0010` 迁移的 `ft_resource_search` FULLTEXT 索引按 MySQL 8 存在 ngram 解析器的前提计入期望；如线上 MySQL 缺少 ngram 插件，该索引会出现在“索引缺失”，按非阻断项确认即可。

TSV 字段（无表头，制表符分隔）：

- 列级 TSV：`table`、`column`、`type`、`nullable`（`YES`/`NO`）、`default`、`charset`、`collation`、`extra`、`comment`
  - `type`：小写、无多余空格的 `COLUMN_TYPE` 形式（如 `varchar(64)`、`decimal(10,2)`、`bigint unsigned`）
  - `default`：`-` 表示无默认值；`NULL` 表示默认值为 NULL；`''` 表示空串默认值；其余为字面值（如 `0.00`、`pending`、`CURRENT_TIMESTAMP`）
  - `charset`/`collation`：非字符类型为 `-`；字符类型继承表默认或列级 `CHARACTER SET/COLLATE`
  - `extra`：`auto_increment`、`DEFAULT_GENERATED`、`DEFAULT_GENERATED on update CURRENT_TIMESTAMP`、生成列为 `STORED GENERATED:<规范化表达式>`，无额外属性为 `-`
  - `comment`：无注释为 `-`
- 索引 TSV：`table`、`index`、`seq`（从 1 开始）、`column`、`non_unique`（`0` 唯一，`1` 非唯一；主键为 `PRIMARY` 且 `non_unique=0`）

### 第 2 步：在 VPS 导出线上结构

把 `server/database/compare/` 目录与/或 `live_schema.sql` 传到 VPS（工具只读，不需要装 Python 跑 SQL 导出，只要有 `mysql` 客户端即可）。

**口令不要写进命令行历史或仓库**。先准备一个权限为 `600` 的临时选项文件（口令用占位符，执行前替换为你自己的只读账号凭据，用完可删除）：

```bash
cat > ~/.my-compare.cnf <<'EOF'
[client]
user=<只读账号>
password=<口令占位符>
host=127.0.0.1
port=3306
EOF
chmod 600 ~/.my-compare.cnf
```

设置真实库名（只放在当前 shell 变量或配置文件，不写进仓库文件）：

```bash
export DB_NAME='<真实库名>'
```

`mysql` 参数说明：

- `--defaults-extra-file="$HOME/.my-compare.cnf"`：从文件读取账号口令，避免把口令放到命令行参数里进入 `~/.bash_history` / 进程列表。
- `-B`（`--batch`）：批处理模式，结果以制表符分隔，适合直接作为 TSV。
- `-N`（`--skip-column-names`）：不输出表头，与 `expected_schema.py` 的无表头 TSV 对齐。
- 注意 `--defaults-extra-file` 必须是 `mysql` 的第一个参数。

导出列级 TSV：

```bash
sed "s/\${DB_NAME}/${DB_NAME}/g" server/database/compare/live_schema.sql \
  | awk '/^-- >>> live_columns$/{f=1;next} /^-- <<< live_columns$/{f=0} f' \
  | mysql --defaults-extra-file="$HOME/.my-compare.cnf" -B -N "$DB_NAME" \
  > live_columns.tsv
```

导出索引 TSV：

```bash
sed "s/\${DB_NAME}/${DB_NAME}/g" server/database/compare/live_schema.sql \
  | awk '/^-- >>> live_indexes$/{f=1;next} /^-- <<< live_indexes$/{f=0} f' \
  | mysql --defaults-extra-file="$HOME/.my-compare.cnf" -B -N "$DB_NAME" \
  > live_indexes.tsv
```

> 若当前 shell 不是 bash，或不想用管道分段提取，也可以先把 `live_schema.sql` 中的 `${DB_NAME}` 替换为真实库名，再分别复制 `-- >>> live_columns` 到 `-- <<< live_columns`、`-- >>> live_indexes` 到 `-- <<< live_indexes` 之间的 `SELECT` 语句用 `mysql ... -B -N "$DB_NAME" > xxx.tsv` 执行。不要把替换后的文件提交入库。
>
> 导出完成后建议删除 `~/.my-compare.cnf`，并把 `live_columns.tsv` / `live_indexes.tsv` 传回本地 `.tmp/schema-compare/`（它们属于运行产物，不进 git）。

### 第 3 步：本地 diff

```bash
python3 server/database/compare/diff_schema.py \
  --expected-columns .tmp/schema-compare/expected_columns.tsv \
  --expected-indexes .tmp/schema-compare/expected_indexes.tsv \
  --live-columns .tmp/schema-compare/live_columns.tsv \
  --live-indexes .tmp/schema-compare/live_indexes.tsv
```

如只想忽略字符集/排序规则差异（例如历史表排序规则不统一产生的噪声），加 `--strict`：

```bash
python3 server/database/compare/diff_schema.py --strict \
  --expected-columns .tmp/schema-compare/expected_columns.tsv \
  --expected-indexes .tmp/schema-compare/expected_indexes.tsv \
  --live-columns .tmp/schema-compare/live_columns.tsv \
  --live-indexes .tmp/schema-compare/live_indexes.tsv
```

## 如何解读结果

输出按严重度分五组，每组逐条给出 `表名.列名` 或 `表名.索引名`，最后汇总“差异总数 / 阻断级（缺表缺列）/ 非阻断级”。

1. **缺表 / 多表**
   - `缺表`：仓库期望有、线上没有，属于**阻断级**（例如迁移未执行到最新，或某条迁移漏跑/失败）。先确认 `schema_migrations` 已执行到哪一版，再按正常迁移流程补齐，不要绕过迁移手工建表。
   - `多表`：线上有、仓库期望没有，非阻断；通常是历史遗留表、临时表或旧版本残留。不要在未确认用途前删除；删表需 ADR 与人工审批。
2. **缺列 / 多列**
   - `缺列`：仓库期望有、线上没有，属于**阻断级**（例如 `order.idempotency_key`、`order.idempotency_hash` 未落库），相关代码上线前必须补齐。
   - `多列`：线上多出的列，非阻断；确认是否有旧代码依赖或历史数据，再决定是否保留。
3. **列定义不符**
   - 逐字段列出 `类型 / 可空 / 默认值 / 字符集 / 排序规则 / extra` 的期望值与线上值。单独看都非阻断，但需逐条判断：
     - `类型` / `可空` / `默认值` / `extra` 不符可能影响写入行为与约束，优先确认；
     - `字符集` / `排序规则` 不符可能只是历史表默认规则不同（如 `utf8mb4_general_ci` vs `utf8mb4_0900_ai_ci`）；若确认不影响大小写敏感等语义，可用 `--strict` 先屏蔽该项噪声，但大小写敏感的不透明 token 列（`ascii_bin` 等）仍应人工核对。
   - 本工具不比较 `comment`（注释差异不影响结构与运行）。
4. **索引缺失 / 多余 / 列顺序不符 / 唯一性不符**
   - 非阻断，但需安排处理：缺失索引影响查询性能；列顺序不符可能导致索引无法命中；唯一性不符（尤其期望唯一而线上非唯一）可能已经允许重复数据，修复前要先查重并确认业务影响。
   - 缺失/多余索引按 `表名.索引名` 列出期望或线上的列顺序，便于直接对应到迁移 SQL。
5. **无法判断项**
   - TSV 行字段数不对、字段值非法、同名列/同索引序号重复、索引 `seq` 不连续、索引引用了列 TSV 中不存在的表等，均在此组列出。出现此类项说明导出文件不完整或被手工改坏，应先重新导出再下结论，不要把它当作“无差异”。

**阻断级 = 缺表 + 缺列**；其余组计入非阻断级，但仍建议按优先级逐条确认后形成修复计划。工具本身只读、不执行任何 DDL，不会修改仓库迁移或线上库。
