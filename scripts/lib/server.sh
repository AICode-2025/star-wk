#!/usr/bin/env bash
# 后端 server/ 发布前检查：依赖、迁移文件、生产配置占位校验。
# 只读检查：不连接数据库、不执行迁移、不改 .env、不部署。

server_env_get() {
  config_get "$1" "$_SERVER_ENV_RESOLVED" 2>/dev/null || true
}

server_require() {
  require_config "$1" "$_SERVER_ENV_RESOLVED" "server"
}

server_require_https() {
  require_config_https "$1" "$_SERVER_ENV_RESOLVED" "server"
}

is_valid_aes_key() {
  local v="$1" bytes
  if [[ "$v" == base64:* ]]; then
    bytes="$(printf '%s' "${v#base64:}" | base64 -d 2>/dev/null | wc -c | tr -d ' ')"
  else
    bytes="$(printf '%s' "$v" | LC_ALL=C wc -c | tr -d ' ')"
  fi
  [ "$bytes" = "32" ]
}

check_server_migrations() {
  local label="server"
  local start_fail="$FAIL_COUNT"
  local dir="$REPO_ROOT/server/database/migrations"
  local files=() f base count=0
  if [ ! -d "$dir" ]; then
    fail_check "$label: 缺少 server/database/migrations/"
    return 1
  fi
  shopt -s nullglob
  files=("$dir"/*.sql)
  shopt -u nullglob
  if [ "${#files[@]}" -eq 0 ]; then
    fail_check "$label: 迁移目录为空"
    return 1
  fi

  local seen_names=""
  for f in "${files[@]}"; do
    base="$(basename "$f")"
    count=$((count + 1))
    if [[ ! "$base" =~ ^[0-9]{8}_[0-9]{4}_[a-z0-9_]+\.sql$ ]]; then
      fail_check "$label: 迁移文件名不符合 YYYYMMDD_NNNN_*.sql: $base"
    fi
    if printf '%s\n' "$seen_names" | grep -qxF "$base"; then
      fail_check "$label: 迁移文件名重复: $base"
    fi
    seen_names="${seen_names}${base}"$'\n'

    if ! grep -qiE 'IF NOT EXISTS|INSERT IGNORE|information_schema|ON DUPLICATE KEY|IF EXISTS' "$f"; then
      fail_check "$label: 迁移缺少幂等保护标记: $base"
    fi

    # 自动流程禁止 DROP TABLE / DROP DATABASE / TRUNCATE；允许幂等 DROP INDEX
    local hits hit line
    hits="$(grep -nEi '(DROP[[:space:]]+(TABLE|DATABASE|SCHEMA)|TRUNCATE)' "$f" || true)"
    if [ -n "$hits" ]; then
      while IFS= read -r hit; do
        line="${hit#*:}"
        if [[ "$line" =~ ^[[:space:]]*-- ]]; then
          continue
        fi
        fail_check "$label: 迁移包含禁止的破坏性语句（$base）：$hit"
      done <<<"$hits"
    fi
  done
  if [ -d "$dir" ] && [ ! -f "$dir/README.md" ]; then
    fail_check "$label: 缺少 server/database/migrations/README.md"
  fi
  if [ "$FAIL_COUNT" -eq "$start_fail" ]; then
    pass "$label: 迁移文件检查通过（共 $count 个 SQL，幂等且无 DROP TABLE/DROP DATABASE/TRUNCATE）"
  fi
}

check_server_config() {
  local label="server"
  local start_fail="$FAIL_COUNT"
  local env_file="$SERVER_ENV_FILE"
  if [ -z "$env_file" ]; then
    env_file="$REPO_ROOT/server/.env"
  fi
  _SERVER_ENV_RESOLVED="$env_file"
  if [ ! -f "$env_file" ]; then
    fail_check "$label: 缺少生产环境变量文件（默认 server/.env，可用 --server-env-file 指定；本脚本不会创建或修改）"
    return 1
  fi
  check_env_file_perms "$env_file" "$label"

  local app_env debug v
  server_require APP_ENV
  app_env="$(server_env_get APP_ENV)"
  if [ "${app_env,,}" != "production" ]; then
    fail_check "$label: APP_ENV 必须为 production"
  fi
  debug="$(server_env_get APP_DEBUG)"
  if [ "${debug,,}" == "true" ] || [ -z "$debug" ]; then
    fail_check "$label: APP_DEBUG 必须显式为 false"
  fi
  server_require_https APP_URL
  server_require_min APP_KEY 32
  server_require JWT_SECRET
  v="$(server_env_get JWT_SECRET)"
  if [ -n "$v" ] && [ "$(printf '%s' "$v" | LC_ALL=C wc -c | tr -d ' ')" -lt 32 ]; then
    fail_check "$label: JWT_SECRET 至少 32 字节"
  fi

  require_config_true ADMIN_COOKIE_SECURE "$_SERVER_ENV_RESOLVED" "$label"

  # 数据库
  server_require DB_HOST
  server_require DB_PORT
  server_require DB_NAME
  server_require DB_USER
  server_require DB_PASS
  v="$(server_env_get DB_PORT)"
  if [ -n "$v" ] && [[ ! "$v" =~ ^[0-9]+$ ]]; then
    fail_check "$label: DB_PORT 必须为数字"
  fi

  # 缓存/队列：生产启用 Redis（默认 redis；若显式配置则必须 redis）
  v="$(server_env_get CACHE_DRIVER)"
  if [ -n "$v" ] && [ "${v,,}" != "redis" ]; then
    fail_check "$label: 生产 CACHE_DRIVER 必须为 redis（或留空走默认 redis）"
  fi
  server_require REDIS_HOST

  # 存储：生产必须 COS 私有桶
  server_require STORAGE_DRIVER
  v="$(server_env_get STORAGE_DRIVER)"
  if [ "${v,,}" != "cos" ]; then
    fail_check "$label: STORAGE_DRIVER 必须为 cos（生产禁止 local）"
  fi
  server_require COS_REGION
  server_require COS_BUCKET
  server_require COS_SECRET_ID
  server_require COS_SECRET_KEY
  server_require_https COS_CDN_URL

  # 开关与密钥存储
  require_config_false PAYMENT_MOCK_ENABLED "$_SERVER_ENV_RESOLVED" "$label"
  require_config_false WECHAT_OAUTH_MOCK_ENABLED "$_SERVER_ENV_RESOLVED" "$label"
  v="$(server_env_get SECRET_STORE_DRIVER)"
  if [ -n "$v" ] && [ "${v,,}" != "local" ]; then
    fail_check "$label: SECRET_STORE_DRIVER 当前代码仅支持 local（其他驱动会抛错，见 SecretStoreFactory）"
  fi
  server_require SECRET_STORE_KEY
  v="$(server_env_get SECRET_STORE_KEY)"
  if [ -n "$v" ] && ! is_placeholder_value "$v" && ! is_valid_aes_key "$v"; then
    fail_check "$label: SECRET_STORE_KEY 必须恰好 32 字节（支持 base64: 前缀）"
  fi

  # 外链
  server_require LINK_SIGN_SECRET
  server_require LINK_DOMAIN_WHITELIST

  # 微信登录 / H5 公众号授权
  server_require WECHAT_MINI_APPID
  server_require WECHAT_MINI_SECRET
  server_require WECHAT_OAUTH_APPID
  server_require WECHAT_OAUTH_SECRET
  server_require_https WECHAT_OAUTH_REDIRECT_URI

  # 微信支付（API v3）
  server_require WECHAT_PAY_MCHID
  server_require WECHAT_PAY_SERIAL_NO
  server_require WECHAT_PAY_API_V3_KEY
  server_require WECHAT_PAY_APPID
  server_require_https WECHAT_PAY_NOTIFY_URL
  require_config_any "$_SERVER_ENV_RESOLVED" "$label" WECHAT_PAY_PRIVATE_KEY WECHAT_PAY_PRIVATE_KEY_PATH
  require_config_any "$_SERVER_ENV_RESOLVED" "$label" \
    WECHAT_PAY_PLATFORM_PUBLIC_KEY WECHAT_PAY_PLATFORM_PUBLIC_KEY_PATH \
    WECHAT_PAY_PLATFORM_CERT WECHAT_PAY_PLATFORM_CERT_PATH
  server_require WECHAT_PAY_H5_APPID
  server_require WECHAT_PAY_H5_MCHID
  server_require_https WECHAT_PAY_H5_NOTIFY_URL
  local mini_appid h5_appid
  mini_appid="$(server_env_get WECHAT_PAY_APPID)"
  h5_appid="$(server_env_get WECHAT_PAY_H5_APPID)"
  if [ -n "$mini_appid" ] && [ -n "$h5_appid" ] && [ "$mini_appid" = "$h5_appid" ]; then
    fail_check "$label: WECHAT_PAY_H5_APPID 禁止与小程序 WECHAT_PAY_APPID 相同（H5 场景使用服务号 AppID）"
  fi

  # 支付宝（阶段 2/3）
  server_require ALIPAY_APP_ID
  require_config_any "$_SERVER_ENV_RESOLVED" "$label" ALIPAY_PRIVATE_KEY ALIPAY_PRIVATE_KEY_PATH
  require_config_any "$_SERVER_ENV_RESOLVED" "$label" ALIPAY_PUBLIC_KEY ALIPAY_PUBLIC_KEY_PATH
  server_require_https ALIPAY_NOTIFY_URL

  if [ "$FAIL_COUNT" -eq "$start_fail" ]; then
    pass "$label: 生产配置占位校验完成（仅校验键名与非占位，未输出任何值）"
  fi
}

# helper: 长度检查包装
server_require_min() {
  local key="$1" min="$2"
  require_config_min_len "$key" "$_SERVER_ENV_RESOLVED" "server" "$min"
}

check_server() {
  local label="server"
  echo "[$label] 发布前检查"
  need_cmd php "$label"
  need_cmd composer "$label"
  if command -v php >/dev/null 2>&1; then
    local php_ver
    php_ver="$(php -r 'echo PHP_VERSION;' 2>/dev/null || true)"
    if [ -z "$php_ver" ] || ! php -r 'exit(version_compare(PHP_VERSION, "8.2.0", ">=") ? 0 : 1);' 2>/dev/null; then
      fail_check "$label: PHP 版本需 >= 8.2（当前: ${php_ver:-未知}）"
    else
      pass "$label: PHP $php_ver >= 8.2"
    fi
    local ext missing=""
    for ext in json mbstring pdo pdo_mysql openssl curl; do
      if ! php -r "exit(extension_loaded('$ext') ? 0 : 1);" 2>/dev/null; then
        missing="$missing $ext"
      fi
    done
    if [ -n "$missing" ]; then
      fail_check "$label: 缺少必需 PHP 扩展:$missing"
    else
      pass "$label: 必需 PHP 扩展齐全（json/mbstring/pdo/pdo_mysql/openssl/curl）"
    fi
  fi

  if [ ! -f "$REPO_ROOT/server/composer.json" ] || [ ! -f "$REPO_ROOT/server/composer.lock" ]; then
    fail_check "$label: 缺少 server/composer.json 或 composer.lock"
  else
    pass "$label: composer.json / composer.lock 存在"
  fi

  check_server_migrations
  check_server_config

  if [ "$RELEASE_MODE" = "check" ]; then
    plan_note "$label: 仅检查模式；迁移与部署需按 deploy/RELEASE_CHECKLIST.md 人工执行"
  else
    plan_note "$label: 发布顺序（本脚本不执行任何线上操作）"
    plan_note "$label: 1) 预发演练 php think db:migrate（幂等）并记录耗时/锁等待"
    plan_note "$label: 2) 生产前 mysqldump 全库备份 + 加密 + 记录校验和"
    plan_note "$label: 3) cd server && composer install --no-dev --optimize-autoloader"
    plan_note "$label: 4) cd server && php think db:migrate（先迁移后切代码）"
    plan_note "$label: 5) 发布 releases/<tag>/server + current 软链切换 + 重载 PHP-FPM"
    plan_note "$label: 6) 健康检查 GET \${APP_URL}/health，失败按清单回滚"
  fi
}
