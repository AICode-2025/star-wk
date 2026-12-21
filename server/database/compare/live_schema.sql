-- 只读导出查询：从 information_schema 导出与 expected_schema.py 完全同格式的 TSV。
-- 不执行任何 DDL/DML，只做 SELECT；库名占位符 ${DB_NAME} 由执行命令替换，勿写死真实库名。
-- 使用 mysql 客户端 -B -N（批处理制表符、无表头）；按下方 @section 标记分段执行，详见 README.md。

-- >>> live_columns
SELECT
  c.TABLE_NAME,
  c.COLUMN_NAME,
  LOWER(c.COLUMN_TYPE),
  c.IS_NULLABLE,
  CASE
    WHEN c.IS_NULLABLE = 'NO' AND c.COLUMN_DEFAULT IS NULL THEN '-'
    WHEN c.COLUMN_DEFAULT IS NULL THEN 'NULL'
    WHEN c.COLUMN_DEFAULT = '' THEN CONCAT(CHAR(39), CHAR(39))
    ELSE c.COLUMN_DEFAULT
  END AS column_default,
  IFNULL(c.CHARACTER_SET_NAME, '-'),
  IFNULL(c.COLLATION_NAME, '-'),
  CASE
    WHEN c.GENERATION_EXPRESSION IS NOT NULL AND c.GENERATION_EXPRESSION <> '' THEN
      CONCAT(
        c.EXTRA,
        ':',
        LOWER(
          REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
            c.GENERATION_EXPRESSION,
            '`', ''),
            '_utf8mb4', ''),
            '_ascii', ''),
            ' ', ''),
            CHAR(9), ''),
            CHAR(10), ''),
            CHAR(13), ''),
            '(', ''),
            ')', '')
        )
      )
    WHEN c.EXTRA = '' THEN '-'
    ELSE c.EXTRA
  END AS column_extra,
  IF(c.COLUMN_COMMENT = '', '-', c.COLUMN_COMMENT)
FROM information_schema.COLUMNS AS c
WHERE c.TABLE_SCHEMA = '${DB_NAME}'
ORDER BY c.TABLE_NAME, c.COLUMN_NAME;
-- <<< live_columns

-- >>> live_indexes
SELECT
  s.TABLE_NAME,
  s.INDEX_NAME,
  s.SEQ_IN_INDEX,
  s.COLUMN_NAME,
  s.NON_UNIQUE
FROM information_schema.STATISTICS AS s
WHERE s.TABLE_SCHEMA = '${DB_NAME}'
  AND s.COLUMN_NAME IS NOT NULL
ORDER BY s.TABLE_NAME, s.INDEX_NAME, s.SEQ_IN_INDEX;
-- <<< live_indexes
