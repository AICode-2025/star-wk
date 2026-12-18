#!/usr/bin/env bash
# 管理后台 admin/ 检查、构建与静态产物打包（仅本地操作，不部署）。

admin_env_get() {
  local key="$1" v
  if [ -n "${!key+x}" ]; then
    printf '%s' "${!key}"
    return 0
  fi
  if [ -n "$ADMIN_ENV_FILE" ] && [ -f "$ADMIN_ENV_FILE" ]; then
    v="$(env_file_get "$ADMIN_ENV_FILE" "$key" 2>/dev/null || true)"
    printf '%s' "$v"
    return 0
  fi
  if [ -f "$REPO_ROOT/admin/.env.production" ]; then
    v="$(env_file_get "$REPO_ROOT/admin/.env.production" "$key" 2>/dev/null || true)"
    printf '%s' "$v"
    return 0
  fi
  return 1
}

check_admin() {
  local label="admin"
  local start_fail="$FAIL_COUNT"
  local pkg="$REPO_ROOT/admin/package.json"
  local lock="$REPO_ROOT/admin/package-lock.json"

  echo "[$label] 发布前检查"
  if [ ! -f "$pkg" ]; then
    fail_check "$label: 缺少 admin/package.json"
    return 1
  fi
  if [ ! -f "$lock" ]; then
    fail_check "$label: 缺少 admin/package-lock.json（npm ci 需要锁文件）"
  fi
  need_cmd node "$label"
  need_cmd npm "$label"
  need_cmd tar "$label"
  need_cmd sha256sum "$label"

  if ! grep -q '"build"' "$pkg"; then
    fail_check "$label: admin/package.json 缺少 build 脚本"
  fi

  local api_base title use_mock
  api_base="$(admin_env_get VITE_API_BASE 2>/dev/null || true)"
  if [ -z "$api_base" ]; then
    fail_check "$label: 缺少 VITE_API_BASE（生产构建必须显式指定，见 deploy/RELEASE_CHECKLIST.md）"
  elif is_placeholder_value "$api_base" || ! is_prod_https_url "$api_base"; then
    fail_check "$label: VITE_API_BASE 必须为生产 https 地址（不可为 localhost/127.0.0.1 或占位值）"
  fi

  title="$(admin_env_get VITE_APP_TITLE 2>/dev/null || true)"
  if [ -z "$title" ]; then
    fail_check "$label: 缺少 VITE_APP_TITLE（应为 星辰微库）"
  elif [ "$title" != "星辰微库" ]; then
    fail_check "$label: VITE_APP_TITLE 必须为 星辰微库（品牌唯一）"
  fi

  use_mock="$(admin_env_get VITE_USE_MOCK 2>/dev/null || true)"
  if [ "${use_mock,,}" == "true" ]; then
    fail_check "$label: VITE_USE_MOCK=true 禁止用于生产构建"
  fi

  if [ -n "$ADMIN_ENV_FILE" ] && [ ! -f "$ADMIN_ENV_FILE" ]; then
    fail_check "$label: 指定的 admin 环境文件不存在: $ADMIN_ENV_FILE"
  fi

  if [ "$FAIL_COUNT" -eq "$start_fail" ]; then
    pass "$label: 构建依赖与生产环境变量检查通过"
  fi

  local sha out_tar
  sha="$(git_short_sha)"
  out_tar="$OUT_DIR/admin/admin-dist-${sha}.tar.gz"

  if [ "$RELEASE_MODE" = "build" ] && [ "$FAIL_COUNT" -eq "$start_fail" ]; then
    echo "[$label] 执行本地构建与静态产物打包"
    if ! (cd "$REPO_ROOT/admin" && npm ci && npm run build); then
      fail_check "$label: admin 构建失败（npm ci / npm run build 退出非 0）"
      return 1
    fi
    if [ ! -f "$REPO_ROOT/admin/dist/index.html" ]; then
      fail_check "$label: 构建后缺少 admin/dist/index.html"
      return 1
    fi
    if [ ! -d "$REPO_ROOT/admin/dist/assets" ]; then
      fail_check "$label: 构建后缺少 admin/dist/assets"
      return 1
    fi
    mkdir -p "$OUT_DIR/admin"
    tar -czf "$out_tar" -C "$REPO_ROOT/admin" dist
    (
      cd "$OUT_DIR/admin" || exit 1
      sha256sum "$(basename "$out_tar")" >"$(basename "$out_tar").sha256"
    )
    pass "$label: 构建通过，产物已打包到 $out_tar"
    plan_note "$label: 产物校验和文件 ${out_tar}.sha256"
  else
    plan_note "$label: 构建命令 (cd admin && npm ci && npm run build)"
    plan_note "$label: 静态产物路径 admin/dist/（index.html + assets/）"
    plan_note "$label: 打包产物路径 $out_tar（含 SHA256 校验文件）"
    plan_note "$label: 回滚：切回上一版本 admin-dist 包对应目录并重载 Nginx（见 deploy/RELEASE_CHECKLIST.md）"
  fi
}
